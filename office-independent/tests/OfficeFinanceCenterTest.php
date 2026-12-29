<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Finance/OfficeFinanceAccess.php';
require dirname(__DIR__).'/src/Finance/Center/Schema.php';
require dirname(__DIR__).'/src/Finance/Center/Report.php';
require dirname(__DIR__).'/src/Sales/OfficeSalesSchema.php';
require dirname(__DIR__).'/src/Sales/OfficeSalesService.php';
use Brebo\Office\Finance\Center\{Schema,Ledger,Planning,Report,Amounts};
use Brebo\Office\Sales\{OfficeSalesSchema,OfficeSalesService,OfficeSalesParties};
set_error_handler(static function(int $n,string $s):never{throw new RuntimeException($s);});
function ok(bool $v,string $s):void{if(!$v)throw new RuntimeException($s);}
function rejects(callable $f):void{try{$f();}catch(DomainException|InvalidArgumentException|PDOException $e){return;}throw new LogicException('Expected rejection');}
$dsn=getenv('FINANCE_TEST_DSN')?:'sqlite::memory:';$mysql=str_starts_with($dsn,'mysql:');if($mysql&&!preg_match('/^mysql:host=127\.0\.0\.1;port=3306;dbname=finance_center_test;charset=utf8mb4$/D',$dsn))throw new RuntimeException('Disposable CI test database only');
$db=new PDO($dsn,getenv('FINANCE_TEST_USER')?:null,getenv('FINANCE_TEST_PASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach(array_merge(Schema::statements(!$mysql),OfficeSalesSchema::statements(!$mysql)) as $s)$db->exec($s);
$fixture="CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER);INSERT INTO office_operator_accounts VALUES(1,1),(2,1);
CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);INSERT INTO office_module_permissions VALUES(1,'finance','read'),(1,'finance','draft_edit'),(1,'finance','bank_read'),(2,'finance','read'),(2,'finance','draft_edit');
CREATE TABLE office_projects(id INTEGER PRIMARY KEY,title TEXT);INSERT INTO office_projects VALUES(10,'A'),(20,'B');
CREATE TABLE office_project_memberships(operator_id INTEGER,project_id INTEGER,permission TEXT);INSERT INTO office_project_memberships VALUES(1,10,'manage'),(2,20,'manage');
CREATE TABLE office_finance_invoices(id INTEGER PRIMARY KEY,supplier_id TEXT,supplier_name TEXT,invoice_number TEXT,invoice_date TEXT,due_date TEXT,currency TEXT,subtotal TEXT,vat_total TEXT,total TEXT,status TEXT,created_by TEXT);
INSERT INTO office_finance_invoices VALUES(1,'s1','Supplier','I-1','2026-11-01','2026-11-15','EUR','100.00','21.00','121.00','draft','1');
CREATE TABLE office_finance_invoice_lines(id INTEGER PRIMARY KEY,invoice_id INTEGER,line_number INTEGER,description TEXT,quantity TEXT,unit_price TEXT,net_amount TEXT,vat_amount TEXT,office_project_id INTEGER);
INSERT INTO office_finance_invoice_lines VALUES(1,1,1,'Material','1','100','100.00','21.00',10);
CREATE TABLE office_finance_invoice_events(id INTEGER PRIMARY KEY,invoice_id INTEGER,event_type TEXT,operator_id TEXT,event_data TEXT);
CREATE TABLE office_inzet_people(id INTEGER PRIMARY KEY);INSERT INTO office_inzet_people VALUES(7);
CREATE TABLE office_onsite_event_inbox(event_id TEXT,person_id INTEGER,project_id TEXT,occurred_at_utc TEXT);INSERT INTO office_onsite_event_inbox VALUES('in',7,'10','2026-11-02T07:00:00Z'),('out',7,'10','2026-11-02T08:30:00Z');
CREATE TABLE office_inzet_approved_hours(id INTEGER PRIMARY KEY,person_id INTEGER,project_id INTEGER,work_date TEXT,approved_seconds INTEGER,approved_at TEXT,source_sha256 CHAR(64));INSERT INTO office_inzet_approved_hours VALUES(1,7,10,'2026-11-02',5400,'2026-11-03','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
CREATE TABLE office_inzet_actual_labour_costs(id INTEGER PRIMARY KEY,approved_hours_id INTEGER,project_id INTEGER,work_date TEXT,amount_cents INTEGER,source_sha256 CHAR(64),person_id INTEGER,approved_seconds INTEGER);
CREATE TABLE office_crm_relations(id INTEGER PRIMARY KEY,display_name TEXT,legal_name TEXT,email TEXT,invoice_email TEXT,offer_email TEXT,street TEXT,postal_code TEXT,city TEXT,country_code TEXT,vat_number TEXT,status TEXT);
INSERT INTO office_crm_relations VALUES(4,'Client','Client BV','general@example.com','invoice@example.com','offer@example.com','Street 1','1234AB','Town','NL','NL123','active');
CREATE TABLE office_crm_contact_people(id INTEGER PRIMARY KEY,given_name TEXT,family_name TEXT,email TEXT,status TEXT);INSERT INTO office_crm_contact_people VALUES(8,'Jan','Test','jan@example.com','active');
CREATE TABLE office_crm_relation_contacts(relation_id INTEGER,contact_id INTEGER,is_primary INTEGER);INSERT INTO office_crm_relation_contacts VALUES(4,8,1);
CREATE TABLE office_crm_assignment_parties(assignment_type TEXT,assignment_id TEXT,party_role TEXT,relation_id INTEGER);INSERT INTO office_crm_assignment_parties VALUES('office_project','10','invoice_debtor',4);
CREATE TABLE office_crm_external_identities(relation_id INTEGER,provider_code TEXT,external_id TEXT);INSERT INTO office_crm_external_identities VALUES(4,'moneybird','42');";
if($mysql)$fixture=str_replace('id INTEGER PRIMARY KEY','id INTEGER PRIMARY KEY AUTO_INCREMENT',$fixture);$db->exec($fixture);
putenv('OFFICE_FINANCE_CENTER_ENABLED=enabled');$today='2026-11-07';$l=new Ledger($db,'1');$other=new Ledger($db,'2');$planning=new Planning($db,'1');$report=new Report($db,'1');
ok((new Report($db,'2'))->read($today)['opening']===null,'No bank access leaks');
rejects(fn()=>$other->purchase(1));rejects(fn()=>$l->bookPurchase(1,'stale',$today));
$purchase=$l->purchase(1);
ok(count($l->projectPurchases(10)['drafts'])===1,'Project purchase draft visible');
ok($other->projectPurchases(20)['drafts']===[],'Other project has no purchase drafts');
rejects(fn()=>$other->projectPurchases(10));
$pid=$l->bookPurchase(1,Amounts::hash($purchase),$today,'20.00');ok($l->get($pid)['net_cents']===10000,'Exact native cost');
$projection=$l->projectPurchases(10);
ok($projection['drafts']===[]&&count($projection['postings'])===1&&(int)$projection['postings'][0]['project_net_cents']===10000,'Project posting exact and no duplicate draft');
ok($other->projectPurchases(20)['postings']===[],'Other project has no purchase postings');
rejects(fn()=>$l->bookPurchase(1,Amounts::hash($purchase),$today));rejects(fn()=>$other->get($pid));
rejects(fn()=>$l->payment('expense',$pid,1,'21','2026-11-03','PAY-X','g',$today));ok((int)$l->get($pid)['paid_cents']===0,'Wrong bucket rolls back');
$l->payment('expense',$pid,1,'20','2026-11-03','PAY-1','g',$today);rejects(fn()=>$l->reverse($pid,2,'Wrong supplier'));rejects(fn()=>$l->payment('expense',$pid,2,'1','2026-11-03','PAY-1','regular',$today));ok((int)$l->get($pid)['paid_cents']===2000,'Unique bank reference rolls back all state');
ok(count($l->hoursChoices())===1,'Canonical approved hours visible');$l->rate(7,'2026-01-01','40.00','Confirmed salary basis',$today);rejects(fn()=>$l->valueHours(1,1,$today));ok(count($l->hoursChoices())===1,'Blocked Finance valuation does not create a posting');$db->exec("INSERT INTO office_inzet_actual_labour_costs(id,approved_hours_id,project_id,work_date,amount_cents,source_sha256,person_id,approved_seconds) VALUES(1,1,10,'2026-11-02',6000,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',7,5400)");ok(count($l->hoursChoices())===0,'Canonical labour cost excludes already valued approval');
$input=['date'=>'2026-11-02','category'=>'overhead','project_id'=>'','net'=>'10.00','vat'=>'2.10','reference'=>'OH-1','description'=>'Office expense','command_key'=>str_repeat('a',32),'cash_due'=>'yes','due_date'=>'2026-11-20'];$oid=$l->manual($input,$today);rejects(fn()=>$l->manual($input,$today));
$transient=$input;$transient['command_key']=str_repeat('b',32);$transient['reference']='Correction';$cid=$l->manual($transient,$today);$l->reverse($cid,1,'Duplicate supplier document');ok($l->get($cid)['status']==='reversed','Correction preserves original snapshot');
$service=new OfficeSalesService($db,'1');ok(OfficeSalesParties::billing($db,10)['contact_id']===8,'Canonical project debtor and primary contact');
$invoice=['relation_id'=>4,'contact_id'=>8,'office_project_id'=>'','invoice_date'=>$today,'due_date'=>'2026-11-21','reference'=>'Client ref','lines'=>[['description'=>'Service','quantity'=>'1','price'=>'100','vat'=>'21']]];
$id=$service->save($invoice);$row=$service->get($id);$party=json_decode($row['customer_json'],true);ok($party['email']==='invoice@example.com'&&$party['contact_name']==='Jan Test','Invoice address snapshot');
rejects(fn()=>$service->prepare($id,1,'invoice','invoice@example.com','Invoice',['21'=>'99'],$today));$service->requestApproval($id,1,'invoice@example.com','Invoice');
ok(OfficeSalesService::displayStatus($service->get($id),$today)==='approval_pending'&&OfficeSalesService::displayStatus($service->list()[0],$today)==='approval_pending','Same pending approval in list and detail');
putenv('OFFICE_FINANCE_DUAL_APPROVAL_ENABLED=enabled');rejects(fn()=>$service->approve($id,1));putenv('OFFICE_FINANCE_DUAL_APPROVAL_ENABLED');$service->approve($id,1);
ok(OfficeSalesService::displayStatus($service->get($id),$today)==='approved'&&OfficeSalesService::displayStatus($service->list()[0],$today)==='approved','Same valid approval in list and detail');
$service->save($invoice,$id,1);ok(!isset($service->get($id)['_approval'])&&!isset($service->list()[0]['_approval']),'Edited concept invalidates approval in detail and list');rejects(fn()=>$service->prepare($id,2,'invoice','invoice@example.com','Invoice',['21'=>'99'],$today));
$service->requestApproval($id,2,'invoice@example.com','Invoice');$service->approve($id,2);rejects(fn()=>$service->prepare($id,2,'invoice','other@example.com','Invoice',['21'=>'99'],$today));
$delivery=$service->prepare($id,2,'invoice','invoice@example.com','Invoice',['21'=>'99'],$today);$service->dispatch($delivery,fn()=>['status'=>'ok','sales_invoice'=>['id'=>'77','invoice_id'=>'2026-1','state'=>'open','sent_at'=>$today,'contact_id'=>'42','workflow_id'=>'5','identity_id'=>'6','document_style_id'=>'7']],$today);
rejects(fn()=>$l->payment('sale',$id,3,'1',$today,'SALE-X','g',$today));ok((int)$service->get($id)['paid_cents']===0,'Shared receipt transaction rolls back native receipt');
$l->payment('sale',$id,3,'21',$today,'SALE-1','regular',$today);ok((int)$service->get($id)['paid_cents']===2100,'Central native receipt');
$planning->add(['direction'=>'out','bucket'=>'regular','amount'=>'50','due_date'=>'2026-11-30','description'=>'Payroll cash','reference'=>'PAYROLL-1'],$today);$plan=$planning->plans()[0];$planning->settle((int)$plan['id'],'10',$today,'PLAN-1',$today);rejects(fn()=>$planning->settle((int)$plan['id'],'41',$today,'PLAN-X',$today));
$r=$report->read($today);ok($r['gross_margin_cents']===null&&$r['forecast']===null,'Unconfirmed completeness never yields zero-cost profit or balance');
$planning->opening('2026-11-01','Bank closing',['a'=>['reference'=>'Ordinary bank','bucket'=>'regular','balance'=>'1000'],'b'=>['reference'=>'Blocked account','bucket'=>'g','balance'=>'100']],$today);
$r=$report->read($today);$report->confirm(['source_hash'=>$r['source_hash'],'costs_complete'=>'yes','hours_complete'=>'yes','overhead_complete'=>'yes','cash_complete'=>'yes','reference'=>'Checked all native records'],$today);
$r=$report->read($today);ok($r['gross_margin_cents']===-6000&&$r['operating_result_cents']===-7000,'Canonical labour costs included once in margin and operating result');
ok($r['monthly']['2026-11']===['revenue'=>10000,'costs'=>17000] && count($r['monthly'])===11,
    'Issued revenue, exact signed purchase lines, overhead and approved labour share a month, reversal excluded');
ok(array_sum(array_column($r['monthly'],'costs'))===$r['direct_cents']+$r['labor_cents']+$r['overhead_cents'],
    'All months reconcile to the same YTD result');
// Both the company result and the work-budget reader reject the same stale evidence.
require_once dirname(__DIR__).'/src/Inzet/OfficeActualLabourCostProjectReader.php';
$reader=new \Brebo\Office\Inzet\OfficeActualLabourCostProjectReader($db);
$verified=$r;
$assertStale=static function(string $why)use($report,$reader,$today,$verified,$db):void{
    $stale=$report->read($today);
    ok($stale['valuation_stale']&&$stale['monthly']===null&&$stale['labor_cents']===null&&$stale['gross_margin_cents']===null
        &&$stale['operating_result_cents']===null&&!$stale['cost_review_ready']
        &&$stale['source_hash']!==$verified['source_hash'],$why);
    rejects(fn()=>$reader->forProject(10,$today));
    rejects(fn()=>$report->confirm(['source_hash'=>$stale['source_hash'],'hours_complete'=>'yes','reference'=>'Synthetic confirmation'],$today));
    ok((new Report($db,'2'))->read($today)['labor_cents']===0,'Other project does not expose stale valuation');
};
$db->prepare("UPDATE office_inzet_approved_hours SET source_sha256=? WHERE id=1")->execute([str_repeat('A',64)]);
$assertStale('Same seconds and amount but different case-exact approval hash invalidates the review');
$db->prepare("UPDATE office_inzet_approved_hours SET source_sha256=? WHERE id=1")->execute([str_repeat('a',64)]);
$db->exec('UPDATE office_inzet_approved_hours SET approved_seconds=5399 WHERE id=1');
$assertStale('Changed approval duration invalidates confirmed result');
$db->exec('UPDATE office_inzet_approved_hours SET approved_seconds=5400,person_id=8 WHERE id=1');
$assertStale('Changed approval person invalidates confirmed result');
$db->exec('UPDATE office_inzet_approved_hours SET person_id=7,project_id=20 WHERE id=1');
$assertStale('Changed approval project invalidates confirmed result');
$db->exec('UPDATE office_inzet_approved_hours SET project_id=10,source_sha256=NULL WHERE id=1');
$assertStale('Missing approval hash is not a confirmed cost');
$db->prepare("UPDATE office_inzet_approved_hours SET source_sha256=? WHERE id=1")->execute([str_repeat('a',64)]);
$db->exec("INSERT INTO office_inzet_actual_labour_costs(id,approved_hours_id,project_id,work_date,amount_cents,source_sha256,person_id,approved_seconds)
    SELECT 90,approved_hours_id,project_id,work_date,amount_cents,source_sha256,person_id,approved_seconds FROM office_inzet_actual_labour_costs WHERE id=1");
$assertStale('Duplicate active valuation never yields a confirmed sum');
$db->exec('DELETE FROM office_inzet_actual_labour_costs WHERE id=90');
ok($report->read($today)['source_hash']===$verified['source_hash']
    &&$report->read($today)['operating_result_cents']===-7000
    &&$reader->forProject(10,$today)['actual_cost_cents']===6000,'Restored exact source produces the same result and project valuation');
echo "FINANCE_SHARED_LABOUR_INTEGRITY_PASS\n";
$f=$r['forecast']['horizons'][30];ok($f['opening']===['regular'=>101100,'g'=>8000],'Verified actual cash since closing balance');ok($f['ending']===['regular'=>95790,'g'=>8000],'30 day cash: partial receipts, G payment, purchase, overhead and partial plan');
$otherInput=$input;$otherInput['project_id']='20';$otherInput['category']='direct';$otherInput['command_key']=str_repeat('c',32);$other->manual($otherInput,$today);
$r=$report->read($today);ok($r['forecast']===null&&str_contains(implode(' ',$r['forecast_reasons']),'scope'),'No company balance with incomplete ACL scope');
rejects(fn()=>Amounts::cents('1e3'));rejects(fn()=>Amounts::date('2026-02-30'));ok((int)$db->query('SELECT COUNT(*) FROM office_finance_center_audit')->fetchColumn()>10,'Audit retained');
require dirname(__DIR__).'/src/Finance/Center/View.php';require dirname(__DIR__).'/src/Finance/Center/Parties.php';
putenv('OFFICE_CRM_RELATIONS_WRITE_ENABLED=enabled');$parties=new \Brebo\Office\Finance\Center\Parties($db,'1');$before=$parties->current(10);$parties->bind(10,4,Amounts::hash($before));rejects(fn()=>(new \Brebo\Office\Finance\Center\Parties($db,'2'))->bind(10,4,Amounts::hash($before)));rejects(fn()=>$parties->bind(10,4,'old'));
$r['bank_access']=true;$r['customers']=$service->customers();$r['project_parties']=[10=>$parties->current(10)];$r['purchase_preview']=$purchase;$r['posting_preview']=$l->get($pid);
foreach(['overview','purchases','hours','payments','planning','review','customers'] as $tab){$html=\Brebo\Office\Finance\Center\View::render($r,$l->projects(),'CSRF',true,$tab,str_repeat('a',32),'Invalid <script>input</script>',['description'=>'<script>value</script>']);ok(!str_contains($html,'<script>input</script>')&&!str_contains($html,'<script>value</script>'),'Escaped UI');ok(str_contains($html,'Financiële administratie'),'All administrative pages render');}
$investmentResult=\Brebo\Office\Finance\Center\InvestmentPreview::calculate('2027-01',"2027-01;100;0;0\n2027-02;0;100;0");
$splitInvestment=\Brebo\Office\Finance\Center\InvestmentPreview::calculate('2027-01',"2027-01;120;0;20;15\n2027-02;0;200;30;25");
ok($splitInvestment['investment']===12000&&$splitInvestment['cost']===5000&&$splitInvestment['internal_allocation']===4000,'Investment cost split totals');
ok($splitInvestment['peak_funding']===14000&&$splitInvestment['total_planned_cash_outflow']===17000&&$splitInvestment['total_economic_outlay']===21000,'Internal allocations not included in cash funding');
ok($splitInvestment['net_over_horizon']===3000&&$splitInvestment['economic_net_over_horizon']===-1000&&$splitInvestment['timeline'][1]['economic_cumulative']===-1000,'Economic and cash result distinguish exact cents');
ok($splitInvestment['payback_date']==='2027-02-28','Cash break-even unchanged by internal allocations');
foreach(["2027-01;0;0;0;0\n2027-02;0;0;0","2027-01;0;0;0;-1","2027-01;0;0;0;","2027-01;0;0;0;1.001"] as $invalidInvestmentRows){
    $rejected=false;
    try{\Brebo\Office\Finance\Center\InvestmentPreview::calculate('2027-01',$invalidInvestmentRows);}
    catch(InvalidArgumentException){$rejected=true;}
    ok($rejected,'Invalid internal allocation or mixed format accepted');
}
$splitHtml=\Brebo\Office\Finance\Center\InvestmentPreview::render(['investment_preview'=>$splitInvestment],'CSRF');
ok(str_contains($splitHtml,'Interne kostentoerekening')&&str_contains($splitHtml,'Totale bedrijfseconomische grondslag')&&str_contains($splitHtml,'Cumulatief incl. intern'),'Split forecast missing from existing investment preview');
$varianceBudget=\Brebo\Office\Finance\Center\InvestmentPreview::calculate('2027-01',"2027-01;120;0;20;15\n2027-02;0;200;30;25\n2027-03;0;100;40;10");
$variance=\Brebo\Office\Finance\Center\InvestmentVariance::compare($varianceBudget,"2027-01;125;0;22;15\n2027-03;0;110;35;12",'Fictieve afgesloten maanden','2027-04-01');
ok($variance['observed_months']===2&&$variance['planned_months']===3,'Variance coverage');
ok($variance['summary']['cost']['annual_budget']===9000&&$variance['summary']['cost']['comparable_budget']===6000&&$variance['summary']['cost']['actual']===5700&&$variance['summary']['cost']['variance']===-300&&$variance['summary']['cost']['tone']==='favorable','Only matched months compared');
ok($variance['months'][0]['values']['investment']['variance']===500&&$variance['months'][0]['values']['investment']['tone']==='unfavorable','Cost overrun not favorable');
ok($variance['months'][1]['values']['benefit']['actual']===null&&$variance['months'][1]['values']['benefit']['variance']===null,'Missing month must not be zero');
ok($variance['months'][0]['values']['benefit']['actual']===0&&$variance['months'][0]['values']['benefit']['percent']===null,'Known zero and undefined denominator');
ok($variance['summary']['economic_net']['variance']===600&&$variance['summary']['net']['variance']===800,'Internal allocation separate from cash variance');
$noVariance=\Brebo\Office\Finance\Center\InvestmentVariance::compare($varianceBudget,'','','2027-04-01');
ok($noVariance['summary']['cost']['actual']===null&&$noVariance['summary']['cost']['comparable_budget']===null,'Missing source presented as zero');
foreach([["2027-04;0;0;0;0",'Fixture','2027-05-01'],["2027-03;0;0;0;0",'Fixture','2027-03-15'],["2027-01;0;0;0;0\n2027-01;0;0;0;0",'Fixture','2027-04-01'],["2027-01;0;0;0;0",'','2027-04-01'],["2027-01;0;0;0",'Fixture','2027-04-01']] as [$actualRows,$source,$cutoff]){
    $rejected=false;
    try{\Brebo\Office\Finance\Center\InvestmentVariance::compare($varianceBudget,$actualRows,$source,$cutoff);}catch(InvalidArgumentException){$rejected=true;}
    ok($rejected,'Invalid variance accepted');
}
$varianceHtml=\Brebo\Office\Finance\Center\InvestmentPreview::render(['investment_preview'=>$varianceBudget,'investment_variance'=>$variance],'CSRF');
ok(str_contains($varianceHtml,'Verschillenrapport')&&str_contains($varianceHtml,'Realisatie onbekend')&&str_contains($varianceHtml,'niet tegen de boekhouding geverifieerd'),'Variance report labels missing');
$hostileVariance=\Brebo\Office\Finance\Center\InvestmentVariance::compare($varianceBudget,'2027-01;0;0;0;0','<script>unsafe</script>','2027-04-01');
ok(!str_contains(\Brebo\Office\Finance\Center\InvestmentVariance::render($hostileVariance),'<script>unsafe</script>'),'Variance source escaped');
$investmentHtml=\Brebo\Office\Finance\Center\View::render(array_replace($r,['investment_preview'=>$investmentResult,'investment_rows'=>'<script>unsafe</script>','investment_start'=>'2027-01']),$l->projects(),'CSRF',false,'investments',str_repeat('a',32));
ok(str_contains($investmentHtml,'2027-02-28')&&str_contains($investmentHtml,'Kasstroomtijdlijn')&&!str_contains($investmentHtml,'<script>unsafe</script>'),'Read-only investment preview with escaped input and dated break-even');
$purchaseHtml=\Brebo\Office\Finance\Center\View::render($r,$l->projects(),'CSRF',true,'purchases',str_repeat('a',32));
ok(str_contains($purchaseHtml,'Inkoopfacturen')&&str_contains($purchaseHtml,'Openstaand')&&str_contains($purchaseHtml,'/office-test/assets/office-finance-center.css'),'Purchase register and central CSS');
$registerFixture=array_replace($r,['purchase_choices'=>[['id'=>999,'supplier_name'=>'<script>supplier</script>','invoice_number'=>'SYNTH-DRAFT','invoice_date'=>'2026-11-02','due_date'=>'2026-11-20','currency'=>'EUR','total'=>'10.00']],'postings'=>[]]);
$registerHtml=\Brebo\Office\Finance\Center\View::render($registerFixture,$l->projects(),'CSRF',false,'purchases',str_repeat('a',32));
ok(str_contains($registerHtml,'purchase-register')&&str_contains($registerHtml,'SYNTH-DRAFT')&&str_contains($registerHtml,'finance/dossier?id=999')&&str_contains($registerHtml,'purchase-status-draft')&&!str_contains($registerHtml,'<script>supplier</script>')&&!str_contains($registerHtml,'class="purchase-add"'),'Compact register preserves authorized draft link, escaping and read-only action boundary');
$filtered=\Brebo\Office\Finance\Center\View::render(array_replace($registerFixture,['purchase_filters'=>['q'=>'SYNTH-DRAFT','status'=>'Concept','sort'=>'date_asc']]),$l->projects(),'CSRF',false,'purchases',str_repeat('a',32));
ok(str_contains($filtered,'SYNTH-DRAFT')&&str_contains($filtered,'1 van 1 zichtbare facturen')&&str_contains($filtered,'value="date_asc" selected'),'Purchase register search and sorting');
$filtered=\Brebo\Office\Finance\Center\View::render(array_replace($registerFixture,['purchase_filters'=>['q'=>'<script>bad</script>','status'=>'Betaald']]),$l->projects(),'CSRF',false,'purchases',str_repeat('a',32));
ok(!str_contains($filtered,'<script>bad</script>')&&!str_contains($filtered,'SYNTH-DRAFT')&&str_contains($filtered,'0 van 1 zichtbare facturen'),'Purchase filters escape query and restrict rows');
$many=[];for($i=1;$i<=26;$i++)$many[]=['id'=>$i,'supplier_name'=>'SYNTH','invoice_number'=>sprintf('PAGE-%02d',$i),'invoice_date'=>'2026-11-02','due_date'=>'2026-11-20','currency'=>'EUR','total'=>'10.00'];
$pageFixture=array_replace($registerFixture,['purchase_choices'=>$many,'purchase_filters'=>['page'=>'2','selection'=>'review','selected'=>['draft-9']]]);
$pageHtml=\Brebo\Office\Finance\Center\View::render($pageFixture,$l->projects(),'CSRF',false,'purchases',str_repeat('a',32));
ok(str_contains($pageHtml,'Pagina 2 van 2')&&str_contains($pageHtml,'1 geselecteerde facturen')&&str_contains($pageHtml,'PAGE-09')&&!str_contains($pageHtml,'PAGE-01'),'Page-scoped review and pagination');
$pageFixture['purchase_filters']['selected']=['draft-9','draft-999'];
$pageHtml=\Brebo\Office\Finance\Center\View::render($pageFixture,$l->projects(),'CSRF',false,'purchases',str_repeat('a',32));
ok(str_contains($pageHtml,'Selectie is niet meer volledig beschikbaar')&&!str_contains($pageHtml,'1 geselecteerde facturen'),'Reject stale or unauthorized selection without partial action');
$splitFixture=array_replace($registerFixture,['purchase_filters'=>['process'=>'Geboekt','payment_status'=>'Betaald']]);
$splitHtml=\Brebo\Office\Finance\Center\View::render($splitFixture,$l->projects(),'CSRF',false,'purchases',str_repeat('a',32));
ok(str_contains($splitHtml,'name="process"')&&str_contains($splitHtml,'name="payment_status"')&&!str_contains($splitHtml,'SYNTH-DRAFT'),'Processing and payment filters independent');
$receiptHtml=\Brebo\Office\Finance\Center\View::render($r,$l->projects(),'CSRF',true,'payments',str_repeat('a',32));
ok(!str_contains($receiptHtml,'name="entity_type" value="expense"')&&str_contains($receiptHtml,'?tab=purchases'),'Outgoing payments belong to purchase register');
$unpaid=$r['posting_preview'];$unpaid['status']='booked';$unpaid['cash_due']=1;$unpaid['paid_cents']=0;$unpaid['gross_cents']=10000;$r['posting_preview']=$unpaid;
$purchaseHtml=\Brebo\Office\Finance\Center\View::render($r,$l->projects(),'CSRF',true,'purchases',str_repeat('a',32));
ok(str_contains($purchaseHtml,'name="entity_type" value="expense"')&&str_contains($purchaseHtml,'name="revision"'),'Expense payment preserves revision and existing action');
$readHtml=\Brebo\Office\Finance\Center\View::render($r,$l->projects(),'CSRF',false,'purchases',str_repeat('a',32));
ok(!str_contains($readHtml,'name="entity_type" value="expense"'),'Read-only actor cannot register expense payment');
if(($n=array_search('--fixture',$argv,true))!==false&&isset($argv[$n+1]))file_put_contents($argv[$n+1],\Brebo\Office\Finance\Center\View::render($r,$l->projects(),'CSRF',true,'overview',str_repeat('a',32)));
echo "OFFICE_FINANCE_CENTER_OK\n";
if(($n=array_search('--sales-fixture',$argv,true))!==false&&isset($argv[$n+1])){
  require dirname(__DIR__).'/src/Sales/OfficeSalesView.php';
  file_put_contents($argv[$n+1],\Brebo\Office\Sales\OfficeSalesView::render([],null,$service->customers(),$service->projects(),[],'CSRF',true,false,$today,'',true,false,[],'TEST-NONCE'));
}


// Scoped sales reads must exclude standalone invoices and other projects before the list limit.
$projectInvoice=$invoice;$projectInvoice['office_project_id']='10';
$projectSaleId=$service->save($projectInvoice);
ok(array_map('intval',array_column($service->list(10),'id'))===[$projectSaleId],'Project sales only');
rejects(fn()=>$service->list(20));
ok((new OfficeSalesService($db,'2'))->list(20)===[],'Other project has no sales');
echo "PROJECT_FINANCIAL_SCOPE_PASS\n";


// Native project dashboard: the cash split is exact, access-scoped and read-only.
require_once dirname(__DIR__).'/src/Finance/Center/ProjectPurchasePosition.php';
require_once dirname(__DIR__).'/src/Project/OfficeProjectDashboardView.php';
$positionReader=new \Brebo\Office\Finance\Center\ProjectPurchasePosition($db,'1');
$view=\Brebo\Office\Project\OfficeProjectDashboardView::class;
$position=$positionReader->read(10,'2026-12-10');
ok($position['invoice_count']===1 && $position['booked_cents']===12100 && $position['net_cents']===10000
    && $position['paid_cents']===2000 && $position['open_cents']===10100,'Partial G-payment: exact gross and net separation');
ok(count($position['months'])===2 && $position['months'][0]['paid_cents']===2000
    && $position['months'][1]['open_cents']===10100,'Monthly cumulative split includes previous opening');
$l->payment('expense',$pid,2,'30','2026-12-02','DASHBOARD-REGULAR-1','regular','2026-12-10');
$position=$positionReader->read(10,'2026-12-10');
ok($position['paid_cents']===5000 && $position['open_cents']===7100
    && $position['months'][0]['paid_cents']===2000 && $position['months'][1]['paid_cents']===5000,'Partial payments at actual evidence dates');
ok((new \Brebo\Office\Finance\Center\ProjectPurchasePosition($db,'2'))->read(20,'2026-12-10')['invoice_count']===0,'Other project has no cash data');
rejects(fn()=>(new \Brebo\Office\Finance\Center\ProjectPurchasePosition($db,'2'))->read(10,'2026-12-10'));
$db->exec("INSERT INTO office_operator_accounts(id,active) VALUES(3,1);INSERT INTO office_project_memberships VALUES(3,10,'read')");
rejects(fn()=>(new \Brebo\Office\Finance\Center\ProjectPurchasePosition($db,'3'))->read(10,'2026-12-10'));
$db->exec("INSERT INTO office_project_memberships VALUES(1,20,'manage')");
$db->exec("INSERT INTO office_finance_invoices VALUES(11,'s1','Supplier','DASH-MIXED','2026-11-02','2026-11-15','EUR','100.00','21.00','121.00','draft','1')");
$db->exec("INSERT INTO office_finance_invoice_lines VALUES(11,11,1,'A','1','60','60.00','12.60',10),(12,11,2,'B','1','40','40.00','8.40',20)");
$mixedId=$l->bookPurchase(11,Amounts::hash($l->purchase(11)),'2026-12-10');
$position=$positionReader->read(10,'2026-12-10');
ok($position['mixed_count']===1 && $position['booked_cents']===12100,'Shared invoice excluded, never guessed or double counted');
ok((new \Brebo\Office\Finance\Center\ProjectPurchasePosition($db,'2'))->read(20,'2026-12-10')['mixed_count']===0,'Inaccessible shared invoice existence not exposed');
$l->reverse($mixedId,1,'Reversed fixture');
$position=$positionReader->read(10,'2026-12-10');
ok($position['mixed_count']===0 && $position['invoice_count']===1,'Reversal and reopened concept not counted');
$base='/office-test/projecten/detail?id=10';
$chart=$view::finance($position,25000,$base);
ok(str_contains($chart,'project-chart-paid')&&str_contains($chart,'project-chart-open')
    &&!str_contains($chart,'polyline')&&str_contains($chart,'€ 50,00')&&str_contains($chart,'€ 71,00'),'Stacked chart exact gross values without misleading budget line');
ok(str_contains($chart,'Werkbegroting excl. btw: € 250,00')&&!str_contains($chart,'style='),'Budget separately labelled, central CSS');
ok(!str_contains($view::finance(null,null,$base),'<svg')&&!str_contains($view::finance(null,null,$base),'€ 0,00'),'Missing data never becomes fabricated chart or zero');
$layout=$view::layout('KPI',$view::chart('finance',$base,$chart),'planning','attention','buildings','team');
ok(strpos($layout,'Planning &amp; uitvoering')<strpos($layout,'Aandachtspunten')
    &&strpos($layout,'Aandachtspunten')<strpos($layout,'<h3>Gebouwen')
    &&strpos($layout,'<h3>Gebouwen')<strpos($layout,'<h3>Projectteam'),'Agreed four card order');
ok(str_contains($view::chart('hours',$base,$view::hours(null,null,$base)),'chart=hours#project-chart" aria-current="page"'),'Native chart navigation and empty hour data');
$db->prepare("UPDATE office_finance_postings SET paid_cents=5001 WHERE id=?")->execute([$pid]);
rejects(fn()=>$positionReader->read(10,'2026-12-10'));
$db->prepare("UPDATE office_finance_postings SET paid_cents=5000 WHERE id=?")->execute([$pid]);
$scenario=$view::costScenario(10000,12000,5000,18000);
ok(str_contains($scenario,'Boven begroting') && str_contains($scenario,'€ 20,00')
    && str_contains($scenario,'data-posted="12000"') && str_contains($scenario,'data-contract="18000"')
    && substr_count($scenario,'data-estimate')===4,'Orders stay separate and scenario uses visible costs once');
ok(!str_contains($view::costScenario(10000,null,5000,18000),'data-cost-scenario')
    && !str_contains($view::costScenario(null,12000,null,null),'data-cost-scenario'),'Missing verified sources block scenario');
ok(str_contains($view::costScenario(0,0,null,null),'data-contract=""'),'Zero budget valid and missing revenue stays unknown');
$overCost=$view::costSummary(10000,null,null,15000);
ok(str_contains($overCost,'class="project-chart-limit"')&&str_contains($overCost,'class="project-chart-excess"')&&str_contains($overCost,'overschrijding € 50,00'),'Only excess above net budget is red');
$equalCost=$view::costSummary(15000,null,null,15000);
ok(!str_contains($equalCost,'<rect class="project-chart-excess"'),'Exactly at budget has no red segment');
$unknownCost=$view::costSummary(null,null,null,15000);
ok(str_contains($unknownCost,'<rect class="project-chart-neutral"')&&!str_contains($unknownCost,'<line class="project-chart-limit"')&&!str_contains($unknownCost,'<rect class="project-chart-excess"'),'Missing budget stays neutral');
$zeroCost=$view::costSummary(0,null,null,15000);
ok(str_contains($zeroCost,'<rect class="project-chart-excess"')&&str_contains($zeroCost,'overschrijding € 150,00'),'Confirmed zero budget is a real limit');
$overHours=$view::hours(null,9000,$base,'2.0000');
ok(str_contains($overHours,'overschrijding 0,50 uur')&&str_contains($overHours,'<rect class="project-chart-excess"'),'Hour excess uses approved seconds against budget');
$grid=$view::chartGrid($overCost,$overHours,$chart,$view::progress('', $base));
ok(substr_count($grid,'class="project-chart-card"')===4&&!str_contains($grid,'project-chart-tabs'),'Four simultaneous chart cards without tabs');
echo "PROJECT_DASHBOARD_PAYMENT_POSITION_PASS\n";


// Project dashboard connects three independent canonical sources; no write in the reader.
require_once dirname(__DIR__).'/src/Project/OfficeProjectDashboardSources.php';
$sources=new \Brebo\Office\Project\OfficeProjectDashboardSources($db,'1');
$noFinance=new \Brebo\Office\Project\OfficeProjectDashboardSources($db,'3');
$otherSources=new \Brebo\Office\Project\OfficeProjectDashboardSources($db,'2');
$day='2026-12-10';
$db->exec("INSERT INTO office_inzet_approved_hours VALUES(2,7,10,'2026-12-03',3600,'2026-12-04','bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'),(3,7,20,'2026-12-03',7200,'2026-12-04','cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc'),(4,7,10,'2026-12-11',3600,'2026-12-12','dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd')");
$hours=$sources->approvedHours(10,$day);
ok($hours['seconds']===9000&&$hours['entries']===2&&$hours['months'][0]['cumulative_seconds']===5400
    &&$hours['months'][1]['cumulative_seconds']===9000,'Approved history includes unvalued hours, excludes future and other projects');
ok($otherSources->approvedHours(20,$day)['seconds']===7200&&$noFinance->approvedHours(10,$day)['seconds']===9000,'Project hours do not require Finance permission');
rejects(fn()=>$otherSources->approvedHours(10,$day));
rejects(fn()=>$sources->approvedHours(10,'2026-02-30'));
$valued=$sources->valuedLabor(10,$day);
ok($valued===['entries'=>1,'cents'=>6000,'seconds'=>5400],'Valued hours and approved hours remain distinct');
$budgetLabour=new \Brebo\Office\Inzet\OfficeActualLabourCostProjectReader($db);
ok($budgetLabour->forProject(10)===['entries'=>1,'actual_cost_cents'=>6000,'approved_seconds'=>5400],'Budget and dashboard use the same approved valuation');
rejects(fn()=>$noFinance->valuedLabor(10,$day));
rejects(fn()=>$otherSources->valuedLabor(10,$day));
$db->exec('UPDATE office_inzet_actual_labour_costs SET approved_seconds=5399 WHERE id=1');
rejects(fn()=>$sources->valuedLabor(10,$day));
rejects(fn()=>$budgetLabour->forProject(10));
$db->exec('UPDATE office_inzet_actual_labour_costs SET approved_seconds=5400 WHERE id=1');
$budgetHours=$sources::budgetHours(['labor_summary'=>['complete'=>true,'unknown_lines'=>0,'hours'=>'10.0000']]);
ok($budgetHours==='10.0000'&&$sources::budgetHours(['labor_summary'=>['complete'=>false,'unknown_lines'=>1,'hours'=>'10.0000']])===null
    &&$sources::budgetHours(null)===null,'Only complete frozen budget yields a total');
$hourHtml=$view::hours(null,$hours['seconds'],$base,$budgetHours,$hours,$valued['seconds']);
ok(str_contains($hourHtml,'10,00 uur')&&str_contains($hourHtml,'2,50 uur')&&str_contains($hourHtml,'1,50 uur')
    &&str_contains($hourHtml,'Goedgekeurde uren per maand')&&!str_contains($hourHtml,'style='),'Hour view distinguishes budget, approvals and valuation');

$projectManual=$input;$projectManual['project_id']='10';$projectManual['command_key']=str_repeat('d',32);$projectManual['reference']='PROJECT-OVERHEAD';
$manualId=$l->manual($projectManual,$day);
$costs=$sources->bookedCosts(10,$day);
ok($costs['purchase_cents']===10000&&$costs['manual_cents']===1000&&$sources::visibleCostTotal($costs,$valued)===17000,'Net booking plus canonical labor counted once; unassigned company overhead not included');
rejects(fn()=>$noFinance->bookedCosts(10,$day));
rejects(fn()=>$otherSources->bookedCosts(10,$day));
$mixedId=$l->bookPurchase(11,Amounts::hash($l->purchase(11)),$day);
$costs=$sources->bookedCosts(10,$day);
ok($costs['purchase_cents']===16000&&$otherSources->bookedCosts(20,$day)['purchase_cents']===0,'Accessible mixed invoice exact net project share; inaccessible document excluded');
ok($positionReader->read(10,$day)['mixed_count']===1,'Mixed payments remain excluded from gross payment split');
$l->reverse($mixedId,1,'Fixture correction');
$costs=$sources->bookedCosts(10,$day);
ok($costs['purchase_cents']===10000,'Reversal removed from net costs');
$costHtml=$view::finance(null,25000,$base,$costs,$valued,$sources::visibleCostTotal($costs,$valued));
ok(str_contains($costHtml,'€ 170,00')&&str_contains($costHtml,'€ 250,00')&&str_contains($costHtml,'Geen volledige kostenreconciliatie'),'Net costs remain visible without payment chart, no full-cost claim');
$manualLabor=$projectManual;$manualLabor['category']='labor';$manualLabor['command_key']=str_repeat('e',32);$manualLabor['reference']='LABOR-CHECK';
$laborId=$l->manual($manualLabor,$day);
$overlap=$sources->bookedCosts(10,$day);
ok($overlap['manual_labor_cents']===1000&&$sources::visibleCostTotal($overlap,$valued)===null,'Potential manual labor overlap blocks combined total');
ok(str_contains($view::finance(null,25000,$base,$overlap,$valued,null),'geen mogelijk dubbel geteld totaal'),'Overlap is explained in view');
$l->reverse($laborId,1,'Fixture correction');
ok($sources::visibleCostTotal($costs,null)===null,'No combined total when valuation source is missing');

$db->exec('CREATE TABLE office_project_wbs_nodes(id INTEGER PRIMARY KEY,project_id INTEGER)');
$db->exec('CREATE TABLE office_project_plan_activities(id INTEGER PRIMARY KEY,project_id INTEGER,wbs_node_id INTEGER,status VARCHAR(24),ends_at VARCHAR(19))');
$db->exec("INSERT INTO office_project_wbs_nodes VALUES(101,10),(201,20)");
$db->exec("INSERT INTO office_project_plan_activities VALUES
    (1,10,101,'done','2026-12-01 12:00:00'),(2,10,101,'planned','2026-12-09 16:00:00'),
    (3,10,101,'draft','2026-12-01 12:00:00'),(4,10,101,'cancelled','2026-12-01 12:00:00'),
    (5,10,101,'ready',NULL),(6,10,101,'in_progress','2026-12-10 16:00:00'),
    (7,20,201,'done','2026-12-01 12:00:00'),(8,10,201,'done','2026-12-01 12:00:00')");
$planStatus=$sources->planning(10,$day);
ok($planStatus['active']===4&&$planStatus['counts']['done']===1&&$planStatus['overdue']===1&&$planStatus['undated']===1
    &&$planStatus['counts']['draft']===1&&$planStatus['counts']['cancelled']===1,'WBS status counts, project scope, overdue excludes today and cancelled');
rejects(fn()=>$otherSources->planning(10,$day));
ok($otherSources->planning(20,$day)['active']===1,'Other project has own activity count');
$planHtml=$view::progress('<p>Fixture plan</p>',$base,$planStatus);
ok(str_contains($planHtml,'1 / 4')&&str_contains($planHtml,'geen gewogen fysieke uitvoeringspercentages')&&!str_contains($planHtml,'style='),'Planning graph uses actual counts and no invented physical percentage');
echo "PROJECT_DASHBOARD_CANONICAL_SOURCES_PASS\n";

// Optional evidence from the purchase booking, not a financial input to approval.
$db->exec(\Brebo\Office\Finance\Center\PurchaseHourEvidence::schema(!$mysql));
$db->exec("ALTER TABLE office_inzet_people ADD COLUMN display_name VARCHAR(200)");
$db->exec("UPDATE office_inzet_people SET display_name='Leverancier A' WHERE id=7");
$db->exec("INSERT INTO office_inzet_people(id,display_name) VALUES(8,'Leverancier B'),(9,'Eigen medewerker')");
$db->exec("INSERT INTO office_inzet_approved_hours VALUES
    (5,8,10,'2026-11-02',3600,'2026-11-03','eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee'),(6,9,10,'2026-11-02',2700,'2026-11-03','ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff')");
$db->exec("INSERT INTO office_inzet_actual_labour_costs(id,approved_hours_id,project_id,work_date,amount_cents,source_sha256,person_id,approved_seconds) VALUES
    (2,5,10,'2026-11-02',4500,'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',8,3600),(3,6,10,'2026-11-02',3500,'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff',9,2700)");
$db->exec("INSERT INTO office_finance_invoices VALUES
    (91,'91','Inhuur A BV','INHUUR-91','2026-11-18','2026-12-19','EUR','60.00','12.60','72.60','draft','1'),
    (92,'91','Inhuur A BV','INHUUR-92','2026-11-18','2026-12-19','EUR','60.00','12.60','72.60','draft','1'),
    (93,'92','Inhuur B BV','INHUUR-93','2026-11-18','2026-12-19','EUR','45.00','9.45','54.45','draft','1'),
    (94,NULL,'Inhuur A BV','INHUUR-94','2026-11-18','2026-12-19','EUR','60.00','12.60','72.60','draft','1')");
$db->exec("INSERT INTO office_finance_invoice_lines VALUES
    (91,91,1,'Inhuur','1','60','60.00','12.60',10),(92,92,1,'Inhuur','1','60','60.00','12.60',10),
    (93,93,1,'Inhuur','1','45','45.00','9.45',10),(94,94,1,'Inhuur','1','60','60.00','12.60',10)");
$evidence=\Brebo\Office\Finance\Center\PurchaseHourEvidence::forActor($db,'1');
$invoice=$l->purchase(91);
$invoiceB=$l->purchase(93);
$unassigned=$l->purchase(94);
ok($evidence->choices($invoice)===[],'Missing attribution schema fails closed');
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',['1:'.str_repeat('f',64)]));
ok($budgetLabour->forProject(10,$day)['actual_cost_cents']===14000,'Missing proof never suppresses mixed crew costs');
$db->exec(\Brebo\Office\Finance\Center\PurchaseHourEvidence::attributionSchema(!$mysql));
if ($mysql) {
    // The isolated MariaDB fixture also needs the migration record for the two real DDL statements above.
    $schema=\Brebo\Office\Finance\Center\PurchaseHourEvidenceSchema::class;
    ok(!$schema::registered($db),'A table without migration evidence must not activate hour links');
    $db->exec('CREATE TABLE office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL)');
    $db->prepare('INSERT INTO office_development_migrations VALUES(?,?)')->execute([$schema::ID,$schema::checksum()]);
    ok($schema::registered($db),'Registered MariaDB fixture for mixed-crew regression');
}
ok($evidence->choices($invoice)===[],'Missing document registry fails closed');
$db->exec("CREATE TABLE office_document_originals(id INTEGER PRIMARY KEY,storage_key VARCHAR(255),sha256 VARCHAR(64),byte_size BIGINT,storage_provider VARCHAR(40));
CREATE TABLE office_documents(id INTEGER PRIMARY KEY,original_id INTEGER,original_filename VARCHAR(255),lifecycle_status VARCHAR(24));
CREATE TABLE office_document_contexts(document_id INTEGER,context_type VARCHAR(24),context_id VARCHAR(128));
CREATE TABLE office_test_site_administrators(operator_id INTEGER PRIMARY KEY);
INSERT INTO office_test_site_administrators VALUES(1);
INSERT INTO office_document_contexts VALUES(201,'project','10'),(202,'project','10'),(203,'project','20'),(204,'project','10'),(204,'project','20')");
putenv('OFFICE_BASE_PATH=/office-test');
$root=sys_get_temp_dir().'/finance-hour-evidence-'.bin2hex(random_bytes(8));mkdir($root,0700);
register_shutdown_function(static function()use($root):void{
    if(!is_dir($root))return;
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}
    rmdir($root);
});
putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root);
$storage=new \Brebo\Office\Documents\OfficePrivateFileStorage($root);
$sourceFiles=[];
foreach([201=>'Supplier A exact row 1',202=>'Supplier B exact row 1',203=>'Other project',204=>'Multiple contexts'] as $documentId=>$bytes){
    $path=$root.'/fixture-'.$documentId;file_put_contents($path,$bytes);
    $original=$storage->put($path);$sourceFiles[$documentId]=$original;
    $db->prepare('INSERT INTO office_document_originals VALUES(?,?,?,?,?)')->execute([$documentId,$original['storage_key'],$original['sha256'],$original['size'],$original['storage_provider']]);
    $db->prepare('INSERT INTO office_documents VALUES(?,?,?,?)')->execute([$documentId,$documentId,'Source-'.$documentId.'.txt','active']);
}
ok($evidence->choices($invoice)===[],'Empty attribution schema fails closed');
$sourceHash=function(int $id)use($db):string{
    $q=$db->prepare('SELECT id,project_id,person_id,work_date,approved_seconds,approved_at FROM office_inzet_approved_hours WHERE id=?');
    $q->execute([$id]);$h=$q->fetch(PDO::FETCH_ASSOC);
    return Amounts::hash([(int)$h['id'],(int)$h['project_id'],(int)$h['person_id'],(string)$h['work_date'],(int)$h['approved_seconds'],(string)$h['approved_at']]);
};
ok($evidence->canReview($invoice)&&!$evidence->canReview($unassigned),'Native invoice identity required for review');
ok(!\Brebo\Office\Finance\Center\PurchaseHourEvidence::forActor($db,'2')->canReview($invoice),'Unauthorized reviewer blocked');
$reviewSources=$evidence->reviewSources($invoice);
ok(count($reviewSources['documents'])===2,'Only single-project source documents visible');
rejects(fn()=>$evidence->previewReview(91,1,203,'page 1'));
rejects(fn()=>$evidence->previewReview(91,1,204,'page 1'));
rejects(fn()=>$evidence->previewReview(91,3,201,'page 1'));
rejects(fn()=>\Brebo\Office\Finance\Center\PurchaseHourEvidence::forActor($db,'2')->previewReview(91,1,201,'page 1'));
$reviewA=$evidence->previewReview(91,1,201,'fixture-A/row-1');
$reviewB=$evidence->previewReview(93,5,202,'fixture-B/row-1');
ok($reviewA['supplier_id']==='91'&&$reviewA['person_id']===7&&$reviewA['source_sha256']===$sourceFiles[201]['sha256'],'Preview uses server-side invoice, approval and immutable source');
ok($evidence->choices($invoice)===[],'Preview alone records nothing');
rejects(fn()=>$evidence->confirmReview(91,1,201,'fixture-A/row-1',str_repeat('f',64),'Checked document'));
$db->exec("UPDATE office_finance_invoices SET supplier_name='Renamed' WHERE id=91");
rejects(fn()=>$evidence->confirmReview(91,1,201,'fixture-A/row-1',$reviewA['review_hash'],'Checked document'));
$db->exec("UPDATE office_finance_invoices SET supplier_name='Inhuur A BV' WHERE id=91");
$db->exec("DELETE FROM office_test_site_administrators WHERE operator_id=1");
rejects(fn()=>$evidence->confirmReview(91,1,201,'fixture-A/row-1',$reviewA['review_hash'],'Checked document'));
$db->exec("INSERT INTO office_test_site_administrators VALUES(1)");
$evidence->confirmReview(91,1,201,'fixture-A/row-1',$reviewA['review_hash'],'Confirmed exact supplier A, person, project, date and hours in original');
$evidence->confirmReview(93,5,202,'fixture-B/row-1',$reviewB['review_hash'],'Confirmed exact supplier B, person, project, date and hours in original');
ok((int)$db->query("SELECT COUNT(*) FROM office_finance_invoice_events WHERE event_type='supplier_hour_attribution_verified'")->fetchColumn()===2,'Human source confirmation audited');
rejects(fn()=>$evidence->previewReview(93,1,202,'fixture-B/row-2'));
$dup=$evidence->previewReview(91,6,201,'fixture-A/row-1');
rejects(fn()=>$evidence->confirmReview(91,6,201,'fixture-A/row-1',$dup['review_hash'],'Duplicate original row'));
$reviewData=$report->read($day);$reviewData['purchase_preview']=$invoice;$reviewData['purchase_hour_review_allowed']=true;$reviewData['purchase_hour_review_sources']=$reviewSources;$reviewData['purchase_hour_review_preview']=$reviewA;
$reviewHtml=\Brebo\Office\Finance\Center\View::render($reviewData,$l->projects(),'CSRF',true,'purchases',str_repeat('a',32));
ok(str_contains($reviewHtml,'confirm_hour_attribution')&&str_contains($reviewHtml,'review_hash')&&str_contains($reviewHtml,'Source-201.txt'),'Explicit second confirmation shown in review mode');
unset($reviewData['purchase_hour_review_allowed'],$reviewData['purchase_hour_review_sources'],$reviewData['purchase_hour_review_preview']);
$ordinaryHtml=\Brebo\Office\Finance\Center\View::render($reviewData,$l->projects(),'CSRF',true,'purchases',str_repeat('a',32));
ok(!str_contains($ordinaryHtml,'confirm_hour_attribution')&&!str_contains($ordinaryHtml,'Eigen medewerker'),'No mixed-crew review data in ordinary purchase view');
$choicesA=$evidence->choices($invoice,'2026-W45');
$choicesB=$evidence->choices($invoiceB,'2026-W45');
ok(count($choicesA)===1&&(int)$choicesA[0]['id']===1&&$choicesA[0]['display_name']==='Leverancier A'
    &&count($choicesB)===1&&(int)$choicesB[0]['id']===5,'Mixed crew: only the exact verified supplier is selectable in same project and week');
ok($evidence->choices($invoice,'2026-W44')===[]&&$evidence->choices($unassigned)===[],'Wrong week or absent supplier ID never matches by name');
ok(\Brebo\Office\Finance\Center\PurchaseHourEvidence::forActor($db,'2')->choices($invoice)===[],'No project permission exposes no crew evidence');
$token=$choicesA[0]['token'];$tokenB=$choicesB[0]['token'];
$db->exec("UPDATE office_finance_invoices SET supplier_name='Other identity' WHERE id=91");
$renamed=$l->purchase(91);
ok($evidence->choices($renamed)===[],'Same native ID but changed supplier identity fails closed');
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($renamed),$day,'0',[$token]));
$db->exec("UPDATE office_finance_invoices SET supplier_name='Inhuur A BV' WHERE id=91");
$db->exec("INSERT INTO office_document_contexts VALUES(201,'project','20')");
ok($evidence->choices($invoice)===[],'Changed document scope removes evidence from selection');
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$token]));
$db->exec("DELETE FROM office_document_contexts WHERE document_id=201 AND context_id='20'");
$sourcePath=$storage->authorizedPath($sourceFiles[201]['storage_key']);
$sourceBytes=file_get_contents($sourcePath);file_put_contents($sourcePath,'tampered fixture');
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$token]));
file_put_contents($sourcePath,$sourceBytes);

rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$tokenB]));
rejects(fn()=>$l->bookPurchase(93,Amounts::hash($invoiceB),$day,'0',[$token]));
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',['6:'.$sourceHash(6)]));
rejects(fn()=>$l->bookPurchase(94,Amounts::hash($unassigned),$day,'0',[$token]));
$db->exec("UPDATE office_finance_purchase_hour_attributions SET work_date='2026-11-03' WHERE approved_hours_id=1");
ok($evidence->choices($invoice)===[],'Different work date cannot be attributed');
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$token]));
$db->exec("UPDATE office_finance_purchase_hour_attributions SET work_date='2026-11-02',project_id=20 WHERE approved_hours_id=1");
ok($evidence->choices($invoice)===[],'Different project cannot be attributed');
$db->exec("UPDATE office_finance_purchase_hour_attributions SET project_id=10,person_id=9 WHERE approved_hours_id=1");
ok($evidence->choices($invoice)===[],'Different person cannot be attributed');
$db->exec("UPDATE office_finance_purchase_hour_attributions SET person_id=7 WHERE approved_hours_id=1");
$updatedReview=$evidence->previewReview(91,1,201,'fixture-A/corrected');
$evidence->confirmReview(91,1,201,'fixture-A/corrected',$updatedReview['review_hash'],'Confirmed corrected source locator');
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$token]));
$token=$evidence->choices($invoice)[0]['token'];
$db->exec("UPDATE office_finance_purchase_hour_attributions SET approval_hash='".str_repeat('c',64)."' WHERE approved_hours_id=1");
ok($evidence->choices($invoice)===[],'Changed approval identity is no longer verified');
rejects(fn()=>$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$token]));
$db->prepare("UPDATE office_finance_purchase_hour_attributions SET approval_hash=? WHERE approved_hours_id=1")->execute([$sourceHash(1)]);
$token=$evidence->choices($invoice)[0]['token'];
rejects(fn()=>(new Ledger($db,'2'))->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$token]));
ok($l->purchase(91)['status']==='draft'&&$l->purchase(93)['status']==='draft'
    &&$budgetLabour->forProject(10,$day)['actual_cost_cents']===14000,'Rejected evidence changes neither invoice nor labour costs');
$withoutEvidence=$l->bookPurchase(94,Amounts::hash($unassigned),$day);
ok($budgetLabour->forProject(10,$day)['actual_cost_cents']===14000,'Ordinary booking without evidence leaves labour unchanged');
$l->reverse($withoutEvidence,1,'Synthetic no-evidence correction');
$amountBefore=$report->read($day);$hoursBefore=$sources->approvedHours(10,$day);
$linked=$l->bookPurchase(91,Amounts::hash($invoice),$day,'0',[$token]);
$after=$report->read($day);
ok($after['monthly']['2026-11']['costs']===$amountBefore['monthly']['2026-11']['costs']
    && array_sum(array_column($after['monthly'],'costs'))===$after['direct_cents']+$after['labor_cents']+$after['overhead_cents'],
    'Posted supplier evidence replaces the matching approved labour once in the monthly chart');
ok((int)$l->get($linked)['gross_cents']===7260,'Link cannot change the supplier amount');
ok($after['direct_cents']===$amountBefore['direct_cents']+6000
    &&$after['labor_cents']===$amountBefore['labor_cents']-6000,'Booked invoice replaces only verified supplier A labour valuation');
ok($budgetLabour->forProject(10,$day)['actual_cost_cents']===8000
    &&$budgetLabour->forProject(10,'2026-11-17')['actual_cost_cents']===14000
    &&$sources->valuedLabor(10,$day)['cents']===8000
    &&$sources->approvedHours(10,$day)['seconds']===$hoursBefore['seconds'],'Supplier B and own labour remain, approved hours and pre-booking dates remain intact');
ok($evidence->choices($l->purchase(92))===[]&&count($evidence->choices($invoiceB))===1,'Only A evidence consumed; B remains available');
rejects(fn()=>$l->bookPurchase(92,Amounts::hash($l->purchase(92)),$day,'0',[$token]));
ok($l->purchase(92)['status']==='draft','Same hours cannot cover another active invoice');
$l->reverse($linked,1,'Synthetic correction');
$snapshot=json_decode($l->get($linked)['snapshot_json'],true,32,JSON_THROW_ON_ERROR);
ok($budgetLabour->forProject(10,$day)['actual_cost_cents']===14000
    &&count($snapshot['approved_hour_evidence'])===1
    &&$snapshot['approved_hour_evidence'][0][6]['supplier_id']==='91'
    &&$snapshot['approved_hour_evidence'][0][6]['source_reference']==='fixture-A/corrected'
    &&count($evidence->choices($l->purchase(92)))===1&&count($evidence->choices($invoiceB))===1,
    'Reversal releases only A evidence and retains the verified original source');
echo "PURCHASE_HOUR_EVIDENCE_MIXED_CREW_PASS\n";

// Real isolated ledger: full allocation of a still partially paid invoice, then split expense across two postings.
require_once dirname(__DIR__).'/src/Finance/OfficeBankMutationLink.php';
putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED=enabled');
// Dedicated fixture postings prevent changes to the earlier report/dashboard assertions.
$bankA=$input;$bankA['reference']='BANK-SPLIT-A';$bankA['command_key']=str_repeat('f',32);
$bankB=$input;$bankB['reference']='BANK-SPLIT-B';$bankB['command_key']=str_repeat('9',32);$bankB['net']='20.00';$bankB['vat']='4.20';
$bankExpenseA=$l->manual($bankA,$today);$bankExpenseB=$l->manual($bankB,$today);
$makeBankMutation=static fn(string $id,string $amount):array=>['provider'=>'moneybird','transaction_id'=>'moneybird:fixture:'.$id,
    'source_mutation_id'=>$id,'financial_account_id'=>'fixture','amount'=>$amount,'currency'=>'EUR','booking_date'=>$today,'matching_status'=>'unverified','description'=>'Synthetic mutation'];
$bankFixture=['provider'=>'moneybird','balances_available'=>false,'accounts'=>[['id'=>'fixture','currency'=>'EUR']],
    'transactions'=>[$makeBankMutation('payment1','30.00'),$makeBankMutation('payment2','70.00'),$makeBankMutation('expense','-36.30')]];
$linker=new \Brebo\Office\Finance\OfficeBankMutationLink($db,'1');
$readBank=static fn()=>\Brebo\Office\Finance\OfficeBankReferenceCheck::read($db,'1',$bankFixture,$today);
$command=static fn(string $selection,string $amount,int $remaining)=>['confirmed'=>'yes','invoice'=>$selection,'bucket'=>'regular','allocation_amount'=>$amount,'expected_remaining'=>(string)$remaining];
$first=$linker->review($bankFixture,$readBank(),'moneybird:fixture:payment1');
$selection=$id.':'.$service->get($id)['revision'];
rejects(fn()=>(new \Brebo\Office\Finance\OfficeBankMutationLink($db,'2'))->review($bankFixture,$readBank(),'moneybird:fixture:payment1'));
$linker->confirm($first,$command($selection,'30.00',3000),$today);
ok(($readBank()['rows'][0]['payment_state']??null)==='paid'&&(int)$service->get($id)['paid_cents']===5100,'Fully allocated payment green although invoice is partly paid');
rejects(fn()=>$linker->confirm($first,$command($selection,'30.00',3000),$today));
$second=$linker->review($bankFixture,$readBank(),'moneybird:fixture:payment2');
$linker->confirm($second,$command($id.':'.$service->get($id)['revision'],'70.00',7000),$today);
$expense=$linker->review($bankFixture,$readBank(),'moneybird:fixture:expense');
$expenseSelection=$bankExpenseA.':'.$l->get($bankExpenseA)['revision'];
$linker->confirm($expense,$command($expenseSelection,'12.10',3630),$today);
$part=$readBank()['rows'][2];
ok($part['payment_state']==='partially_paid'&&$part['remaining_cents']===2420&&(int)$l->get($bankExpenseA)['paid_cents']===1210,'Orange payment although first purchase is fully paid');
$next=$linker->review($bankFixture,$readBank(),'moneybird:fixture:expense');
$nextSelection=$bankExpenseB.':'.$l->get($bankExpenseB)['revision'];
rejects(fn()=>$linker->confirm($expense,$command($nextSelection,'24.20',3630),$today));
rejects(fn()=>$linker->confirm($next,$command($nextSelection,'24.21',2420),$today));
rejects(fn()=>$l->payment('expense',$bankExpenseB,(int)$l->get($bankExpenseB)['revision'],'24.20',$today,'moneybird:fixture:expense:a0002','regular',$today));
$linker->confirm($next,$command($nextSelection,'24.20',2420),$today);
$colored=$readBank()['rows'];
ok(array_column($colored,'payment_state')===['paid','paid','paid']&&$colored[2]['remaining_cents']===0&&count($colored[2]['targets'])===2
    &&(int)$service->get($id)['paid_cents']===12100&&(int)$l->get($bankExpenseA)['paid_cents']===1210&&(int)$l->get($bankExpenseB)['paid_cents']===2420,'Collective payment green only after both invoices, no duplicate payment');
rejects(fn()=>$linker->confirm($next,$command($nextSelection,'24.20',2420),$today));
echo "OFFICE_BANK_LINK_LEDGER_PASS\n";

// Existing native cash planning and a cash-only movement: no fabricated invoice or second expense.
$cashOnly=$bankFixture;$cashOnly['transactions']=[$makeBankMutation('cash_fee','-8.50'),$makeBankMutation('cash_mix','30.00')];
$readCash=static fn()=>\Brebo\Office\Finance\OfficeBankReferenceCheck::read($db,'1',$cashOnly,$today);
$cashCount=(int)$db->query('SELECT COUNT(*) FROM office_finance_postings')->fetchColumn();
$saleCount=(int)$db->query('SELECT COUNT(*) FROM office_finance_sales_invoice')->fetchColumn();
$cashCommand=static fn(string $amount,int $remaining,string $reason)=>['confirmed'=>'yes','link_kind'=>'cash','bucket'=>'regular','allocation_amount'=>$amount,'expected_remaining'=>(string)$remaining,'cash_reason'=>$reason,'cash_description'=>'Synthetic actual movement'];
$fee=$linker->review($cashOnly,$readCash(),'moneybird:fixture:cash_fee');
$linker->confirm($fee,$cashCommand('8.50',850,'bankkosten'),$today);
ok($readCash()['rows'][0]['payment_state']==='paid'&&$readCash()['rows'][0]['targets'][0]['type']==='plan_out','Noninvoice outgoing cash fully allocated');
rejects(fn()=>$linker->confirm($fee,$cashCommand('8.50',850,'bankkosten'),$today));
$planning->add(['direction'=>'in','bucket'=>'regular','amount'=>'20.00','due_date'=>$today,'description'=>'Synthetic other receipt','reference'=>'BANK-CASH-PLAN-TEST'],$today);
$plan=array_values(array_filter($planning->plans(),static fn($p)=>$p['evidence_reference']==='BANK-CASH-PLAN-TEST'))[0];
$mix=$linker->review($cashOnly,$readCash(),'moneybird:fixture:cash_mix');
$linker->confirm($mix,$cashCommand('10.00',3000,'overig'),$today);
ok($readCash()['rows'][1]['payment_state']==='partially_paid'&&$readCash()['rows'][1]['remaining_cents']===2000,'Part of composite noninvoice receipt is orange');
$mixNext=$linker->review($cashOnly,$readCash(),'moneybird:fixture:cash_mix');
$planChoice='plan:'.$plan['id'].':2000';
$wrongBucket=$command($planChoice,'20.00',2000);$wrongBucket['bucket']='g';
rejects(fn()=>$linker->confirm($mixNext,$wrongBucket,$today));
$linker->confirm($mixNext,$command($planChoice,'20.00',2000),$today);
ok($readCash()['rows'][1]['payment_state']==='paid'&&count($readCash()['rows'][1]['targets'])===2
    &&(int)$db->query('SELECT COUNT(*) FROM office_finance_postings')->fetchColumn()===$cashCount
    &&(int)$db->query('SELECT COUNT(*) FROM office_finance_sales_invoice')->fetchColumn()===$saleCount,'Composite cash allocation completes with no invoice or P&L fabrication');
echo "OFFICE_BANK_WITHOUT_INVOICE_PASS\n";
