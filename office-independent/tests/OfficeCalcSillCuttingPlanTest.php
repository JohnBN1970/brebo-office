<?php
declare(strict_types=1);

use Brebo\Office\Calculation\OfficeCalcSillCuttingPlan;

require_once dirname(__DIR__).'/src/Calculation/OfficeCalcSillCuttingPlan.php';

$check = static function(bool $pass, string $test): void {
    if (!$pass) {
        throw new RuntimeException($test);
    }
};
$stock = static fn(int $length, string $price, int $pack = 1, string $basis = 'stock'): array =>
    ['stock_length_mm' => $length, 'unit_price' => $price, 'pack_size' => $pack, 'price_basis' => $basis];
$piece = static fn(string $window, int $length): array => ['window' => $window, 'length_mm' => $length];

$items = [$piece('K01', 2400), $piece('K02', 1600), $piece('K03', 2800)];
$variants = [$stock(4250, '21.0000'), $stock(3000, '4.0000', 1, 'm'), $stock(4500, '48.0000', 4, 'package')];
$mixed = OfficeCalcSillCuttingPlan::calculate($items, $variants, 4);
$check($mixed['cost'] === 330000000 && $mixed['net_mm'] === 6800, 'Cheaper mixed purchase');
$check(array_column($mixed['purchased'], 'sticks') === [1, 1, 0], 'Whole stock and unused package excluded');
$check($mixed['sticks'][0]['pieces'] === [$items[2]] && $mixed['sticks'][1]['pieces'] === [$items[0], $items[1]],
    'Trace each cut to its window');
$check($mixed['sticks'][1]['rest_mm'] === 242 && $mixed['sticks'][1]['cuts'] === 2, 'Kerf and leftover');
$check(OfficeCalcSillCuttingPlan::labourCents($mixed['net_mm'], 300000, 4750) === 16150,
    'Labour at 30 minutes per net metre');

$items = [$piece('K01', 2000), $piece('K02', 2000)];
$exact = OfficeCalcSillCuttingPlan::calculate($items, [$stock(4004, '10.0010', 2, 'package')], 4);
$check(count($exact['sticks']) === 1 && $exact['sticks'][0]['cuts'] === 1, 'Exact final end needs no extra cut');
$check($exact['purchased'][0]['sticks'] === 2 && $exact['cost'] === 100010000, 'Charge a whole approved package');
$short = OfficeCalcSillCuttingPlan::calculate($items, [$stock(4003, '10.0000')], 4);
$check(count($short['sticks']) === 2, 'Do not fit parts by ignoring kerf');

echo "OFFICE_CALC_SILL_CUTTING_PLAN=PASS\n";
