<?php
declare(strict_types=1);

use Brebo\Office\WorkingBudget\StockPurchaseControl;
use Brebo\Office\WorkingBudget\PurchaseOrderIssueService;
use Brebo\Office\WorkingBudget\PurchaseOrderService;
use Brebo\Office\WorkingBudget\PurchaseReceiptService;
use Brebo\Office\Governance\OfficeGovernanceSchema;
use Brebo\Office\Governance\OfficeGovernanceService;
use Brebo\Office\Governance\Infrastructure\PdoOfficeGovernanceStore;

/** Run after stock + authenticated workspace fixtures on the same disposable database. */
function stockPurchaseControlFixture(PDO $db):void
{
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='office_stock_ledger_ci')throw new RuntimeException('Wrong fixture database.');
    require_once dirname(__DIR__).'/src/WorkingBudget/StockPurchaseControl.php';
    $db->exec('CREATE TABLE office_buildings(id BIGINT UNSIGNED PRIMARY KEY,building_name VARCHAR(190)) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_project_buildings(project_id BIGINT UNSIGNED NOT NULL,building_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(project_id,building_id)) ENGINE=InnoDB');
    $db->exec('CREATE TABLE IF NOT EXISTS office_project_memberships(project_id BIGINT UNSIGNED NOT NULL,operator_id BIGINT UNSIGNED NOT NULL,permission VARCHAR(32),PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_crm_relations(id BIGINT UNSIGNED PRIMARY KEY,display_name VARCHAR(190),status VARCHAR(32)) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_crm_relation_roles(relation_id BIGINT UNSIGNED NOT NULL,role_code VARCHAR(32),PRIMARY KEY(relation_id,role_code)) ENGINE=InnoDB');
    foreach(OfficeGovernanceSchema::statements('mysql') as $sql)$db->exec($sql);
    $db->exec("INSERT INTO office_crm_relations VALUES(88,'Fixture Leverancier','active')");
    $db->exec("INSERT INTO office_crm_relation_roles VALUES(88,'supplier')");
    foreach([13,15,18] as $project){
        $db->prepare('INSERT INTO office_projects VALUES(?,?)')->execute([$project,'Fixture project '.$project]);
        $db->prepare('INSERT INTO office_buildings VALUES(?,?)')->execute([$project,'Fixture gebouw '.$project]);
        $db->prepare('INSERT INTO office_project_buildings VALUES(?,?)')->execute([$project,$project]);
        foreach([10,30,31] as $actor)$db->prepare("INSERT INTO office_project_memberships VALUES(?,?,'manage') ON DUPLICATE KEY UPDATE permission='manage'")->execute([$project,$actor]);
    }
    foreach([10=>['read','write','approve','award','receive'],30=>['read','write','approve'],31=>['read','write']] as $actor=>$permissions){
        foreach($permissions as $permission)$db->prepare("INSERT INTO office_module_permissions(operator_id,module,permission) VALUES(?,'procurement',?)")->execute([$actor,$permission]);
    }
    $auto=(int)$db->query('SELECT order_id FROM office_stock_procurement_actions WHERE project_id=13 AND order_id IS NOT NULL')->fetchColumn();
    $auto18=(int)$db->query('SELECT order_id FROM office_stock_procurement_actions WHERE project_id=18 AND order_id IS NOT NULL')->fetchColumn();
    stockExpect($auto>0&&$auto18>0,'Automatic material orders available for review');
    $issue=new PurchaseOrderIssueService($db,static fn()=>true);
    $orders=new PurchaseOrderService($db,static fn()=>true);
    $receipt=new PurchaseReceiptService($db,static fn()=>true);
    $governance=new OfficeGovernanceService(new PdoOfficeGovernanceStore($db));
    $legacyInput=static fn(int $project,string $key):array=>[
        'project_id'=>$project,'building_id'=>$project,'id'=>0,'revision'=>0,'command'=>stockKey($key),
        'title'=>'Bestaande inkoopopdracht','status'=>'draft','supplier_relation_id'=>88,
        'quantity'=>1,'unit_price_cents'=>500,'description'=>'Fixture','due_date'=>'2026-12-20',
        'owner'=>'10','selection_reason'=>'Fixture bron','evidence'=>'',
    ];
    $keys=['OFFICE_BASE_PATH','OFFICE_TEST_STOCK_ENABLED','OFFICE_TEST_STOCK_SCHEMA_VERIFIED','OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED'];
    $prior=[];foreach($keys as $key)$prior[$key]=getenv($key);
    try {
        putenv('OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED=disabled');
        stockReject(fn()=>$issue->issue(13,$auto,10,'Geen controle'),'Automatic order cannot bypass disabled procurement control');
        $legacy18=$governance->save('10','procurement',$legacyInput(18,'legacy-existing'));
        $legacy15=$governance->save('10','procurement',$legacyInput(15,'legacy-before-auto'));
        stockExpect($legacy18['id']>0&&$legacy15['id']>0,'Fixture represents pre-existing legacy orders');
        putenv('OFFICE_BASE_PATH=/office-test');
        putenv('OFFICE_TEST_STOCK_ENABLED=enabled');
        putenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED=enabled');
        putenv('OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED=enabled');

        $view=StockPurchaseControl::review($db,13,$auto,30);
        $hash=$view['hash'];
        $view18=StockPurchaseControl::review($db,18,$auto18,30);
        $hash18=$view18['hash'];
        stockExpect($view['can_approve']===true&&$view['can_issue']===false&&$view['article_code']==='KIT-01'
            &&$view['quantity_milli']===50000&&$view['supplier_name']==='Fixture Leverancier','Exact canonical order displayed to independent reviewer');
        stockExpect($view18['conflict']===true&&!$view18['can_approve'],'Legacy source conflict visible without enabling action');
        stockExpect(!StockPurchaseControl::review($db,13,$auto,10)['can_approve'],'Maker may view, not approve');
        stockExpect(!StockPurchaseControl::review($db,13,$auto,31)['can_approve'],'Unprivileged reviewer sees no approval action');
        stockReject(fn()=>StockPurchaseControl::review($db,13,$auto,32),'No read access to order evidence');
        stockReject(fn()=>StockPurchaseControl::review($db,18,$auto,30),'Cross-project material order cannot be opened');
        stockExpect(count(StockPurchaseControl::listing($db,13,30)['rows'])===1,'Only canonical generated order listed once, not legacy manual order');
        stockReject(fn()=>StockPurchaseControl::listing($db,13,32),'Listing requires native procurement read permission');
        stockReject(fn()=>StockPurchaseControl::approve($db,13,$auto,30,'Geen hash'),'Review hash is mandatory');
        stockReject(fn()=>StockPurchaseControl::approve($db,13,$auto,30,'Verouderde hash',str_repeat('0',64)),'Stale review hash blocked');
        stockReject(fn()=>$issue->issue(13,$auto,10,'Bestelbonbewijs',$hash),'Draft cannot be issued without approval');
        stockReject(fn()=>StockPurchaseControl::approve($db,13,$auto,10,'Zelf',$hash),'Maker cannot approve even with mandate');
        stockReject(fn()=>StockPurchaseControl::approve($db,13,$auto,31,'Geen mandaat',$hash),'Existing procurement approve mandate required');
        stockReject(fn()=>StockPurchaseControl::approve($db,18,$auto18,30,'Overlap',$hash18),'Existing legacy procurement blocks approval');
        stockReject(fn()=>$governance->save('10','procurement',$legacyInput(13,'duplicate-route')),'Existing Inkoop writer blocks second procurement route');
        stockExpect((int)$db->query('SELECT COUNT(*) FROM office_procurement_orders WHERE project_id=13')->fetchColumn()===0,'No mirrored governance order created');
        stockReject(fn()=>$orders->createDraft(13,10,88,'OTHER-MANUAL',[['baseline_line_id'=>13,'quantity_milli'=>1000,'unit_price_cents'=>500]]),'Alternate manual material draft is blocked');
        stockReject(fn()=>$orders->createDraft(15,10,88,'STOCK-FAKE',[['baseline_line_id'=>15,'quantity_milli'=>1000,'unit_price_cents'=>500]]),'Automatic reference namespace is reserved');

        $stock=stockFixtureService($db);
        $loc=$stock->registerLocation(10,'CTRL-MAG','Control fixture');
        $pos=$stock->registerPosition(10,$loc,1);
        $stock->recordCount(10,$pos,1000,0,stockKey('ctrl-count'),'Fixture');
        $before=$stock->snapshot(10,$pos);
        stockReject(fn()=>$stock->reserveAndDraftForLine(10,15,15,stockKey('ctrl-conflict'),stockFixtureScope([$loc]),stockFixtureOffer()),
            'Existing legacy order blocks automatic shortfall draft');
        stockExpect($stock->snapshot(10,$pos)===$before,'Legacy overlap rolls back reservation');
        stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_procurement_actions WHERE project_id=15')->fetchColumn()===0,'No procurement action after conflict');

        $a=StockPurchaseControl::approve($db,13,$auto,30,'Exacte materiaalregel gecontroleerd',$hash);
        stockExpect($a['approved']===true&&strlen($a['order_sha256'])===64,'Independent approval saved with exact hash');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,13,$auto,10,50000,0,'2027-03-19','Concept is geen order',$hash),'Draft cannot promise supply');
        $afterApproval=StockPurchaseControl::review($db,13,$auto,10);
        stockExpect($afterApproval['approval_matches']&&$afterApproval['can_issue']&&!$afterApproval['can_approve'],'Approved content can be issued only by an award actor');
        stockReject(fn()=>$issue->issue(13,$auto,10,'Bewijs',str_repeat('0',64)),'Issue requires exact reviewed hash');
        $retry=StockPurchaseControl::approve($db,13,$auto,30,'Exacte materiaalregel gecontroleerd',$hash);
        stockExpect($retry['approved']===false&&$retry['order_sha256']===$a['order_sha256'],'Approval retry does not duplicate evidence');
        stockReject(fn()=>StockPurchaseControl::approve($db,13,$auto,30,'Andere reden',$hash),'Immutable review reason cannot be replaced');
        stockReject(fn()=>$issue->issue(13,$auto,31,'Bewijs',$hash),'Existing award mandate required');
        stockReject(fn()=>$issue->issue(13,$auto,10,null,$hash),'Explicit issue evidence required');
        $db->exec("UPDATE office_work_budget_purchase_order_lines SET unit_price_cents=unit_price_cents+1 WHERE order_id=$auto");
        stockReject(fn()=>$issue->issue(13,$auto,10,'Bewijs',$hash),'Changed price invalidates approval');
        $db->exec("UPDATE office_work_budget_purchase_order_lines SET unit_price_cents=unit_price_cents-1 WHERE order_id=$auto");
        $db->exec("UPDATE office_work_budget_purchase_orders SET order_ref='CHANGED-REF' WHERE id=$auto");
        stockReject(fn()=>$issue->issue(13,$auto,10,'Bewijs',$hash),'Changed reference cannot bypass automatic provenance');
        $q=$db->prepare("UPDATE office_work_budget_purchase_orders SET order_ref=? WHERE id=?");$q->execute(['STOCK-'.stockKey('auto'),$auto]);
        $db->exec("DELETE FROM office_module_permissions WHERE operator_id='30' AND module='procurement' AND permission='approve'");
        stockReject(fn()=>$issue->issue(13,$auto,10,'Bewijs',$hash),'Reviewer mandate must still be valid before issue');
        $db->exec("INSERT INTO office_module_permissions VALUES('30','procurement','approve')");
        $db->exec("UPDATE office_crm_relations SET status='inactive' WHERE id=88");
        stockReject(fn()=>$issue->issue(13,$auto,10,'Bewijs',$hash),'Inactive supplier blocks issue');
        $db->exec("UPDATE office_crm_relations SET status='active' WHERE id=88");
        $db->exec("CREATE TRIGGER fixture_fail_stock_issue BEFORE UPDATE ON office_work_budget_purchase_orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture issue failure'");
        $failed=false;
        try{$issue->issue(13,$auto,10,'Bestelbonbewijs',$hash);}catch(PDOException $e){$failed=true;}
        $db->exec('DROP TRIGGER fixture_fail_stock_issue');
        stockExpect($failed&&$db->query("SELECT issued_by FROM office_stock_purchase_approvals WHERE order_id=$auto")->fetchColumn()===null,
            'Failed issue rolls back approval issue evidence');
        stockExpect($db->query("SELECT status FROM office_work_budget_purchase_orders WHERE id=$auto")->fetchColumn()==='draft','Failed issue leaves draft');
        stockExpect($issue->issue(13,$auto,10,'Bestelbonbewijs',$hash)['issued']===true,'Existing order issued after four-eyes review');
        stockExpect($issue->issue(13,$auto,10,'Bestelbonbewijs',$hash)['issued']===false,'Issue is idempotent');
        stockReject(fn()=>$issue->issue(13,$auto,10,'Andere bewijsreferentie',$hash),'Issue evidence cannot be replaced');
        $r=$db->query("SELECT approved_by,issued_by,issue_evidence FROM office_stock_purchase_approvals WHERE order_id=$auto")->fetch(PDO::FETCH_ASSOC);
        stockExpect((int)$r['approved_by']===30&&(int)$r['issued_by']===10&&$r['issue_evidence']==='Bestelbonbewijs','Separate reviewer and issuer provenance persisted');
        $orderLine=(int)$db->query("SELECT id FROM office_work_budget_purchase_order_lines WHERE order_id=$auto")->fetchColumn();
        $current=StockPurchaseControl::review($db,13,$auto,10)['delivery'];
        stockExpect($current['state']==='unconfirmed'&&$current['open_milli']===50000&&$current['revision']===0,'Issued order is not a confirmed delivery');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,13,$auto,32,50000,0,'2027-03-19','Geen recht',$hash),'Delivery requires existing procurement authority');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,18,$auto,10,50000,0,'2027-03-19','Verkeerd project',$hash),'Cross-project delivery rejected');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,13,$auto,10,50000,0,'2027-02-30','Ongeldige datum',$hash),'Impossible calendar date rejected');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,13,$auto,10,50000,0,'2027-03-19','Oude inhoud',str_repeat('0',64)),'Exact order hash required for delivery confirmation');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,13,$auto,10,49000,0,'2027-03-19','Onjuist restant',$hash),'Partial confirmation cannot masquerade as full balance');
        $confirmed=StockPurchaseControl::confirmDelivery($db,13,$auto,10,50000,0,'2027-03-19','Leverancier bevestiging L1',$hash);
        stockExpect($confirmed['state']==='confirmed'&&$confirmed['expected_on']==='2027-03-19'&&$confirmed['revision']===1,'Actual supplier confirmation linked to canonical open order');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,13,$auto,10,50000,0,'2027-03-25','Verouderd',$hash),'Stale revision cannot change confirmation');
        $delivery=$receipt->receive(13,$orderLine,10,1000,stockKey('approved-delivery'));
        $current=StockPurchaseControl::review($db,13,$auto,10)['delivery'];
        stockExpect($current['open_milli']===49000&&$current['received_milli']===1000&&$current['expected_on']==='2027-03-19','Existing partial receipt reduces remaining confirmed balance');
        stockReject(fn()=>StockPurchaseControl::confirmDelivery($db,13,$auto,10,50000,1,'2027-03-25','Oud openstaand saldo',$hash),'Receipt since review blocks outdated delivery confirmation');
        $revoked=StockPurchaseControl::confirmDelivery($db,13,$auto,10,49000,1,null,'Leverancier trekt datum in',$hash);
        stockExpect($revoked['state']==='unconfirmed'&&$revoked['expected_on']===null&&$revoked['revision']===2,'Revoked supplier date is unknown, not zero');
        $db->exec("CREATE TRIGGER fixture_fail_delivery_confirmation BEFORE INSERT ON office_stock_delivery_confirmations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture delivery audit failure'");
        $failed=false;
        try{StockPurchaseControl::confirmDelivery($db,13,$auto,10,49000,2,'2027-03-25','Nieuwe bevestiging',$hash);}catch(PDOException $e){$failed=true;}
        $db->exec('DROP TRIGGER fixture_fail_delivery_confirmation');
        stockExpect($failed&&StockPurchaseControl::review($db,13,$auto,10)['delivery']['revision']===2,'Confirmation failure preserves prior evidence');
        $confirmed=StockPurchaseControl::confirmDelivery($db,13,$auto,10,49000,2,'2027-03-25','Leverancier bevestiging L2',$hash);
        stockExpect($confirmed['revision']===3&&$confirmed['expected_on']==='2027-03-25','Revised confirmation replaces forecast, preserves history');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_delivery_confirmations WHERE order_line_id=$orderLine")->fetchColumn()===3,'All confirmation changes append-only');
        stockExpect($delivery['created']===true,'Existing partial receipt writer remains usable');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id=13")->fetchColumn()===2,'No extra purchase order; existing prior order and generated order only');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_procurement_orders WHERE project_id=13")->fetchColumn()===0,'No second financial commitment through governance record');
        // Explicit cancellation of a legacy draft remains possible; does not silently reclassify it.
        $cancel=$legacyInput(18,'legacy-cancel');
        $cancel['id']=$legacy18['id'];$cancel['revision']=$legacy18['revision'];$cancel['status']='cancelled';
        stockExpect($governance->save('10','procurement',$cancel)['status']==='cancelled','Legacy cancellation remains possible');
        stockExpect(StockPurchaseControl::review($db,18,$auto18,30)['can_approve']===true,'Approval proceeds only after legacy conflict is resolved');
        echo "OFFICE_STOCK_PURCHASE_CONTROL=PASS\n";
        $beforeHttp=$GLOBALS['checks'];
        require_once __DIR__.'/StockPurchaseReviewHttpFixture.php';
        stockPurchaseReviewHttpFixture($db,$auto18,$auto);
        echo "OFFICE_STOCK_PURCHASE_REVIEW_HTTP_CHECKS=".($GLOBALS['checks']-$beforeHttp)."\n";
    }finally{
        foreach($prior as $key=>$value)putenv($value===false?$key:$key.'='.$value);
    }
}
