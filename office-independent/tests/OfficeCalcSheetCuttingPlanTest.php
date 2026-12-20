<?php
declare(strict_types=1);

use Brebo\Office\Calculation\OfficeCalcSheetCuttingPlan as Plan;

require_once dirname(__DIR__).'/src/Calculation/OfficeCalcSheetCuttingPlan.php';

function checkSheet(bool $condition, string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

$plan = Plan::calculate("300 1000 2\n290 2500 1", 2500, 1220, 4, 1665);
checkSheet(count($plan['sheets']) === 1 && $plan['piece_count'] === 3, 'mixed sizes fit on one sheet');
checkSheet($plan['net_length_mm'] === 4500 && $plan['net_area_mm2'] === 1325000, 'net length and area');
checkSheet($plan['gross_area_mm2'] === 3050000, 'whole-sheet purchasing area');
checkSheet($plan['cut_count'] === 4 && $plan['cut_length_mm'] === 5600, 'rip and crosscut sequence');
checkSheet($plan['material_cents'] === 5078 && $plan['material_cents_per_m'] === 1129, 'exact cost and per-metre rounding');
checkSheet(Plan::partySeconds($plan, 2, 80, 5) === 210 && Plan::REFERENCE_MINUTES === 72, 'measured time and fixed historical reference');

$full = Plan::calculate("1220 2500 1", 2500, 1220, 4, 1665);
checkSheet($full['cut_count'] === 0 && $full['net_area_mm2'] === $full['gross_area_mm2'], 'exact factory edges need no cut');
$split = Plan::calculate("610 2500 2", 2500, 1220, 4, 1665);
checkSheet(count($split['sheets']) === 2, 'kerf prevents a false fit across the width');
$splitLength = Plan::calculate("1220 1250 2", 2500, 1220, 4, 1665);
checkSheet(count($splitLength['sheets']) === 2, 'kerf prevents a false fit along the length');
foreach (["1221 1000 1", "300 0 1", "300 1000 301", '300 1000 <tag>'] as $invalid) {
    try {
        Plan::calculate($invalid, 2500, 1220, 4, 1665);
    } catch (DomainException) {
        continue;
    }
    throw new RuntimeException('Invalid input accepted: '.$invalid);
}
echo "OFFICE_CALC_SHEET_CUTTING_PLAN=PASS\n";
