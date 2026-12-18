<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Intake/OfficeMount.php';
require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceBankPanel.php';
require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceView.php';
use Brebo\Office\Finance\OfficeFinanceView;

putenv('OFFICE_BASE_PATH=/office-test');
$queues = array_keys(OfficeFinanceView::QUEUES);
$data = ['counts'=>array_fill_keys($queues,0),'amounts_inc_vat'=>array_fill_keys($queues,0),
  'queues'=>array_fill_keys($queues,[]),'generated_at'=>1,
  'bank_snapshot'=>['provider'=>'moneybird','balances_available'=>false,'period'=>'this_month',
    'accounts'=>[['id'=>'101','name'=>'PRIVATE_BANK_MARKER','identifier'=>'PRIVATE_IBAN_MARKER','currency'=>'EUR']], 'transactions'=>[],
    'booked_balances'=>['source'=>'moneybird_bank_balance_report','period'=>'this_month','retrieved_at'=>'2026-12-17T12:00:00.000Z',
      'accounts'=>[['financial_account_id'=>'101','amount'=>'9876543.21']]]]];
foreach ([null, false, 'true', 1] as $allowed) {
  $data['bank_read_allowed'] = $allowed;
  $html = OfficeFinanceView::render($data, 'payments');
  if (str_contains($html, 'PRIVATE_BANK_MARKER') || str_contains($html, 'PRIVATE_IBAN_MARKER')
      || str_contains($html, '€ 9.876.543,21') || str_contains($html, 'aria-label="Bankgegevens"')) throw new RuntimeException('Unauthorized bank panel rendered');
}
$data['finance_unlinked_project'] = true;
putenv('OFFICE_FINANCE_CENTER_ENABLED=enabled');
$data['bank_read_allowed'] = false;
$data['bank_read_state'] = 'permission_missing';
$html = OfficeFinanceView::render($data, 'payments');
if (!str_contains($html, 'Bankgegevens zijn voor jouw account niet beschikbaar.') || str_contains($html, 'nog niet geactiveerd')) throw new RuntimeException('Permission state missing or configuration leaked');
$data['bank_read_state'] = 'disabled';
$html = OfficeFinanceView::render($data, 'payments');
if (!str_contains($html, 'bankkoppeling is nog niet geactiveerd') || str_contains($html, 'PRIVATE_BANK_MARKER')) throw new RuntimeException('Disabled bank state missing or bank data leaked');
$data['bank_read_state'] = 'ready';
$data['bank_read_allowed'] = true;
$html = OfficeFinanceView::render($data, 'payments');
if (!str_contains($html, 'PRIVATE_BANK_MARKER') || !str_contains($html, '€ 9.876.543,21') || !str_contains($html, 'aria-label="Bankgegevens"')) throw new RuntimeException('Authorized bank panel or period missing');
if (str_contains(OfficeFinanceView::render($data, 'dashboard'), 'PRIVATE_BANK_MARKER') || str_contains(OfficeFinanceView::render($data, 'dashboard'), 'PRIVATE_IBAN_MARKER')) throw new RuntimeException('Bank details must stay in payments, not dashboard');
$data['project'] = ['office_project_id'=>7, 'title'=>'Project'];
if (str_contains(OfficeFinanceView::render($data, 'dashboard'), 'PRIVATE_BANK_MARKER')) throw new RuntimeException('Organisation bank panel leaked into project overview');
if (str_contains(OfficeFinanceView::render($data, 'payments'), 'PRIVATE_BANK_MARKER')) throw new RuntimeException('Organisation bank panel leaked into project payments');
$data['project'] = null;
unset($data['finance_unlinked_project'], $data['bank_read_state']);
putenv('OFFICE_FINANCE_CENTER_ENABLED');
putenv('OFFICE_BASE_PATH=/office');
if (str_contains(OfficeFinanceView::render($data, 'payments'), 'PRIVATE_BANK_MARKER')) throw new RuntimeException('Bank panel in production');
putenv('OFFICE_BASE_PATH=/office-test');
$data['bank_snapshot'] = null;
if (!str_contains(OfficeFinanceView::render($data, 'payments'), 'nog niet verbonden')) throw new RuntimeException('Authorized offline state missing');
echo "OFFICE_FINANCE_BANK_VIEW_OK\n";

require_once dirname(__DIR__).'/src/Finance/OfficeBankReferenceCheck.php';
use Brebo\Office\Finance\OfficeBankReferenceCheck;
use Brebo\Office\Finance\OfficeFinanceBankPanel;

function bankCheck(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function bankBlocked(callable $fn):void{try{$fn();}catch(DomainException|InvalidArgumentException $e){return;}throw new RuntimeException('Expected bank check rejection');}
$dsn=getenv('OFFICE_BANK_REFERENCE_TEST_DSN')?:'sqlite::memory:';
if(!in_array($dsn,['sqlite::memory:','mysql:host=127.0.0.1;port=3306;dbname=finance_bank_reference_ci;charset=utf8mb4'],true))throw new RuntimeException('Disposable bank test database required');
$db=new PDO($dsn,getenv('OFFICE_BANK_REFERENCE_TEST_USER')?:null,getenv('OFFICE_BANK_REFERENCE_TEST_PASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($dsn!=='sqlite::memory:'&&($db->query('SELECT DATABASE()')->fetchColumn()!=='finance_bank_reference_ci'||(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0))throw new RuntimeException('Fresh isolated bank test database required');
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER);
CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);
CREATE TABLE office_project_memberships(operator_id INTEGER,project_id INTEGER,permission TEXT);
CREATE TABLE office_finance_postings(id INTEGER PRIMARY KEY,operator_id INTEGER,status TEXT,paid_cents INTEGER,gross_cents INTEGER,cash_due INTEGER,revision INTEGER,document_ref VARCHAR(100),booking_date VARCHAR(10));
CREATE TABLE office_finance_posting_lines(posting_id INTEGER,office_project_id INTEGER);
CREATE TABLE office_finance_sales_invoice(id INTEGER PRIMARY KEY,operator_id INTEGER,office_project_id INTEGER,status TEXT,paid_cents INTEGER,gross_cents INTEGER,revision INTEGER,invoice_number VARCHAR(100),invoice_date VARCHAR(10));
CREATE TABLE office_finance_sales_receipt(invoice_id INTEGER,amount_cents INTEGER,receipt_date TEXT,evidence_reference TEXT);
CREATE TABLE office_finance_cash_plan(id INTEGER PRIMARY KEY,operator_id INTEGER,office_project_id INTEGER,status TEXT,direction TEXT,account_bucket TEXT,amount_cents INTEGER,paid_cents INTEGER,description VARCHAR(255),due_date VARCHAR(10));
CREATE TABLE office_finance_invoices(id INTEGER PRIMARY KEY,supplier_name VARCHAR(255),invoice_number VARCHAR(128),invoice_date VARCHAR(10),total VARCHAR(30),currency VARCHAR(3),status VARCHAR(24));
CREATE TABLE office_finance_invoice_lines(invoice_id INTEGER,office_project_id INTEGER);
CREATE TABLE office_finance_cash_records(bank_reference VARCHAR(160) PRIMARY KEY,entity_type TEXT,entity_id INTEGER,account_bucket TEXT,amount_cents INTEGER,payment_date TEXT);
INSERT INTO office_operator_accounts VALUES(1,1),(2,1),(3,0),(4,1);
INSERT INTO office_module_permissions VALUES(1,'finance','read'),(1,'finance','bank_read'),(2,'finance','read'),(3,'finance','read'),(3,'finance','bank_read'),(4,'finance','read'),(4,'finance','bank_read');
INSERT INTO office_project_memberships VALUES(1,10,'read'),(4,20,'manage');
INSERT INTO office_finance_postings VALUES(1,1,'booked',6000,6000,1,1,'Fixture betaald','2026-11-01'),(2,4,'booked',6000,10000,1,1,'Fixture privé','2026-11-01'),(3,1,'booked',6000,6000,1,1,'Fixture gemengd','2026-11-01'),(4,1,'reversed',6000,6000,1,1,'Fixture omgekeerd','2026-11-01'),(5,1,'booked',0,10000,1,2,'Fixture open','2026-11-01');
INSERT INTO office_finance_posting_lines VALUES(1,10),(2,20),(3,10),(3,20),(4,10),(5,10);
INSERT INTO office_finance_sales_invoice VALUES(1,1,10,'sent',5000,10000,1,'Fixture verkoop deel','2026-11-01'),(2,1,10,'sent',4000,4000,1,'Fixture verkoop vol','2026-11-01'),(3,4,20,'sent',6000,10000,1,'Fixture privé','2026-11-01'),(4,1,10,'sent',5000,4000,1,'Fixture afwijkend','2026-11-01');
INSERT INTO office_finance_cash_plan VALUES(1,1,10,'settled','in','regular',5000,5000,'Fixture kaspost','2026-11-05'),(2,4,20,'settled','in','regular',5000,5000,'Fixture andere kaspost','2026-11-05');
INSERT INTO office_finance_cash_records VALUES
('moneybird:acct:expense','expense',1,'regular',6000,'2026-11-05'),
('moneybird:acct:sale','sale',1,'regular',5000,'2026-11-05'),
('moneybird:acct:amount','expense',1,'regular',6100,'2026-11-05'),
('moneybird:acct:date','expense',1,'regular',6000,'2026-11-04'),
('moneybird:acct:sign','expense',1,'regular',6000,'2026-11-05'),
('moneybird:acct:other','expense',2,'regular',6000,'2026-11-05'),
('moneybird:acct:mixed','expense',3,'regular',6000,'2026-11-05'),
('moneybird:acct:reversed','expense',4,'regular',6000,'2026-11-05'),
('moneybird:acct:plan','plan_in',1,'regular',5000,'2026-11-05'),
('moneybird:acct:wrong_sale','sale',1,'regular',5000,'2026-11-05'),
('moneybird:acct:CASE','expense',1,'regular',6000,'2026-11-05'),
('moneybird:acct:plan_other','plan_in',2,'regular',5000,'2026-11-05');
INSERT INTO office_finance_sales_receipt VALUES
(1,5000,'2026-11-05','moneybird:acct:sale'),
(2,4000,'2026-11-05','moneybird:acct:receipt'),
(3,6000,'2026-11-05','moneybird:acct:private_receipt'),
(4,5000,'2026-11-05','moneybird:acct:wrong_sale'),
(1,5000,'2026-11-05','moneybird:acct:double_receipt'),
(4,5000,'2026-11-05','moneybird:acct:double_receipt');");
putenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED=enabled');
$mutation=static function(string $id,string $amount,array $replace=[]):array{
    return array_replace(['provider'=>'moneybird','transaction_id'=>'moneybird:acct:'.$id,
        'source_mutation_id'=>$id,'financial_account_id'=>'acct','amount'=>$amount,'currency'=>'EUR',
        'booking_date'=>'2026-11-05','description'=>'Fixture <script>','matching_status'=>'unverified'], $replace);
};
$bank=['provider'=>'moneybird','balances_available'=>false,'accounts'=>[['id'=>'acct','name'=>'Fixture','identifier'=>'NLTEST','currency'=>'EUR']],
    'transactions'=>[
        $mutation('expense','-60.0000'),$mutation('sale','50.00'),$mutation('receipt','40.00'),
        $mutation('absent','5.00'),$mutation('amount','-60.00'),$mutation('date','-60.00'),
        $mutation('sign','60.00'),$mutation('other','-60.00'),$mutation('mixed','-60.00'),
        $mutation('reversed','-60.00'),$mutation('plan','50.00'),$mutation('wrong_sale','50.00'),
        $mutation('case','-60.00'),$mutation('plan_other','50.00'),
        $mutation('private_receipt','60.00'),$mutation('double_receipt','50.00'),
        $mutation('fraction','5.0001'),$mutation('foreign','5.00',['currency'=>'USD']),
        $mutation('future','5.00',['booking_date'=>'2026-11-06']),
        $mutation('forged','5.00',['transaction_id'=>'moneybird:acct:expense']),
        $mutation('duplicate','5.00'),$mutation('duplicate','6.00'),
    ]];
$before=$db->query('SELECT SUM(paid_cents) FROM office_finance_sales_invoice')->fetchColumn();
$count=$db->query('SELECT COUNT(*) FROM office_finance_cash_records')->fetchColumn();
$check=OfficeBankReferenceCheck::read($db,'1',$bank,'2026-11-05');
$expected=['not_verifiable','exact','receipt_only','no_visible_reference','different','different','different',
    'no_visible_reference','no_visible_reference','different','exact','different','no_visible_reference',
    'no_visible_reference','no_visible_reference','different','not_verifiable','not_verifiable','not_verifiable',
    'not_verifiable','not_verifiable','not_verifiable'];
bankCheck(array_column($check['rows'],'status')===$expected,'Exact reference, direction, amount, date, ACL, conflict and invalid cases');
$valid=$bank;$valid['transactions']=array_slice($bank['transactions'],0,19);
$check=OfficeBankReferenceCheck::read($db,'1',$valid,'2026-11-05');
bankCheck($check['rows'][0]['status']==='exact'&&$check['rows'][0]['reference']==='moneybird:acct:expense','Exact cents despite trailing zero decimals');
bankCheck($check['rows'][0]['target']===['type'=>'expense','id'=>1]
    &&$check['rows'][1]['target']===['type'=>'sale','id'=>1]
    &&$check['rows'][2]['target']===['type'=>'sale','id'=>2]
    &&$check['rows'][10]['target']===['type'=>'plan_in','id'=>1]
    &&!isset($check['rows'][3]['target'])&&!isset($check['rows'][7]['target'])&&!isset($check['rows'][8]['target'])
    ,'Only matched and visible Office invoice/expense targets');
bankCheck(($check['rows'][0]['payment_state']??null)==='paid'
    &&($check['rows'][1]['payment_state']??null)==='paid'
    &&($check['rows'][2]['payment_state']??null)==='paid'&&($check['rows'][10]['payment_state']??null)==='paid','Fully allocated bank amount is green even when its invoice is partially paid');
foreach([3,4,5,6,7,8,9,11,12,13,14,15,16,17,18] as $i)bankCheck(!isset($check['rows'][$i]['payment_state']),'No unverified or non-invoice payment colour');
$other=OfficeBankReferenceCheck::read($db,'4',$valid,'2026-11-05');
bankCheck($other['rows'][0]['status']==='no_visible_reference'&&$other['rows'][7]['status']==='exact'
    &&$other['rows'][14]['status']==='receipt_only','Only full authorized project scope');
bankBlocked(fn()=>OfficeBankReferenceCheck::read($db,'2',$valid,'2026-11-05'));
bankBlocked(fn()=>OfficeBankReferenceCheck::read($db,'3',$valid,'2026-11-05'));
putenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED=disabled');
bankBlocked(fn()=>OfficeBankReferenceCheck::read($db,'1',$valid,'2026-11-05'));
putenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED=enabled');
putenv('OFFICE_BASE_PATH=/office');
bankBlocked(fn()=>OfficeBankReferenceCheck::read($db,'1',$valid,'2026-11-05'));
putenv('OFFICE_BASE_PATH=/office-test');
$bad=$valid;$bad['provider']='other';
bankBlocked(fn()=>OfficeBankReferenceCheck::read($db,'1',$bad,'2026-11-05'));
$long=$valid;$long['transactions']=array_fill(0,101,$mutation('long','1.00'));
$limit=OfficeBankReferenceCheck::read($db,'1',$long,'2026-11-05');
bankCheck($limit['shown']===100&&$limit['limited'],'Bounded bank comparison');
$long['transactions'][0]=$valid['transactions'][0];
$long['transactions'][100]=$valid['transactions'][0];
$limit=OfficeBankReferenceCheck::read($db,'1',$long,'2026-11-05');
bankCheck($limit['rows'][0]['status']==='not_verifiable','Duplicate outside display limit invalidates visible reference');
require_once dirname(__DIR__).'/src/Finance/OfficeMoneybirdBankSnapshot.php';
$raw=['status'=>'ok','provider'=>'moneybird','bank'=>['balances_available'=>false,'period'=>'this_week','accounts'=>[
    ['id'=>'acct','currency'=>'EUR'],['id'=>'float','currency'=>'EUR'],['id'=>'twice','currency'=>'EUR'],['id'=>'twice','currency'=>'XXX']],
    'transactions'=>[
      ['id'=>'expense','financial_account_id'=>'acct','amount'=>'-60.00','date'=>'2026-11-05'],
      ['id'=>'expense','financial_account_id'=>'acct','amount'=>'bad','date'=>'2026-11-05'],
      ['id'=>'sale','financial_account_id'=>'acct','amount'=>'50.00','date'=>'2026-11-05'],
      ['id'=>'float','financial_account_id'=>'float','amount'=>5.2,'date'=>'2026-11-05'],
      ['id'=>'duplicate_account','financial_account_id'=>'twice','amount'=>'10.00','date'=>'2026-11-05']
    ]]];
$normalized=\Brebo\Office\Finance\OfficeMoneybirdBankSnapshot::fromIntegrationApi($raw);
bankCheck($normalized['period']==='this_week','Preserve fallback bank period');
bankCheck(count($normalized['transactions'])===4
    &&$normalized['transactions'][0]['matching_status']==='ambiguous_source'
    &&$normalized['transactions'][0]['amount']==='-60.00','Raw duplicate cannot overwrite exact bank evidence');
$normalizedCheck=OfficeBankReferenceCheck::read($db,'1',$normalized,'2026-11-05');
bankCheck(array_column($normalizedCheck['rows'],'status')===['not_verifiable','exact','not_verifiable','not_verifiable'],'Normalized raw ambiguity and floating point are never matchable');
bankCheck($before===$db->query('SELECT SUM(paid_cents) FROM office_finance_sales_invoice')->fetchColumn()
    &&$count===$db->query('SELECT COUNT(*) FROM office_finance_cash_records')->fetchColumn()&&!$db->inTransaction(),'Comparison does not write or leave open transaction');
$panel=OfficeFinanceBankPanel::render($valid,$check);
bankCheck(str_contains($panel,'Zichtbare registratie komt overeen')&&str_contains($panel,'Geen zichtbare koppeling')
    &&str_contains($panel,'Afwijkende registratie; controleren')&&str_contains($panel,'<code>acct:expense</code>')&&!str_contains($panel,'<code>moneybird:')&&str_contains($panel,'bank_ref=moneybird%3Aacct%3Aexpense')
    &&str_contains($panel,'&lt;script&gt;')&&!str_contains($panel,'<script>')&&str_contains($panel,'Geen automatische betalingsbevestiging')
    &&str_contains($panel,'posting=1')&&str_contains($panel,'verkoop?id=1')&&!str_contains($panel,'posting=2')
    &&str_contains($panel,'Getoonde mutaties:')&&str_contains($panel,'Dit is geen volledige bankreconciliatie'),'Safe reconciliation labels, scope-bound links and provider-free visible reference');
require_once dirname(__DIR__).'/src/Finance/OfficeBankMutationLink.php';
use Brebo\Office\Finance\OfficeBankMutationLink;
putenv('OFFICE_FINANCE_CENTER_ENABLED=enabled');
$db->exec("INSERT INTO office_module_permissions VALUES(1,'finance','draft_edit')");
$linker=new OfficeBankMutationLink($db,'1');
$unknown=$linker->review($valid,$check,'moneybird:acct:absent');$unknown['csrf']='fixture';
bankCheck($unknown['editable']&&$unknown['type']==='sale'&&$unknown['cents']===500&&array_map('intval',array_column($unknown['options'],'id'))===[1],'Open visible sale choice only');
$form=OfficeBankMutationLink::render($unknown);
bankCheck(str_contains($form,'name="invoice"')&&str_contains($form,'name="allocation_amount"')&&str_contains($form,'name="expected_remaining"')&&str_contains($form,'Koppelen zonder factuur')&&str_contains($form,'name="cash_reason"')&&str_contains($form,'name="confirmed"')&&str_contains($form,'fixture')&&!str_contains($form,'Fixture privé'),'Confirmed form with scoped choices');
$matched=$linker->review($valid,$check,'moneybird:acct:sale');$matched['csrf']='fixture';
bankCheck(!$matched['editable']&&str_contains(OfficeBankMutationLink::render($matched),'Volledig gekoppeld')&&!str_contains(OfficeBankMutationLink::render($matched),'name="invoice"'),'Matched mutation cannot be booked again');
bankBlocked(fn()=>$linker->confirm($matched,['confirmed'=>'yes','invoice'=>'1:1','bucket'=>'regular'],'2026-11-05'));
bankBlocked(fn()=>$linker->confirm($unknown,['confirmed'=>'yes','invoice'=>'3:1','bucket'=>'regular','allocation_amount'=>'5.00','expected_remaining'=>'500'],'2026-11-05'));
bankBlocked(fn()=>$linker->confirm($unknown,['invoice'=>'1:1','bucket'=>'regular','allocation_amount'=>'5.00','expected_remaining'=>'500'],'2026-11-05'));
$panel=OfficeFinanceBankPanel::render($valid,$check,$unknown,'fixture-nonce');
bankCheck(substr_count($panel,'<tr class="office-bank-paid"')===4&&substr_count($panel,'<tr class="office-bank-partial"')===0
    &&str_contains($panel,'data-bank-link=')&&str_contains($panel,'dblclick')&&str_contains($panel,'id="bank-link"'),'Exact full/partial colours, form and doubleclick');
// Two booked expense legs under one bank mutation, with no invoice-balance inference.
$split=$bank;$split['transactions']=[$mutation('split','-100.00'),$mutation('split_full','-100.00'),$mutation('split_hidden','-100.00'),$mutation('split_gap','-100.00'),$mutation('split_over','-100.00')];
$db->exec("INSERT INTO office_finance_cash_records VALUES
('moneybird:acct:split','expense',1,'regular',3000,'2026-11-05'),
('moneybird:acct:split_full','expense',1,'regular',6000,'2026-11-05'),
('moneybird:acct:split_full:a0002','expense',5,'regular',4000,'2026-11-05'),
('moneybird:acct:split_hidden','expense',1,'regular',3000,'2026-11-05'),
('moneybird:acct:split_hidden:a0002','expense',2,'regular',7000,'2026-11-05'),
('moneybird:acct:split_gap','expense',1,'regular',3000,'2026-11-05'),
('moneybird:acct:split_gap:a0003','expense',5,'regular',4000,'2026-11-05'),
('moneybird:acct:split_over','expense',1,'regular',6000,'2026-11-05'),
('moneybird:acct:split_over:a0002','expense',5,'regular',5000,'2026-11-05')");
$splitCheck=OfficeBankReferenceCheck::read($db,'1',$split,'2026-11-05');
bankCheck(array_column($splitCheck['rows'],'status')===['partially_allocated','exact','different','different','different'],'Group totals, hidden leg, gap and over-allocation');
bankCheck($splitCheck['rows'][0]['remaining_cents']===7000&&$splitCheck['rows'][0]['next_reference']==='moneybird:acct:split:a0002'
    &&$splitCheck['rows'][1]['remaining_cents']===0&&count($splitCheck['rows'][1]['targets'])===2
    &&!isset($splitCheck['rows'][2]['payment_state'],$splitCheck['rows'][2]['next_reference'],$splitCheck['rows'][2]['targets']),'No hidden target/amount or false completion');
$part=$linker->review($split,$splitCheck,'moneybird:acct:split');$part['csrf']='fixture';
bankCheck($part['editable']&&$part['remaining_cents']===7000&&str_contains(OfficeBankMutationLink::render($part),'Nog te koppelen'),'Partial allocation can continue');
$splitHtml=OfficeFinanceBankPanel::render($split,$splitCheck,$part,'fixture-nonce');
bankCheck(substr_count($splitHtml,'<tr class="office-bank-paid"')===1&&substr_count($splitHtml,'<tr class="office-bank-partial"')===1,'Allocation colors are independent of invoices');
bankBlocked(fn()=>$linker->confirm($part,['confirmed'=>'yes','invoice'=>'5:2','bucket'=>'regular','allocation_amount'=>'70.01','expected_remaining'=>'7000'],'2026-11-05'));
bankBlocked(fn()=>$linker->confirm($part,['confirmed'=>'yes','invoice'=>'5:2','bucket'=>'regular','allocation_amount'=>'5.00','expected_remaining'=>'7001'],'2026-11-05'));
$data['bank_snapshot']=$valid;$data['bank_reference_check']=$check;$data['bank_read_allowed']=true;$data['project']=null;
bankCheck(str_contains(OfficeFinanceView::render($data,'payments'),'Zichtbare registratie komt overeen'),'Authorized organisation bank view');
$data['bank_read_allowed']=false;
bankCheck(!str_contains(OfficeFinanceView::render($data,'payments'),'moneybird:acct:expense'),'Unauthorized bank view');
$data['bank_read_allowed']=true;$data['project']=['office_project_id'=>10,'title'=>'Fixture'];
bankCheck(!str_contains(OfficeFinanceView::render($data,'payments'),'Zichtbare registratie komt overeen'),'No organisation reconciliation projection in project view');
// Match suggestions are read-only and use actual accessible sales, purchase bookings and receipt drafts.
require_once dirname(__DIR__).'/src/Finance/OfficeBankMatchSearch.php';
$db->exec("INSERT INTO office_finance_sales_invoice VALUES(5,1,10,'sent',0,2500,1,'F-2026-1234','2026-11-01');
INSERT INTO office_finance_postings VALUES(6,1,'booked',0,3000,1,1,'Leverancier / INV-9876','2026-11-01');
INSERT INTO office_finance_posting_lines VALUES(6,10);
INSERT INTO office_finance_invoices VALUES(1,'Bon leverancier','BON-1234','2026-11-01','12.34','EUR','draft'),(2,'Private receipt','BON-1234','2026-11-01','12.34','EUR','draft');
INSERT INTO office_finance_invoice_lines VALUES(1,10),(2,20)");
$matchBank=$bank;$matchBank['transactions']=[$mutation('search_sale','25.00',['description'=>'BETALING F-2026-1234']),$mutation('search_expense','-30.00',['description'=>'INV-9876']),$mutation('search_receipt','-12.34',['description'=>'BON-1234'])];
$matchCheck=OfficeBankReferenceCheck::read($db,'1',$matchBank,'2026-11-05');
$searcher=new \Brebo\Office\Finance\OfficeBankMatchSearch($db,'1');
$matches=$searcher->read($matchBank,$matchCheck);
bankCheck($matches['suggestions']['moneybird:acct:search_sale'][0]['type']==='sale'&&$matches['suggestions']['moneybird:acct:search_sale'][0]['id']===5
    &&$matches['suggestions']['moneybird:acct:search_expense'][0]['type']==='expense'&&$matches['suggestions']['moneybird:acct:search_expense'][0]['id']===6
    &&$matches['suggestions']['moneybird:acct:search_receipt'][0]['type']==='draft'&&$matches['suggestions']['moneybird:acct:search_receipt'][0]['id']===1
    &&!$matches['suggestions']['moneybird:acct:search_receipt'][0]['bookable']&&!str_contains(json_encode($matches),'Private receipt'),'Scope-safe proposals for all three document types, draft cannot book');
$reverse=$searcher->read($matchBank,$matchCheck,'draft',1);
bankCheck(count($reverse['reverse'])===1&&$reverse['reverse'][0]['reference']==='moneybird:acct:search_receipt','Reverse search from receipt to bank');
$denied=false;try{$searcher->read($matchBank,$matchCheck,'draft',2);}catch(OutOfBoundsException $e){$denied=true;}bankCheck($denied,'Direct reverse search cannot access hidden draft');
bankBlocked(fn()=>(new \Brebo\Office\Finance\OfficeBankMatchSearch($db,'2'))->read($matchBank,$matchCheck));
$searchHtml=OfficeFinanceBankPanel::render($matchBank,$matchCheck,null,null,$reverse);
bankCheck(str_contains($searchHtml,'Bankmutaties bij Bon leverancier')&&str_contains($searchHtml,'Voorstel:')&&!str_contains($searchHtml,'Private receipt'),'Reverse result and automatic suggestions visible without hidden record');
echo "OFFICE_BANK_MATCH_SEARCH_PASS\n";
echo "OFFICE_BANK_EXACT_REFERENCE_CHECK_PASS\n";
