<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/WorkingBudget/MaterialSupplyPlanner.php';

use Brebo\Office\WorkingBudget\MaterialSupplyPlanner as P;

$checks = 0;
$expect = static function(bool $ok, string $message) use (&$checks): void {
    ++$checks;
    if (!$ok) throw new RuntimeException($message);
};
$reject = static function(callable $fn, string $message) use ($expect): void {
    try { $fn(); } catch (InvalidArgumentException $e) { $expect(true, $message); return; }
    $expect(false, $message);
};
$identity = ['article_code'=>'PUR-01', 'specification'=>'750 ml', 'unit'=>'st', 'location_id'=>'MAG-1'];
$stock = static fn(int $physical, int $reserved = 0): array =>
    $identity + ['physical_milli'=>$physical, 'reserved_milli'=>$reserved];
$policy = static fn(string $mode = 'project', int $min = 0, int $max = 0, int $pack = 1000, int $lead = 3): array =>
    ['mode'=>$mode, 'min_milli'=>$min, 'max_milli'=>$max, 'pack_milli'=>$pack, 'lead_days'=>$lead];
$demand = static fn(string $id, int $project, int $quantity, string $date = '2026-12-20', int $held = 0, int $issued = 0): array =>
    $identity + ['demand_id'=>$id, 'project_id'=>$project, 'quantity_milli'=>$quantity,
        'needed_on'=>$date, 'reserved_milli'=>$held, 'issued_milli'=>$issued];
$incoming = static fn(string $id, int $qty, ?string $date = '2026-12-18', ?string $assigned = null): array =>
    $identity + ['order_line_ref'=>$id, 'state'=>'issued', 'open_milli'=>$qty,
        'expected_on'=>$date, 'demand_id'=>$assigned];
$plan = static fn(array $s, array $p, array $d = [], array $i = []): array =>
    P::plan($s, $p, $d, $i, '2026-12-12', '2027-01-12');

// User's primary case: existing physical stock first, already committed
// purchase coverage once, remaining shortage only.
$d = $demand('D1', 1, 100000);
$i = $incoming('PO-1', 20000, '2026-12-18', 'D1');
$r = $plan($stock(40000, 10000), $policy(), [$d], [$i]);
$expect($r['opening_free_milli'] === 30000, 'Do not use reservations of other projects');
$expect($r['new_reservation_milli'] === 30000, 'Reserve physical free balance');
$expect($r['project_shortage_milli'] === 50000, 'Order only net shortage after commitment');
$expect($r['requirements'][0]['incoming_milli'] === 20000, 'Existing order credited once');
$expect($r['requirements'][0]['order_by'] === '2026-12-17', 'Lead time sets order deadline');
$expect($r['pack_rounded_proposal_milli'] === 50000, 'No phantom pack surplus');
$expect($r === $plan($stock(40000, 10000), $policy(), [$d], [$i]), 'Projection is deterministic and side-effect free');

$r = $plan($stock(100000), $policy(), [$d]);
$expect($r['new_reservation_milli'] === 100000 && $r['net_purchase_proposal_milli'] === 0, 'No purchase if stock suffices');
$r = $plan($stock(0), $policy(), [$d]);
$expect($r['project_shortage_milli'] === 100000, 'No stock: full uncovered requirement');

// Earlier project gets priority, even when input order is reversed.
$early = $demand('D-early', 2, 60000, '2026-12-15');
$late = $demand('D-late', 3, 60000, '2026-12-23');
$r = $plan($stock(70000), $policy(), [$late, $early], [$incoming('PO-share', 20000)]);
$expect($r['requirements'][0]['demand_id'] === 'D-early', 'Earliest need first');
$expect($r['requirements'][0]['new_reservation_milli'] === 60000, 'Earlier project receives stock');
$expect($r['requirements'][1]['new_reservation_milli'] === 10000, 'Later project cannot reuse reserved stock');
$expect($r['requirements'][1]['incoming_milli'] === 20000 && $r['project_shortage_milli'] === 30000, 'One open order balance allocated once');
$expect($r['unallocated_physical_milli'] === 0, 'No negative free stock');

// Existing reservation is included in total physical reserved; it is not
// both free stock and a new requirement. Issued material is not purchased again.
$r = $plan($stock(40000, 20000), $policy(), [$demand('D1', 1, 50000, '2026-12-20', 20000, 10000)]);
$expect($r['new_reservation_milli'] === 20000 && $r['project_shortage_milli'] === 0, 'No double count of already reserved/issued material');

// Dedicated supply cannot be borrowed by another project. Late or uncertain
// commitments generate warnings instead of automatic duplicate purchase.
$r = $plan($stock(0), $policy(), [$early, $late], [
    $incoming('PO-dedicated', 80000, '2026-12-28', 'D-late'),
    $incoming('PO-unknown', 20000, null),
    $incoming('PO-overdue', 10000, '2026-12-10'),
]);
$expect($r['requirements'][0]['incoming_milli'] === 30000, 'Only shared supply covers other project');
$expect($r['requirements'][0]['purchase_shortage_milli'] === 30000, 'Other project still needs its own purchase');
$expect($r['requirements'][1]['purchase_shortage_milli'] === 0, 'Do not duplicate dedicated commitment');
$expect($r['incoming_at_risk_milli'] === 90000, 'Unknown, overdue and late delivery marked at risk');
$expect($r['dedicated_surplus_milli'] === 20000, 'Project package surplus not silently free');

$r = $plan($stock(0), $policy('project', 0, 0, 1000, 7), [$early]);
$expect($r['requirements'][0]['order_by'] === '2026-12-08' && $r['requirements'][0]['order_late'], 'Past order-by date escalated');

// Top-down alone and combined with bottom-up. Do not separately order a
// refill against stock that is already allocated to a project.
$r = $plan($stock(19000), $policy('min_max', 20000, 50000, 10000));
$expect($r['min_max_replenishment_milli'] === 31000, 'Replenish to max only below minimum');
$expect($r['pack_rounded_proposal_milli'] === 40000 && $r['rounding_surplus_milli'] === 9000, 'Whole approved packs');
$r = $plan($stock(20000), $policy('min_max', 20000, 50000));
$expect($r['net_purchase_proposal_milli'] === 0, 'At minimum no refill');
$r = $plan($stock(40000, 10000), $policy('min_max', 20000, 50000, 25000), [$demand('D1', 1, 70000)]);
$expect($r['project_shortage_milli'] === 40000, 'Hybrid project shortage');
$expect($r['min_max_replenishment_milli'] === 50000, 'Replenish residual free stock to maximum');
$expect($r['net_purchase_proposal_milli'] === 90000 && $r['pack_rounded_proposal_milli'] === 100000, 'Combine project and refill before pack rounding');
$r = $plan($stock(0), $policy('min_max', 20000, 50000), [], [$incoming('PO-1', 50000, '2026-12-30')]);
$expect($r['min_max_replenishment_milli'] === 0 && $r['free_by_horizon_milli'] === 50000, 'Existing stock refill counted once');
$r = $plan($stock(0), $policy('min_max', 20000, 50000), [], [$incoming('PO-1', 50000, '2027-02-01')]);
$expect($r['min_max_replenishment_milli'] === 0 && $r['low_stock_by_horizon'], 'Late refill warns rather than duplicates');
$r = $plan($stock(0), $policy('project'), [], []);
$expect($r['net_purchase_proposal_milli'] === 0, 'Project article not replenished without need');

// Forward-looking replenishment deadlines follow actual projected free-stock pressure,
// not the date on which a forecast is viewed. Confirmed inbound stock is counted once.
$p=array_replace($policy('min_max',20000,50000,1000,3),['safety_days'=>1,'review_days'=>2]);
$r=$plan($stock(40000),$p,[$demand('LATE',1,30000,'2027-01-05')]);
$expect($r['first_minimum_pressure_on']==='2027-01-04'&&$r['replenishment_needed_on']==='2027-01-04','Future project allocation triggers dated stock pressure, not immediate refill');
$expect($r['min_max_replenishment_milli']===40000&&$r['replenishment_order_by']==='2026-12-31'&&$r['replenishment_review_by']==='2026-12-29','Refill deadline includes explicit safety and review buffer');
$expect(!$r['replenishment_review_due']&&$r['timing_policy_explicit'],'Future review deadline stays future');
$r=$plan($stock(15000),$policy('min_max',20000,50000,1000,3),[$demand('LATE',1,15000,'2027-01-05')],[$incoming('REFILL',10000,'2026-12-13')]);
$expect($r['first_minimum_pressure_on']==='2026-12-12'&&$r['persistent_minimum_pressure_on']==='2027-01-05','Temporary low stock resolved by confirmed receipt distinguished from later sustained pressure');
$expect($r['replenishment_needed_on']==='2027-01-05'&&$r['replenishment_order_by']==='2027-01-02','Later sustained pressure determines net refill deadline');
$r=$plan($stock(40000),$policy('min_max',20000,50000),[$demand('LATE',1,30000,'2027-01-05')],[$incoming('UNKNOWN',40000,null)]);
$expect($r['min_max_replenishment_milli']===0&&$r['first_minimum_pressure_on']==='2027-01-05'&&$r['replenishment_order_by']===null,'Unknown receipt date flags projected pressure without ordering duplicate commitment');
$p=array_replace($policy('project',0,0,1000,3),['safety_days'=>2,'review_days'=>2]);
$r=$plan($stock(0),$p,[$demand('D1',1,10000,'2026-12-20')],[$incoming('P1',5000,'2026-12-19','D1')]);
$req=$r['requirements'][0];
$expect($req['delivery_by']==='2026-12-18'&&$req['order_by']==='2026-12-15'&&$req['review_by']==='2026-12-13','Separate need, delivery, purchase and review dates');
$expect($req['incoming_buffer_at_risk_milli']===5000&&$req['incoming_at_risk_milli']===0,'Arrival after safety buffer is not falsely marked after execution start');
$expect($req['purchase_shortage_milli']===5000,'Buffer warning does not create second purchase for committed quantity');
$r=$plan($stock(0),$p,[$demand('D1',1,10000,'2026-12-19')]);
$expect($r['requirements'][0]['review_due']&&$r['requirements'][0]['review_by']==='2026-12-12','Review due today is visible');
$reject(fn()=> $plan($stock(0),array_replace($p,['review_days'=>-1])), 'Negative review buffer rejected');
$reject(fn()=> $plan($stock(0),array_replace($p,['safety_days'=>3651])), 'Unbounded safety buffer rejected');

// Reject unsafe or incomplete snapshots, cross-scope data and overflow.
$reject(fn()=> $plan($identity, $policy()), 'Missing physical count must not become zero');
$reject(fn()=> $plan($stock(1000, 2000), $policy()), 'Cannot reserve more than physical');
$reject(fn()=> $plan($stock(10000), $policy(), [$demand('D1', 1, 5000, '2026-12-20', 1000)]), 'Demand reservation must reconcile');
$reject(fn()=> $plan($stock(10000), $policy(), [$d, $d]), 'Duplicate demand rejected');
$reject(fn()=> $plan($stock(0), $policy(), [$d], [$i, $i]), 'Duplicate open order rejected');
$reject(fn()=> $plan($stock(0), $policy(), [$d], [array_replace($i,['state'=>'draft'])]), 'Draft is not confirmed incoming');
$reject(fn()=> $plan($stock(0), $policy(), [$d], [array_replace($i,['demand_id'=>'D2'])]), 'Assigned supply outside scope rejected');
foreach (['article_code'=>'OTHER', 'unit'=>'m', 'specification'=>'500 ml', 'location_id'=>'MAG-2'] as $field=>$value) {
    $reject(fn()=> $plan($stock(0), $policy(), [array_replace($d,[$field=>$value])]), 'Mismatched '.$field.' rejected');
    $reject(fn()=> $plan($stock(0), $policy(), [$d], [array_replace($i,[$field=>$value])]), 'Mismatched incoming '.$field.' rejected');
}
$reject(fn()=> $plan($stock(0), $policy('min_max', 5000, 1000)), 'Min cannot exceed max');
$reject(fn()=> $plan($stock(0), $policy('project', 0, 0, 0)), 'Missing approved pack rejected');
$reject(fn()=> $plan($stock(0), $policy('project', 1000, 2000)), 'Project mode cannot silently refill');
$reject(fn()=> $plan($stock(0), $policy(), [array_replace($d,['needed_on'=>'2026-02-30'])]), 'Invalid date rejected');
$reject(fn()=> $plan($stock(0), $policy(), [array_replace($d,['quantity_milli'=>1000.5])]), 'Fractional milli rejected');
$reject(fn()=> $plan($stock(0), $policy(), [$demand('A',1,PHP_INT_MAX), $demand('B',2,1)]), 'Sum overflow rejected');
$reject(fn()=> $plan($stock(0), $policy('project',0,0,1000), [$demand('A',1,PHP_INT_MAX)]), 'Pack rounding overflow rejected');

echo 'MATERIAL_SUPPLY_PLANNER=PASS checks='.$checks.PHP_EOL;
