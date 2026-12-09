<?php
declare(strict_types=1);

namespace Drupal\brebo_calculation\Service;

/**
 * Pure, side-effect-free tail-cost preview. Amounts are integer euro cents,
 * percentages are integer basis points (800 = 8%). No persistence or UI wiring.
 */
final class RecipeTailCostPreview {

  private static function percent(int $cents, int $basisPoints): int {
    if ($cents < 0 || $basisPoints < 0 || $basisPoints > 10000) {
      throw new \InvalidArgumentException('Invalid amount or percentage.');
    }
    return intdiv($cents * $basisPoints + 5000, 10000);
  }

  /**
   * @param array $defaults Keys ak, risk, profit; values basis points.
   * @param array $recipes Each: id, direct_cents, optional overrides (ak/risk/profit).
   * @param int $adjustmentCents Signed commercial adjustment applied once.
   */
  public function calculate(array $defaults, array $recipes, int $adjustmentCents = 0): array {
    foreach (['ak', 'risk', 'profit'] as $key) {
      if (!isset($defaults[$key]) || !is_int($defaults[$key]) || $defaults[$key] < 0 || $defaults[$key] > 10000) {
        throw new \InvalidArgumentException('Invalid default percentage: ' . $key);
      }
    }
    $rows = [];
    $totals = ['direct_cents' => 0, 'ak_cents' => 0, 'risk_cents' => 0, 'profit_cents' => 0, 'sale_cents' => 0];
    foreach ($recipes as $recipe) {
      $id = (string) ($recipe['id'] ?? '');
      $direct = $recipe['direct_cents'] ?? NULL;
      if ($id === '' || isset($rows[$id]) || !is_int($direct) || $direct < 0) {
        throw new \InvalidArgumentException('Invalid or duplicate recipe.');
      }
      $rates = [];
      foreach (['ak', 'risk', 'profit'] as $key) {
        $override = $recipe['overrides'][$key] ?? NULL;
        if ($override !== NULL && (!is_int($override) || $override < 0 || $override > 10000)) {
          throw new \InvalidArgumentException('Invalid recipe override.');
        }
        $rates[$key] = $override ?? $defaults[$key];
      }
      // Sequential basis: AK on direct; risk on direct + AK;
      // profit on direct + AK + risk.
      $ak = self::percent($direct, $rates['ak']);
      $risk = self::percent($direct + $ak, $rates['risk']);
      $profit = self::percent($direct + $ak + $risk, $rates['profit']);
      $row = ['direct_cents' => $direct, 'ak_cents' => $ak, 'risk_cents' => $risk,
        'profit_cents' => $profit, 'sale_cents' => $direct + $ak + $risk + $profit,
        'rates_basis_points' => $rates,
        'overrides' => $recipe['overrides'] ?? []];
      $rows[$id] = $row;
      foreach ($totals as $key => $_) {
        $totals[$key] += $row[$key];
      }
    }
    $totals['commercial_adjustment_cents'] = $adjustmentCents;
    $totals['sale_cents'] += $adjustmentCents;
    return ['recipes' => $rows, 'totals' => $totals];
  }
}
