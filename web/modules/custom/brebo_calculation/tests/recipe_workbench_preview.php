<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Service/RecipeTailCostPreview.php';
require_once dirname(__DIR__) . '/src/Service/RecipeWorkbenchPreview.php';
use Drupal\brebo_calculation\Service\RecipeWorkbenchPreview;
$engine = new RecipeWorkbenchPreview();
$check = static function (bool $ok, string $message): void {
  if (!$ok) { throw new RuntimeException($message); }
};
$result = $engine->calculate([
  ['id' => 'kozijnen', 'lines' => [
    ['line_type' => 'material', 'calculated_quantity' => 10, 'manual_quantity' => 12, 'waste_pct' => 10, 'unit_cost' => 5],
    ['line_type' => 'labor', 'calculated_quantity' => 2, 'waste_pct' => 10, 'unit_cost' => 55],
  ]],
  ['id' => 'glas', 'lines' => [
    ['line_type' => 'material', 'calculated_quantity' => 3, 'waste_pct' => 0, 'unit_cost' => 20],
  ], 'overrides' => ['risk' => 600]],
], ['ak' => 800, 'risk' => 300, 'profit' => 500], -100);
$check($result['details']['kozijnen']['direct_cents'] === 17600, 'Material waste and labor must total 176 euro');
$check($result['details']['glas']['direct_cents'] === 6000, 'Glass must total 60 euro');
$check($result['tail_costs']['totals']['direct_cents'] === 23600, 'Central direct total');
$check($result['tail_costs']['recipes']['glas']['rates_basis_points']['risk'] === 600, 'Override');
$check($result['tail_costs']['totals']['sale_cents'] === array_sum(array_column($result['tail_costs']['recipes'], 'sale_cents')) - 100, 'No double counting');
echo "PASS: server preview direct costs, manual quantity, material waste, labor, overrides and central totals\n";
