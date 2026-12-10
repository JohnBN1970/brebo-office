<?php
declare(strict_types=1);
require __DIR__.'/OfficeProjectContractServiceTest.php';
require_once dirname(__DIR__).'/src/Project/OfficeProjectFinanceControls.php';
use Brebo\Office\Project\OfficeProjectFinanceControls as Controls;
$db->exec("INSERT INTO office_module_permissions VALUES(1,'finance','draft_edit'),(2,'finance','draft_edit');
CREATE TABLE office_project_terms(id INTEGER PRIMARY KEY AUTOINCREMENT,contract_id INTEGER,term_number INTEGER,description TEXT,percentage TEXT,amount TEXT,status TEXT,due_date TEXT,created_at TEXT);
CREATE TABLE office_project_change_orders(id INTEGER PRIMARY KEY AUTOINCREMENT,contract_id INTEGER,change_number TEXT,description TEXT,change_type TEXT,amount TEXT,status TEXT,approved_at TEXT,created_at TEXT);");
$input=['action'=>'create_project_contract','contract_number'=>'FICTIEF-2','client_name'=>'Fictief','amount'=>'1.234,56'];
Controls::handle($db,'1',12,$input);
$contract=(int)$db->lastInsertId();
if ((string)$db->query("SELECT contract_amount FROM office_project_contracts WHERE id=$contract")->fetchColumn()!=='1234.56') throw new RuntimeException('Decimal amount lost');
$term=['action'=>'create_project_term','contract_id'=>$contract,'term_number'=>'1','description'=>'Fictief termijn','amount'=>'123,45'];
Controls::handle($db,'1',12,$term);
if ($db->query('SELECT amount FROM office_project_terms')->fetchColumn()!=='123.45') throw new RuntimeException('Term missing');
Controls::handle($db,'1',12,['action'=>'create_project_change','contract_id'=>$contract,'change_number'=>'FICTIEF-M1','description'=>'Meerwerk','change_type'=>'more','amount'=>'12,50']);
expectDenied(fn()=>Controls::handle($db,'2',12,$input),'Reader wrote contract');
expectDenied(fn()=>Controls::handle($db,'3',12,$input),'Missing Finance grant');
expectDenied(fn()=>Controls::handle($db,'1',99,$term),'Cross-project contract accepted');
try {Controls::handle($db,'1',12,array_replace($input,['amount'=>'1,234']));throw new LogicException('Precision accepted');} catch (InvalidArgumentException $expected) {}
if (Controls::render($db,'2',12,'csrf')!=='') throw new RuntimeException('Reader controls exposed');
$html=Controls::render($db,'1',12,'<token>');
if (!str_contains($html,'value="&lt;token&gt;"') || !str_contains($html,'create_project_term')) throw new RuntimeException('Forms or CSRF missing');
echo "OfficeProjectFinanceControlsTest OK\n";

require_once dirname(__DIR__).'/src/Project/OfficeProjectSalesView.php';
use Brebo\Office\Project\OfficeProjectSalesView as SalesView;
$fragments=Controls::formFragments($db,'1',12,'<token>');
if(count($fragments)!==3 || Controls::formFragments($db,'2',12,'csrf')!==[] || Controls::formFragments($db,'1',12,'')!==[]) throw new RuntimeException('Compact form permissions mismatch');
$entry=['contract'=>['id'=>1,'contract_number'=>'C-<test>','client_name'=>'<client>','status'=>'draft'],'value'=>['original'=>'25000.00','current'=>'25500.00','approved_more'=>'750.00','approved_less'=>'250.00'],'planned_terms_total'=>'26000.00','term_schedule_exceeded'=>true,'terms'=>[['term_number'=>1,'description'=>'<term>','amount'=>'26000.00','status'=>'planned']],'changes'=>[['change_number'=>'M-1','description'=>'<change>','change_type'=>'more','amount'=>'750.00','status'=>'approved']]];
$sales=SalesView::render([$entry],$fragments,'<p role="alert">Broncontrole</p>','<p>Geen verkoopfacturen gevonden.</p>','');
foreach(['25.000,00','25.500,00','750,00','250,00','26.000,00','&lt;test&gt;','&lt;client&gt;','&lt;term&gt;','&lt;change&gt;','Broncontrole','overschrijden','create_project_contract','create_project_term','create_project_change','&lt;token&gt;'] as $needle) if(!str_contains($sales,$needle)) throw new RuntimeException('Compact sales missing '.$needle);
if(substr_count($sales,'class="project-sales-metric')!==6 || substr_count($sales,'class="project-sales-row"')!==4 || str_contains($sales,'<client>')) throw new RuntimeException('Compact sales layout or escaping mismatch');
$readOnly=SalesView::render([$entry,$entry],[],'','','');
if(str_contains($readOnly,'<form') || substr_count($readOnly,'class="project-sales-contract"')!==2 || !str_contains($readOnly,'2 termijnen')) throw new RuntimeException('Multi-contract/read-only mismatch');
$empty=SalesView::render([],[],'','','');
if(str_contains($empty,'class="project-sales-metric') || !str_contains($empty,'nog geen contracten')) throw new RuntimeException('Empty contracts falsely reported as zero');
echo "PROJECT_SALES_COMPACT_VIEW_PASS\n";
