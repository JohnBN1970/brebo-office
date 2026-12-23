<?php
declare(strict_types=1);

use Brebo\Office\Calculation\OfficeCalcProfileCuttingPlan;

require_once dirname(__DIR__).'/src/Calculation/OfficeCalcProfileCuttingPlan.php';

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
$mixed = OfficeCalcProfileCuttingPlan::calculate($items, $variants, 4);
$check($mixed['cost'] === 330000000 && $mixed['net_mm'] === 6800, 'Cheaper mixed purchase');
$check(array_column($mixed['purchased'], 'sticks') === [1, 1, 0], 'Whole stock and unused package excluded');
$check($mixed['sticks'][0]['pieces'] === [$items[2]] && $mixed['sticks'][1]['pieces'] === [$items[0], $items[1]],
    'Trace each cut to its window');
$check($mixed['sticks'][1]['rest_mm'] === 242 && $mixed['sticks'][1]['cuts'] === 2, 'Kerf and leftover');
$check(OfficeCalcProfileCuttingPlan::labourCents($mixed['net_mm'], 300000, 4750) === 16150,
    'Labour at 30 minutes per net metre');

$items = [$piece('K01', 2000), $piece('K02', 2000)];
$exact = OfficeCalcProfileCuttingPlan::calculate($items, [$stock(4004, '10.0010', 2, 'package')], 4);
$check(count($exact['sticks']) === 1 && $exact['sticks'][0]['cuts'] === 1, 'Exact final end needs no extra cut');
$check($exact['purchased'][0]['sticks'] === 2 && $exact['cost'] === 100010000, 'Charge a whole approved package');
$short = OfficeCalcProfileCuttingPlan::calculate($items, [$stock(4003, '10.0000')], 4);
$check(count($short['sticks']) === 2, 'Do not fit parts by ignoring kerf');

$almost = OfficeCalcProfileCuttingPlan::calculate([$piece('K01', 3999)], [$stock(4000, '10.0000')], 4);
$check($almost['sticks'][0]['rest_mm'] === 0 && $almost['sticks'][0]['cuts'] === 1,
    'The final blade can remove a thin offcut without requiring more stock');

echo "OFFICE_CALC_PROFILE_CUTTING_PLAN=PASS\n";

$render = static function(string $product, string $list): string {
    $draft = 9;
    $actor = 1;
    $csrf = str_repeat('a', 64);
    $workbenchUrl = '/office-test/calculatie/samenwerken';
    $h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $_GET['profile_q'] = 'Fictief';
    $profileCuttingSubmission = ['product' => $product, 'profile' => 'TEST', 'pieces' => $list, 'width' => '300',
        'kerf' => '4', 'minutes' => '30', 'rate' => '47.50'];
    $catalog = new class {
        public function search(...$arguments): array
        {
            return [['supplier_article_id' => 1, 'price_id' => 1], ['supplier_article_id' => 2, 'price_id' => 2]];
        }
    };
    $materialSource = new class {
        public function chooseLinearStock(string $actor, int $article, int $price, string $date): array
        {
            return [
                'profile_key' => 'TEST', 'stock_length_mm' => $article === 1 ? 4250 : 3000, 'pack_size' => 1,
                'price_basis' => 'stock', 'unit_price' => $article === 1 ? '21.0000' : '12.0000',
                'supplier' => 'Fictief', 'article_code' => 'A'.$article, 'description' => 'Fictief profiel',
                'source_reference' => 'test:price:'.$price, 'source_price_date' => $date,
            ];
        }
    };
    ob_start();
    require dirname(__DIR__).'/public/office-calc-profile-cutting-panel.php';
    return (string)ob_get_clean();
};
$sills = $render('sill', "K01; 2400\nK02; 1600\nK03; 2800");
$check(str_contains($sills, '€ 33,00') && str_contains($sills, '€ 161,50') && str_contains($sills, '3,4000 uur'),
    'Sill panel with reviewed rates, purchased price and net labour');
$subframes = $render('subframe', "K01; 2400; linker stijl\nK01; 1600; bovendorpel\nK03; 2800; rechter stijl");
$check(str_contains($subframes, 'K01 linker stijl 2400 mm') && str_contains($subframes, 'K01 bovendorpel 1600 mm')
    && substr_count($subframes, '<td>K01</td>') === 1 && str_contains($subframes, '<td>4,000 m</td>'),
    'Stile and head remain distinct in the cutting schedule and roll up to one frame');
$check(str_contains($render('subframe', 'K01; 2400'), 'bij stelkozijnen de positie in'),
    'Subframe parts require a position');

echo "OFFICE_CALC_PROFILE_CUTTING_PANEL=PASS\n";
