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

$packaged = $engine->calculate([
  ['id' => 'pur', 'lines' => [
    ['line_type' => 'material', 'calculated_quantity' => 1.2, 'waste_pct' => 0, 'pack_size' => 0.75, 'price_basis' => 'package', 'unit_cost' => 12],
    ['line_type' => 'material', 'calculated_quantity' => 1.2, 'waste_pct' => 0, 'pack_size' => 0.75, 'price_basis' => 'consumption_unit', 'unit_cost' => 12],
  ]],
], ['ak' => 0, 'risk' => 0, 'profit' => 0]);
$packLines = $packaged['details']['pur']['lines'];
$check($packLines[0]['package_count'] === 2.0, 'PUR must require two packages');
$check(abs($packLines[0]['purchase_quantity'] - 1.5) < 0.000001, 'Purchase quantity 1.5');
$check($packLines[0]['direct_cents'] === 2400, 'Two packages at 12 euro');
$check($packLines[1]['direct_cents'] === 1440, 'Consumption basis at 12 euro per unit');
$check($packaged['tail_costs']['totals']['direct_cents'] === 3840, 'Combined basis costs');
try {
  $engine->calculate([['id' => 'invalid', 'lines' => [
    ['line_type' => 'material', 'calculated_quantity' => 1, 'price_basis' => 'package', 'unit_cost' => 12],
  ]]], ['ak' => 0, 'risk' => 0, 'profit' => 0]);
  throw new RuntimeException('Missing package size should fail');
}
catch (InvalidArgumentException $expected) {}
echo "PASS: package counts, consumption versus package price basis, invalid packaging\n";
