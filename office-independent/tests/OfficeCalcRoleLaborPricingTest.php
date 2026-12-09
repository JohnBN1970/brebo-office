<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcRoleLaborPricing.php';
use Brebo\Office\Calculation\OfficeCalcRoleLaborPricing;
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$result = OfficeCalcRoleLaborPricing::calculate([
    ['role_code'=>'MONTEUR','hours'=>'24','purchase_hourly_rate'=>'45','surcharge_pct'=>'20'],
    ['role_code'=>'VOORMAN','hours'=>'2','purchase_hourly_rate'=>'60','surcharge_pct'=>'0'],
]);
check($result['purchase_cost_cents'] === 120000, 'purchase total');
check($result['surcharge_cents'] === 21600, 'surcharge total');
check($result['sales_cents'] === 141600, 'sales total');
check($result['lines'][0]['purchase_cost_cents'] === 108000, 'montage hours');
$precise = OfficeCalcRoleLaborPricing::calculate([['role_code'=>'MONTEUR','hours'=>'3','purchase_hourly_rate'=>'0.335','surcharge_pct'=>'50']]);
check($precise['purchase_cost_cents'] === 101 && $precise['sales_cents'] === 152, 'Decimal half-up rounding and separate surcharge');
foreach ([
    ['role_code'=>'MONTEUR','hours'=>'-1','purchase_hourly_rate'=>'45'],
    ['role_code'=>'MONTEUR','hours'=>'1','purchase_hourly_rate'=>'45','surcharge_pct'=>'1001'],
    ['role_code'=>'BAD ROLE','hours'=>'1','purchase_hourly_rate'=>'45'],
] as $bad) {
    try { OfficeCalcRoleLaborPricing::calculate([$bad]); throw new RuntimeException('Invalid labor input accepted'); }
    catch (DomainException $expected) {}
}
echo "Role labor pricing: OK\n";
