<?php
declare(strict_types=1);

use Brebo\Office\WorkingBudget\StockLotPickPlanner;
use Brebo\Office\WorkingBudget\StockLedgerService;
use Brebo\Office\WorkingBudget\PurchaseOrderService;
use Brebo\Office\WorkingBudget\PurchaseOrderIssueService;

function stockReceiptPickFixture(PDO $db,StockLedgerService $stock,PurchaseOrderService $po,PurchaseOrderIssueService $issue):void
{
    $scope=['position_id'=>1,'project_id'=>2,'baseline_line_id'=>3,'catalogue_article_id'=>4,'revision'=>7,
        'held_milli'=>9000,'article_key'=>str_repeat('a',64)];
    $lot=static fn(int $id,int $n,string $received,?string $expiry,string $quality='verified_usable',string $kind='dated'):array=>
        array_replace($scope,['lot_id'=>$id,'held_milli'=>$n,'received_at'=>$received,'expires_on'=>$expiry,
            'quality_state'=>$quality,'expiry_kind'=>$kind,'evidence_ref'=>'FIXTURE-LABEL-'.$id]);
    $rows=[$lot(1,3000,'2026-01-01 09:00:00','2027-01-20'),$lot(2,4000,'2026-01-02 09:00:00','2027-01-10'),
        $lot(3,2000,'2026-01-03 09:00:00','2027-01-03')];
    $plan=StockLotPickPlanner::plan($scope,$rows,5000,'FEFO','2027-01-01','2027-01-03');
    stockExpect($plan['status']==='ready'&&array_column($plan['allocations'],'lot_id')===[2,1]
        &&array_column($plan['allocations'],'quantity_milli')===[4000,1000],'FEFO: expiry, then receipt order; exact split');
    stockExpect($plan['excluded']===[['lot_id'=>3,'held_milli'=>2000,'reason'=>'EXPIRED_AT_USE']],'Expiry on use date blocks issue');
    stockExpect($plan===StockLotPickPlanner::plan($scope,array_reverse($rows),5000,'FEFO','2027-01-01','2027-01-03'),'Stable pick and hash regardless of input order');
    $short=StockLotPickPlanner::plan($scope,$rows,8000,'FEFO','2027-01-01','2027-01-03');
    stockExpect($short['status']==='shortage'&&$short['shortage_milli']===1000&&$short['blocked_milli']===2000,'No invented available stock');
    $fifo=array_map(static fn(array $r):array=>array_replace($r,['expires_on'=>null,'expiry_kind'=>'not_applicable']),$rows);
    $fifoPlan=StockLotPickPlanner::plan($scope,$fifo,5000,'FIFO','2027-01-01','2027-01-03');
    stockExpect(array_column($fifoPlan['allocations'],'lot_id')===[1,2]&&array_column($fifoPlan['allocations'],'quantity_milli')===[3000,2000],'FIFO oldest first');
    $tie=$fifo;$tie[1]['received_at']=$tie[0]['received_at'];
    stockExpect(array_column(StockLotPickPlanner::plan($scope,array_reverse($tie),5000,'FIFO','2027-01-01','2027-01-03')['allocations'],'lot_id')===[1,2],'Stable receipt ID tie break');
    stockExpect(StockLotPickPlanner::plan($scope,$rows,1000,'FIFO','2027-01-01','2027-01-03')['status']==='shortage','Dated materials cannot silently use FIFO');
    $blocked=$fifo;$blocked[0]['quality_state']='quarantine';$blocked[1]['expiry_kind']='unknown';$blocked[2]['received_at']='2027-02-01 00:00:00';
    stockExpect(StockLotPickPlanner::plan($scope,$blocked,1,'FIFO','2027-01-01','2027-01-03')['usable_milli']===0,'Quarantine, unknown expiry and future receipt excluded');
    $bad=$fifo;$bad[1]['lot_id']=1;stockReject(fn()=>StockLotPickPlanner::plan($scope,$bad,1,'FIFO','2027-01-01','2027-01-03'),'Duplicate lot rejected');
    $bad=$fifo;$bad[0]['project_id']=99;stockReject(fn()=>StockLotPickPlanner::plan($scope,$bad,1,'FIFO','2027-01-01','2027-01-03'),'Other project rejected');
    $bad=$fifo;$bad[0]['article_key']=str_repeat('b',64);stockReject(fn()=>StockLotPickPlanner::plan($scope,$bad,1,'FIFO','2027-01-01','2027-01-03'),'Other article rejected');
    stockReject(fn()=>StockLotPickPlanner::plan($scope,array_slice($fifo,0,2),1,'FIFO','2027-01-01','2027-01-03'),'Incomplete lot allocation rejected');
    $bad=$rows;$bad[0]['expires_on']='2027-02-30';stockReject(fn()=>StockLotPickPlanner::plan($scope,$bad,1,'FEFO','2027-01-01','2027-01-03'),'Invalid expiry rejected');

    // Isolated fixture uses real stock ledger and canonical issued purchase/receipt rows.
    $project=9171;$line=9171;
    $db->exec("INSERT INTO office_calc_crm_acceptance_transfers VALUES(9171,9171)");
    $db->exec("INSERT INTO office_calc_work_budget_baselines VALUES(9171,9171,'2026-12-01 09:00:00',1)");
    $db->exec("INSERT INTO office_calc_work_budget_lines VALUES(9171,9171,'material','0.000','9.0000')");
    $db->exec("INSERT INTO office_work_budget_material_identity(baseline_line_id,article_code,specification,unit)VALUES(9171,'KIT-01','300 ml','st')");
    $location=$stock->registerLocation(10,'LOT-FIXTURE-9171','FIFO FEFO fixture');$position=$stock->registerPosition(10,$location,1);
    $stock->recordCount(10,$position,0,0,stockKey('lot-opening'),'Fixture opening');
    $order=$po->createDraft($project,10,88,'LOT-FIXTURE-ORDER',[['baseline_line_id'=>$line,'quantity_milli'=>9000,'unit_price_cents'=>500]]);
    $issue->issue($project,$order,10);
    $q=$db->prepare('SELECT id FROM office_work_budget_purchase_order_lines WHERE order_id=?');$q->execute([$order]);$orderLine=(int)$q->fetchColumn();
    $a=$stock->receiveToStock(10,$project,$line,$orderLine,$position,3000,stockKey('lot-a'),'Fixture A',static fn()=>true)['receipt_id'];
    $b=$stock->receiveToStock(10,$project,$line,$orderLine,$position,4000,stockKey('lot-b'),'Fixture B',static fn()=>true)['receipt_id'];
    $c=$stock->receiveToStock(10,$project,$line,$orderLine,$position,2000,stockKey('lot-c'),'Fixture C',static fn()=>true)['receipt_id'];
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Amsterdam'));
    $day=$today->format('Y-m-d');$next=$today->modify('+1 day')->format('Y-m-d');
    $date=$db->prepare('UPDATE office_work_budget_receipts SET received_at=? WHERE id=?');
    foreach([[$a,3],[$b,2],[$c,1]]as[$id,$ago])$date->execute([$today->modify('-'.$ago.' day')->format('Y-m-d').' 09:00:00',$id]);
    $fifoPolicy=static fn()=> 'FIFO';$fefoPolicy=static fn()=> 'FEFO';
    $fifoEvidence=static fn(int $id)=>['expiry_kind'=>'not_applicable','expires_on'=>null,'quality_state'=>'verified_usable','evidence_ref'=>'FIXTURE-LABEL-'.$id];
    $expiry=[$a=>$today->modify('+20 days')->format('Y-m-d'),$b=>$today->modify('+10 days')->format('Y-m-d'),$c=>$next];
    $fefoEvidence=static fn(int $id)=>['expiry_kind'=>'dated','expires_on'=>$expiry[$id],'quality_state'=>'verified_usable','evidence_ref'=>'FIXTURE-LABEL-'.$id];
    $before=$stock->snapshot(10,$position);
    $events=(int)$db->query('SELECT COUNT(*) FROM office_stock_events')->fetchColumn();
    $fp=$stock->previewReceiptPick(10,$project,$line,$position,5000,$next,$fifoPolicy,$fifoEvidence);
    stockExpect(array_column($fp['allocations'],'lot_id')===[$a,$b],'Database receipt FIFO');
    $ep=$stock->previewReceiptPick(10,$project,$line,$position,5000,$next,$fefoPolicy,$fefoEvidence);
    stockExpect(array_column($ep['allocations'],'lot_id')===[$b,$a]&&$ep['excluded'][0]['lot_id']===$c,'Database receipt FEFO');
    stockExpect($stock->snapshot(10,$position)===$before&&(int)$db->query('SELECT COUNT(*) FROM office_stock_events')->fetchColumn()===$events,'Preview does not post stock');
    $none=$stock->previewReceiptPick(10,$project,$line,$position,1000,$day,$fefoPolicy,static fn()=>null);
    stockExpect($none['status']==='shortage'&&$none['usable_milli']===0,'Absent label evidence cannot imply usability');
    stockReject(fn()=>$stock->issueReceiptPick(10,$project,$line,$position,$none,stockKey('lot-short'),'Fixture shortage',$fefoPolicy,$fefoEvidence),'Shortage cannot be partially posted');
    stockReject(fn()=>$stock->previewReceiptPick(11,$project,$line,$position,1000,$day,$fifoPolicy,$fifoEvidence),'Pick ACL');
    stockReject(fn()=>$stock->issueReceiptPick(10,$project,$line,$position,$fp,stockKey('lot-changed-policy'),'Fixture stale policy',$fefoPolicy,$fefoEvidence),'Policy change invalidates prior pick');
    $db->exec("CREATE TRIGGER fixture_fail_lot_audit BEFORE INSERT ON office_stock_events FOR EACH ROW BEGIN IF NEW.event_type='issue_receipt' AND NEW.result_json LIKE '%\"step\":2,%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture second lot audit failure'; END IF; END");
    $failed=false;
    try{$stock->issueReceiptPick(10,$project,$line,$position,$ep,stockKey('lot-rollback'),'Fixture rollback',$fefoPolicy,$fefoEvidence);}
    catch(PDOException $e){$failed=true;}
    finally{$db->exec('DROP TRIGGER fixture_fail_lot_audit');}
    stockExpect($failed&&$stock->snapshot(10,$position)===$before
        &&(int)$db->query('SELECT COUNT(*) FROM office_stock_events')->fetchColumn()===$events,'Second audit failure rolls back whole multi-lot issue');
    $done=$stock->issueReceiptPick(10,$project,$line,$position,$ep,stockKey('lot-issue'),'Fixture approved FEFO',$fefoPolicy,$fefoEvidence);
    stockExpect(array_column($done['movements'],'receipt_id')===[$b,$a]
        &&array_column($done['movements'],'quantity_milli')===[4000,1000],'Atomic canonical FEFO issue');
    stockExpect($done['movements'][0]['lot_pick']['plan_sha256']===$ep['plan_sha256']
        &&$done['movements'][1]['lot_pick']['step']===2,'Exact policy and evidence persisted in existing event history');
    $after=$stock->snapshot(10,$position);
    stockExpect($after['physical_milli']===4000&&$after['reserved_milli']===4000,'Physical and held balances decrease exactly once');
    stockExpect($done===$stock->issueReceiptPick(10,$project,$line,$position,$ep,stockKey('lot-issue'),'Fixture approved FEFO',$fefoPolicy,$fefoEvidence)
        &&$stock->snapshot(10,$position)===$after,'Whole approved pick retry is idempotent');
    stockReject(fn()=>$stock->issueReceiptPick(10,$project,$line,$position,$ep,stockKey('lot-issue'),'Different reason',$fefoPolicy,$fefoEvidence),'Batch key payload collision rejected');
    stockReject(fn()=>$stock->issueReceiptPick(10,$project,$line,$position,$fp,stockKey('lot-stale'),'Fixture stale',$fifoPolicy,$fifoEvidence),'Changed physical revision invalidates proposal');
    stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_events')->fetchColumn()===$events+2,'Only two canonical issue events; no second stock ledger');
    echo "OFFICE_STOCK_LOT_FIFO_FEFO=PASS\n";
}
