<?php
declare(strict_types=1);
require_once __DIR__.'/../src/WorkingBudget/ProcurementFinanceLinkGuard.php';
use Brebo\Office\WorkingBudget\ProcurementFinanceLinkGuard;
$order=['project_id'=>7,'order_id'=>9,'order_line_id'=>11,'supplier_relation_id'=>13,'status'=>'issued'];
$receipt=['project_id'=>7,'order_line_id'=>11,'receipt_id'=>15,'quantity_milli'=>2000];
$commitment=['project_id'=>7,'supplier_relation_id'=>13,'commitment_line_id'=>17];
$invoice=['project_id'=>7,'commitment_line_id'=>17,'invoice_line_id'=>19];
$result=ProcurementFinanceLinkGuard::validate($order,$receipt,$commitment,$invoice);
if ($result['state']!=='requires_performance_verification' || $result['office_receipt_id']!==15) {
    throw new RuntimeException('Unexpected linkage state.');
}
$cases=[
    [array_replace($order,['status'=>'draft']),$receipt,$commitment,$invoice],
    [$order,array_replace($receipt,['order_line_id'=>12]),$commitment,$invoice],
    [$order,$receipt,array_replace($commitment,['supplier_relation_id'=>14]),$invoice],
    [$order,$receipt,$commitment,array_replace($invoice,['commitment_line_id'=>18])],
    [$order,$receipt,$commitment,array_replace($invoice,['project_id'=>8])],
];
foreach ($cases as $case) {
    $rejected=false;
    try { ProcurementFinanceLinkGuard::validate(...$case); }
    catch (DomainException $expected) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Invalid procurement/Finance link accepted.');
}
echo "ProcurementFinanceLinkGuardTest OK\n";
