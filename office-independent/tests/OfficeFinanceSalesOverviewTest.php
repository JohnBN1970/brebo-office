<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Finance/OfficeFinanceAccess.php';
require dirname(__DIR__).'/src/Finance/OfficeFinanceSalesOverview.php';
require dirname(__DIR__).'/src/Intake/OfficeMount.php';
require dirname(__DIR__).'/src/Finance/OfficeFinanceBankPanel.php';
require dirname(__DIR__).'/src/Finance/OfficeFinanceView.php';
use Brebo\Office\Finance\OfficeFinanceSalesOverview as Overview;
use Brebo\Office\Finance\OfficeFinanceView;
function overviewCheck(bool $ok,string $message): void{if(!$ok)throw new RuntimeException($message);}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER);INSERT INTO office_operator_accounts VALUES(1,1),(2,1),(3,0);
CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);INSERT INTO office_module_permissions VALUES(1,'finance','read'),(2,'finance','read'),(3,'finance','read');
CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT);INSERT INTO office_project_memberships VALUES(10,1,'read'),(10,1,'manage'),(20,2,'read');
CREATE TABLE office_finance_sales_invoice(id INTEGER PRIMARY KEY,office_project_id INTEGER,operator_id INTEGER,invoice_date TEXT,due_date TEXT,net_cents INTEGER,gross_cents INTEGER,paid_cents INTEGER,status TEXT,invoice_number TEXT);
INSERT INTO office_finance_sales_invoice VALUES
(1,10,1,'2026-10-01','2026-10-01',10000,12100,2100,'sent','1'),
(2,10,1,'2026-11-01','2026-11-07',20000,24200,24200,'sent','2'),
(3,NULL,1,'2025-12-01','2025-12-15',30000,36300,0,'sent','3'),
(4,20,2,'2026-10-01','2026-10-15',999999,999999,0,'sent','4'),
(5,NULL,2,'2026-10-01','2026-10-15',888888,888888,0,'sent','5'),
(6,10,1,'2026-11-07','2026-11-21',50000,60500,0,'draft',NULL),
(7,10,1,'2026-11-07','2026-11-21',700000,847000,0,'sending',NULL),
(8,10,1,'2026-11-07','2026-11-21',800000,968000,0,'reconciliation_required',NULL),
(9,10,1,'2026-11-10','2026-12-24',40000,48400,0,'sent','9');
CREATE TABLE office_project_contracts(id INTEGER PRIMARY KEY,office_project_id INTEGER,contract_amount TEXT,currency TEXT,status TEXT);INSERT INTO office_project_contracts VALUES(100,10,'1000.00','EUR','signed'),(200,20,'99999.00','EUR','signed');
CREATE TABLE office_finance_sales_context(invoice_id INTEGER,source_contract_id INTEGER,source_term_id INTEGER);INSERT INTO office_finance_sales_context VALUES(1,100,101),(2,100,102),(6,100,103);
CREATE TABLE office_project_terms(id INTEGER,contract_id INTEGER,status TEXT);INSERT INTO office_project_terms VALUES(101,100,'paid'),(102,100,'planned'),(103,100,'planned');");
$q=$db->prepare("INSERT INTO office_finance_sales_invoice VALUES(?,NULL,1,'2026-11-07','2026-11-21',100,121,0,'draft',NULL)");for($i=10;$i<260;$i++)$q->execute([$i]);
$writes=$db->query('SELECT total_changes()')->fetchColumn();$all=Overview::read($db,'1',null,'2026-11-07');
overviewCheck($all['ytd_net_cents']===30000,'YTD excludes drafts, unknown delivery and other years or future dates');
overviewCheck($all['outstanding_gross_cents']===94700&&$all['overdue_gross_cents']===46300,'Actual receipts deducted from issued amounts');
overviewCheck($all['receipts_by_days']===[30=>46300,60=>94700,90=>94700],'Cash horizons use due date and actual remaining receipts; drafts excluded');
overviewCheck($all['paid_gross_cents']===26300&&$all['draft_gross_cents']===90750&&$all['draft_count']===251,'All records counted beyond list limit');
overviewCheck($all['ageing']['31–60']===10000&&$all['ageing']['90+']===36300,'Ageing uses calendar days past due date');
overviewCheck($all['unbilled_net_cents']===70000&&$all['contracts_complete']===true,'Draft not subtracted from remaining contract work');
overviewCheck($db->query('SELECT total_changes()')->fetchColumn()===$writes,'Overview performs no writes');
$project=Overview::read($db,'1',10,'2026-11-07');overviewCheck($project['outstanding_gross_cents']===58400&&$project['draft_count']===1,'Project scope excludes private and other project invoices');
foreach([['1',20],['3',null]] as [$operator,$scope]){try{Overview::read($db,$operator,$scope,'2026-11-07');throw new RuntimeException('Unauthorized totals');}catch(DomainException){}}
$db->exec("UPDATE office_project_terms SET status='invoiced' WHERE id=103;DELETE FROM office_finance_sales_context WHERE invoice_id=6");
$partial=Overview::read($db,'1',null,'2026-11-07');overviewCheck($partial['unbilled_net_cents']===null&&!$partial['contracts_complete'],'Unlinked historical terms do not become invented totals');
putenv('OFFICE_BASE_PATH=/office-test');$keys=array_keys(OfficeFinanceView::QUEUES);$data=['counts'=>array_fill_keys($keys,0),'amounts_inc_vat'=>array_fill_keys($keys,'0.00'),'queues'=>array_fill_keys($keys,[]),'generated_at'=>1,'sales_overview'=>$all];
$html=OfficeFinanceView::render($data,'dashboard');foreach(['Openstaande verkoopfacturen','€ 300,00','€ 947,00','€ 463,00','€ 700,00','Conceptfacturen','Naar verkoopfacturen','Brutomarge','Niet beschikbaar'] as $expected)overviewCheck(str_contains($html,$expected),'Missing overview evidence: '.$expected);
overviewCheck(!str_contains($html,'Geboekte verkoopfacturen uit BREBO nog niet aangesloten.'),'No stale sales placeholder');
putenv('OFFICE_BASE_PATH=/office');overviewCheck(!str_contains(OfficeFinanceView::render($data,'dashboard'),'Openstaande verkoopfacturen'),'Native overview never added to production');
$db->exec("UPDATE office_project_contracts SET status='draft' WHERE id=100");
$draftContract=Overview::read($db,'1',10,'2026-11-07');
overviewCheck($draftContract['unbilled_net_cents']===null && $draftContract['draft_contract_count']===1,'Draft contracts surface pending review without an apparent zero balance');

// Reproduce the displayed amounts with synthetic records. No VAT ratio or contract link is inferred.
putenv('OFFICE_BASE_PATH=/office-test');
$db->exec("DELETE FROM office_finance_sales_invoice WHERE operator_id=1;
  DELETE FROM office_finance_sales_context;
  DELETE FROM office_project_terms;
  CREATE TABLE office_projects(id INTEGER PRIMARY KEY,title TEXT);
  INSERT INTO office_projects VALUES(10,'Own'),(20,'Hidden');
  ALTER TABLE office_project_contracts ADD COLUMN contract_number TEXT;
  ALTER TABLE office_project_terms ADD COLUMN amount TEXT;
  ALTER TABLE office_project_terms ADD COLUMN percentage TEXT;
  ALTER TABLE office_project_terms ADD COLUMN term_number INTEGER;
  ALTER TABLE office_project_terms ADD COLUMN description TEXT;
  ALTER TABLE office_project_terms ADD COLUMN due_date TEXT;
  INSERT INTO office_project_contracts VALUES(300,10,'1000204.81','EUR','accepted','A'),
    (301,10,'8999.99','USD','active','USD'),(302,10,'8888.00','EUR','cancelled','X');
  INSERT INTO office_project_terms(id,contract_id,status,amount,due_date) VALUES
    (301,300,'paid','100.00',NULL),(302,300,'planned','7500.00',NULL),
    (303,300,'planned','250.00','2027-01-07'),(304,300,'cancelled','33.00',NULL),
    (305,200,'planned','81000.00',NULL),(306,100,'planned','123.00',NULL);
  INSERT INTO office_finance_sales_invoice VALUES
    (300,10,1,'2025-03-01','2025-03-18',10000,12100,12100,'sent','A-2025'),
    (301,10,1,'2026-12-28','2027-01-11',750000,907500,0,'draft',NULL);
  INSERT INTO office_finance_sales_context VALUES(300,300,301),(301,300,302)");
$day='2026-12-28';
$snapshot=Overview::read($db,'1',null,$day);
overviewCheck($snapshot['unbilled_net_cents']===100010481 && $snapshot['draft_count']===1
  && $snapshot['draft_gross_cents']===907500 && $snapshot['draft_net_cents']===750000
  && $snapshot['ytd_net_cents']===0 && $snapshot['outstanding_gross_cents']===0 && $snapshot['paid_gross_cents']===12100,
  'Paid prior-year invoice reduces its contract once. A concept is neither revenue nor a receivable');
overviewCheck($snapshot['contract_rows']===[['project_id'=>10,'contract_id'=>300,'amount'=>100020481,'issued'=>10000,
  'remaining'=>100010481,'draft'=>750000,'selectable'=>25000]],'No double counting of contracts, reserved terms, drafts or memberships');
$data['sales_overview']=$snapshot;
$html=OfficeFinanceView::render($data,'dashboard');
foreach (['Resterende contractwaarde','€ 1.000.104,81','€ 9.075,00','1 concept · incl. btw','€ 7.500,00 excl. btw',
  'Waarvan in concept','€ 250,00','terms=1&amp;project_id=10'] as $label) overviewCheck(str_contains($html,$label),'Missing contract breakdown '.$label);
overviewCheck(!str_contains($html,'project_id=20') && !str_contains($html,'<span>Te factureren</span>'),'Scope and label');
putenv('OFFICE_FINANCE_PRESENTATION_MODE=enabled');
overviewCheck(!str_contains(OfficeFinanceView::render($data,'dashboard'),'€ '),'Presentation mode masks the contract rows too');
putenv('OFFICE_FINANCE_PRESENTATION_MODE=disabled');
$db->exec("UPDATE office_finance_sales_context SET source_term_id=NULL,source_contract_id=NULL WHERE invoice_id=301;
  UPDATE office_finance_sales_invoice SET net_cents=907500 WHERE id=301");
$standalone=Overview::read($db,'1',10,$day);
overviewCheck($standalone['draft_net_cents']===907500 && $standalone['contract_rows'][0]['draft']===0
  && $standalone['contract_rows'][0]['selectable']===775000 && $standalone['unbilled_net_cents']===100010481,
  'Unlinked concept is independent. Same gross does not imply 21 percent VAT or a contract deduction');
$q=$db->prepare("INSERT INTO office_project_terms(id,contract_id,status,amount) VALUES(?,300,'planned','0.01')");
for ($i=401;$i<=701;$i++) $q->execute([$i]);
$service=new \Brebo\Office\Sales\OfficeSalesService($db,'1');
overviewCheck(count($service->termChoices(10))===300 && Overview::read($db,'1',10,$day)['contract_rows'][0]['selectable']===775301,
  'Dashboard includes all terms beyond the bounded editor list');
$db->exec("UPDATE office_project_contracts SET contract_amount='500.00' WHERE id=300");
$over=Overview::read($db,'1',10,$day);
overviewCheck($over['unbilled_net_cents']===40000 && $over['contract_rows'][0]['selectable']===null,'Schedule over contract is unavailable');
$db->exec("UPDATE office_project_contracts SET contract_amount='50.00' WHERE id=300");
overviewCheck(Overview::read($db,'1',10,$day)['unbilled_net_cents']===null,'Never clamp overbilling to apparent zero');
$db->exec("DROP TABLE office_project_terms");
$missing=Overview::read($db,'1',10,$day);
overviewCheck($missing['unbilled_net_cents']===null && $missing['draft_gross_cents']===907500,'Missing terms cannot erase sales or create a zero contract balance');
echo "OFFICE_FINANCE_SALES_OVERVIEW_OK\n";
