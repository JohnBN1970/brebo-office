<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Service/RecipeTailCostPreview.php';
use Drupal\brebo_calculation\Service\RecipeTailCostPreview;
$engine = new RecipeTailCostPreview();
$result = $engine->calculate(
  ['ak' => 800, 'risk' => 300, 'profit' => 500],
  [
    ['id' => 'kozijnen', 'direct_cents' => 10000000],
    ['id' => 'glas', 'direct_cents' => 2000000, 'overrides' => ['risk' => 600]],
  ],
  -5000
);
$assert = static function (bool $ok, string $message): void {
  if (!$ok) { throw new RuntimeException($message); }
};
$assert($result['recipes']['kozijnen']['ak_cents'] === 800000, 'AK 8%');
$assert($result['recipes']['kozijnen']['risk_cents'] === 324000, 'Risk on direct + AK');
$assert($result['recipes']['kozijnen']['profit_cents'] === 556200, 'Profit on direct + AK + risk');
$assert($result['recipes']['glas']['risk_cents'] === 129600, 'Local risk override 6%');
$assert($result['totals']['direct_cents'] === 12000000, 'Direct total');
$assert($result['totals']['sale_cents'] === array_sum(array_column($result['recipes'], 'sale_cents')) - 5000, 'No double count');
$assert($result['recipes']['kozijnen']['rates_basis_points']['risk'] === 300, 'Default inherited');
$assert($result['recipes']['glas']['rates_basis_points']['risk'] === 600, 'Override applied');
echo "PASS: per-recipe AK, risk, profit, optional override, central rollup, one adjustment\n";
