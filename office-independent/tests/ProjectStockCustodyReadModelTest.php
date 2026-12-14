<?php
declare(strict_types=1);

use Brebo\Office\WorkingBudget\ProjectStockCustodyReadModel;
use Brebo\Office\WorkingBudget\StockLedgerService;
use Brebo\Office\WorkingBudget\PurchaseOrderService;
use Brebo\Office\WorkingBudget\PurchaseOrderIssueService;

require_once dirname(__DIR__).'/src/WorkingBudget/ProjectStockCustodyReadModel.php';

/** MariaDB integration for the existing central stock ledger; no second ledger. */
function stockCustodyReadModelTest(
    PDO $db,
    StockLedgerService $stock,
    PurchaseOrderService $orders,
    PurchaseOrderIssueService $issue,
    int $position
): void {
    $flags=['OFFICE_BASE_PATH','OFFICE_TEST_STOCK_ENABLED','OFFICE_TEST_STOCK_SCHEMA_VERIFIED','OFFICE_TEST_WORK_BUDGET_PANEL_ENABLED'];
    $previous=[];foreach($flags as $flag)$previous[$flag]=getenv($flag);
    $hadStock=(int)$db->query("SELECT COUNT(*) FROM office_module_permissions WHERE operator_id='10' AND module='stock' AND permission='read'")->fetchColumn()>0;
    $hadFinance=(int)$db->query("SELECT COUNT(*) FROM office_module_permissions WHERE operator_id='10' AND module='finance' AND permission='read'")->fetchColumn()>0;
    $hadMembership=(int)$db->query('SELECT COUNT(*) FROM office_project_memberships WHERE project_id=28 AND operator_id=10')->fetchColumn()>0;
    try {
        putenv('OFFICE_BASE_PATH=/office-test');
        putenv('OFFICE_TEST_STOCK_ENABLED=enabled');
        putenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED=enabled');
        putenv('OFFICE_TEST_WORK_BUDGET_PANEL_ENABLED=enabled');
        $db->exec("INSERT IGNORE INTO office_module_permissions(operator_id,module,permission)
            VALUES('10','stock','read'),('10','finance','read')");

        $stock->issueReserved(10,28,2801,$position,50000,stockKey('custody-ordinary-issue'),'Uitgifte fixture');
        $stock->returnIssued(10,28,2801,$position,10000,stockKey('custody-ordinary-return'),'Herbruikbaar retour fixture',true);

        // A normal issued order exercises the same canonical receipt + stock ledger
        // without enabling the separate stock-procurement approval feature.
        $order=$orders->createDraft(28,10,88,'CUSTODY-READMODEL-28',[
            ['baseline_line_id'=>2801,'quantity_milli'=>50000,'unit_price_cents'=>500],
        ]);
        $q=$db->prepare('SELECT id FROM office_work_budget_purchase_order_lines WHERE order_id=?');
        $q->execute([$order]);$orderLine=(int)$q->fetchColumn();
        if($orderLine<1)throw new RuntimeException('Custody receipt order line missing.');
        $issue->issue(28,$order,10);
        $receipt=$stock->receiveToStock(10,28,2801,$orderLine,$position,50000,
            stockKey('custody-receipt'),'Magazijnontvangst fixture',static fn(int $p,int $l,int $ol,int $a,int $loc,int $q,string $key):bool=>true);
        $receiptId=(int)$receipt['receipt_id'];
        $stock->issueReceipt(10,28,2801,$position,$receiptId,20000,stockKey('custody-receipt-issue'),'Naar werkpakket fixture');
        $stock->returnReceipt(10,28,2801,$position,$receiptId,5000,stockKey('custody-receipt-return'),'Herbruikbaar retour fixture',true);
        $stock->releaseReceipt(10,28,2801,$position,$receiptId,10000,stockKey('custody-receipt-release'),'Niet meer nodig fixture');

        $reader=new ProjectStockCustodyReadModel($db);
        $view=$reader->forProject(10,28);
        if(!is_array($view)||$view['baseline_id']!==28||$view['unmatched_count']!==0
            ||$view['complete_consumption_proven']!==false||count($view['rows'])!==1) {
            throw new RuntimeException('Project stock custody view missing or incomplete.');
        }
        $row=$view['rows'][0];
        stockExpect($row['budget_milli']===300000&&$row['reserved_milli']===170000
            &&$row['warehouse_received_milli']===50000&&$row['issued_milli']===70000
            &&$row['returned_milli']===15000&&$row['released_receipt_milli']===10000
            &&$row['net_issued_milli']===55000,'Ordinary and receipt movements reconcile to one accepted material line');
        stockExpect($row['actual_consumption_milli']===null&&$row['actual_consumption_cost_cents']===null,
            'Issued material is never represented as actual consumption or cost');
        $html=ProjectStockCustodyReadModel::render($view);
        stockExpect(str_contains($html,'Magazijn ontvangen')&&str_contains($html,'Ontvangst vrijgegeven')
            &&str_contains($html,'Netto uitgegeven')&&str_contains($html,'Werkelijk verbruik')
            &&str_contains($html,'Niet vastgesteld')&&str_contains($html,'niet werkelijk verwerkt materiaal')
            &&!str_contains($html,'style='),'Central stock custody panel is explicit and uses external CSS');

        // A changed movement balance must fail closed even when the allocation still looks plausible.
        $event=$db->query("SELECT id,result_json FROM office_stock_events
            WHERE project_id=28 AND baseline_line_id=2801 AND event_type='issue'
            ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if(!is_array($event))throw new RuntimeException('Ordinary stock issue evidence missing.');
        $original=(string)$event['result_json'];
        $tampered=json_decode($original,true,64,JSON_THROW_ON_ERROR);
        ++$tampered['after']['physical_milli'];
        $update=$db->prepare('UPDATE office_stock_events SET result_json=? WHERE id=?');
        $update->execute([json_encode($tampered,JSON_THROW_ON_ERROR),$event['id']]);
        stockReject(fn()=>$reader->forProject(10,28),'Tampered stock movement balance is rejected');
        $update->execute([$original,$event['id']]);

        $db->exec("DELETE FROM office_module_permissions WHERE operator_id='10' AND module='stock' AND permission='read'");
        stockReject(fn()=>$reader->forProject(10,28),'Stock read permission is mandatory');
        $db->exec("INSERT IGNORE INTO office_module_permissions VALUES('10','stock','read')");
        $db->exec("DELETE FROM office_module_permissions WHERE operator_id='10' AND module='finance' AND permission='read'");
        stockReject(fn()=>$reader->forProject(10,28),'Finance read permission is mandatory');
        $db->exec("INSERT IGNORE INTO office_module_permissions VALUES('10','finance','read')");
        $db->exec("DELETE FROM office_project_memberships WHERE project_id=28 AND operator_id=10");
        stockReject(fn()=>$reader->forProject(10,28),'Native project membership is mandatory');
        $db->exec("INSERT INTO office_project_memberships(project_id,operator_id,permission) VALUES(28,10,'manage')");
        putenv('OFFICE_TEST_STOCK_ENABLED=disabled');
        stockReject(fn()=>$reader->forProject(10,28),'Stock feature flag is mandatory');
        putenv('OFFICE_TEST_STOCK_ENABLED=enabled');
        echo "OFFICE_PROJECT_STOCK_CUSTODY_READ_MODEL=PASS\n";
    } finally {
        if($hadMembership)$db->exec("INSERT IGNORE INTO office_project_memberships(project_id,operator_id,permission) VALUES(28,10,'manage')");
        if(!$hadStock)$db->exec("DELETE FROM office_module_permissions WHERE operator_id='10' AND module='stock' AND permission='read'");
        if(!$hadFinance)$db->exec("DELETE FROM office_module_permissions WHERE operator_id='10' AND module='finance' AND permission='read'");
        foreach($previous as $flag=>$value)putenv($value===false?$flag:$flag.'='.$value);
    }
}
