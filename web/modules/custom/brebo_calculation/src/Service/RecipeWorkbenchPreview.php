<?php
declare(strict_types=1);

namespace Drupal\brebo_calculation\Service;

/**
 * Read-only server-side bridge for recipe instance lines and tail-cost preview.
 *
 * This adapter does not write, bypass version locks, or change existing grid
 * totals. Persistence and user-facing controls require separate integration.
 */
final class RecipeWorkbenchPreview {

  public function __construct(
    private readonly RecipeTailCostPreview $tailCosts = new RecipeTailCostPreview(),
  ) {}

  /**
   * @param array $instances Each instance: id, lines (calculated_quantity,
   *   manual_quantity, waste_pct, unit_cost, line_type), optional overrides.
   * @param array $defaults AK/risk/profit in basis points.
   */
  public function calculate(array $instances, array $defaults, int $adjustmentCents = 0): array {
    $recipes = [];
    $details = [];
    foreach ($instances as $instance) {
      $id = (string) ($instance['id'] ?? '');
      if ($id === '' || isset($details[$id])) {
        throw new \InvalidArgumentException('Invalid or duplicate recipe instance ID.');
      }
      $directCents = 0;
      $lines = [];
      foreach (($instance['lines'] ?? []) as $line) {
        $quantity = $line['manual_quantity'] ?? $line['calculated_quantity'] ?? NULL;
        $waste = $line['waste_pct'] ?? 0;
        $unitCost = $line['unit_cost'] ?? NULL;
        if (!is_numeric($quantity) || !is_numeric($waste) || !is_numeric($unitCost)
          || (float) $quantity < 0 || (float) $waste < 0 || (float) $unitCost < 0) {
          throw new \InvalidArgumentException('Invalid recipe line values.');
        }
        $type = (string) ($line['line_type'] ?? 'material');
        $basis = (string) ($line['price_basis'] ?? 'consumption_unit');
        $packSize = $line['pack_size'] ?? 0;
        if (!is_numeric($packSize) || !is_finite((float) $packSize) || (float) $packSize < 0
          || !in_array($basis, ['consumption_unit', 'package'], TRUE)
          || ($basis === 'package' && ($type !== 'material' || (float) $packSize <= 0))
          || ($type !== 'material' && (float) $packSize > 0)
          || !is_finite((float) $quantity) || !is_finite((float) $waste) || !is_finite((float) $unitCost)) {
          throw new \\InvalidArgumentException('Invalid price basis or package size.');
        }
        // Material loss affects consumption. Packaging rounds purchase only.
        $required = (float) $quantity * ($type === 'material' ? (1 + (float) $waste / 100) : 1);
        $packs = (float) $packSize > 0 ? ceil($required / (float) $packSize) : 0;
        $purchase = (float) $packSize > 0 ? $packs * (float) $packSize : $required;
        // Price per package charges whole packs; per consumption unit
        // charges actual required consumption, not unused stock.
        $chargeQuantity = $basis === 'package' ? $packs : $required;
        $cents = (int) round($chargeQuantity * (float) $unitCost * 100, 0, PHP_ROUND_HALF_UP);
        $directCents += $cents;
        $lines[] = ['type' => $type, 'required_quantity' => $required, 'purchase_quantity' => $purchase, 'package_count' => $packs, 'price_basis' => $basis, 'direct_cents' => $cents];
      }
      $details[$id] = ['lines' => $lines, 'direct_cents' => $directCents];
      $recipes[] = ['id' => $id, 'direct_cents' => $directCents, 'overrides' => $instance['overrides'] ?? []];
    }
    return ['details' => $details, 'tail_costs' => $this->tailCosts->calculate($defaults, $recipes, $adjustmentCents)];
  }
}
