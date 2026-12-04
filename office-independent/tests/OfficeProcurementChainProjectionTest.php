<?php
declare(strict_types=1);
require_once __DIR__.'/../src/WorkingBudget/MaterialProcurementProjection.php';
use Brebo\Office\WorkingBudget\MaterialProcurementProjection;

$material = [['article_code'=>'GLAS-01','specification'=>'HR++ 4-15-4','unit'=>'m2','quantity_milli'=>10000]];
$order = [['order_line_id'=>'101','article_code'=>'GLAS-01','specification'=>'HR++ 4-15-4','unit'=>'m2','quantity_milli'=>8000]];
$receipts = [
    ['receipt_id'=>'201','order_line_id'=>'101','quantity_milli'=>3000],
    ['receipt_id'=>'202','order_line_id'=>'101','quantity_milli'=>2000],
];
$rows = MaterialProcurementProjection::summarize($material,$order,$receipts);
if (count($rows)!==1 || $rows[0]['budget_quantity_milli']!==10000
    || $rows[0]['ordered_quantity_milli']!==8000
    || $rows[0]['received_quantity_milli']!==5000
    || $rows[0]['remaining_to_order_milli']!==2000
    || $rows[0]['outstanding_delivery_milli']!==3000) {
    throw new RuntimeException('PROCUREMENT_CHAIN_TOTALS_INCORRECT');
}
foreach ([
    [['receipt_id'=>'201','order_line_id'=>'101','quantity_milli'=>3000],['receipt_id'=>'201','order_line_id'=>'101','quantity_milli'=>2000]],
    [['receipt_id'=>'201','order_line_id'=>'101','quantity_milli'=>9000]],
] as $invalidReceipts) {
    try {
        MaterialProcurementProjection::summarize($material,$order,$invalidReceipts);
        throw new RuntimeException('INVALID_RECEIPTS_ACCEPTED');
    } catch (InvalidArgumentException $expected) {}
}
$unissued = MaterialProcurementProjection::summarize($material,[],[]);
if ($unissued[0]['ordered_quantity_milli']!==0 || $unissued[0]['received_quantity_milli']!==0) {
    throw new RuntimeException('DRAFT_ORDER_COUNTED_AS_COMMITMENT');
}
// Invoice matching is not covered until Finance and procurement share a verified contract.
echo "OfficeProcurementChainProjectionTest OK\n";
