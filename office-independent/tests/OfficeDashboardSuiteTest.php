<?php
declare(strict_types=1);
foreach(['OfficePersonalDashboard','OfficeDashboardPreferences','OfficeDashboardCatalog','OfficeDashboardKpis'] as $c)require_once __DIR__.'/../src/Dashboard/'.$c.'.php';
require_once __DIR__.'/../src/Intake/OfficeTheme.php';
use Brebo\Office\Dashboard\OfficeDashboardCatalog as Catalog;
use Brebo\Office\Dashboard\OfficeDashboardPreferences as Preferences;
use Brebo\Office\Dashboard\OfficeDashboardKpis;
use Brebo\Office\Intake\OfficeTheme;
function checkSuite(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
checkSuite(Catalog::format('budget',null)==='Niet beschikbaar','Unknown budget became zero');
checkSuite(Catalog::format('budget',0)==='€ 0,00','Known zero lost');
checkSuite(Catalog::format('budget',-12345)==='-€ 123,45','Negative currency');
checkSuite(Catalog::format('approved',5400)==='1,50 uur','Seconds conversion');
checkSuite(array_keys(Catalog::visible(['projects'=>1,'budget'=>2,'debtors'=>3,'approved'=>4,'forged'=>5],true))===['projects'],'Monitor leaked private widget');
$boards=Preferences::normalizeBoards(['main'=>['name'=>'Test','columns'=>99,'widgets'=>['debtors','projects','projects']]],['projects']);
checkSuite($boards['main']['widgets']===['projects']&&$boards['main']['columns']===3,'Untrusted layout grants access');
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('SHA2',static fn($s,$bits)=>hash('sha256',$s),2);
$db->exec("CREATE TABLE office_dashboard_preferences(operator_id INTEGER PRIMARY KEY,layout_json TEXT); CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER); CREATE TABLE office_projects(id INTEGER PRIMARY KEY,title TEXT,status TEXT); CREATE TABLE office_project_memberships(operator_id INTEGER,project_id INTEGER,permission TEXT); INSERT INTO office_operator_accounts VALUES(17,1),(18,1); INSERT INTO office_projects VALUES(1,'Hidden name','active'),(2,'Other person','active'); INSERT INTO office_project_memberships VALUES(17,1,'read'),(18,2,'read');");
$p=new Preferences($db);$state=$p->boards('17',['projects']);
$p->saveBoard('17','main',['name'=>'My view','widgets'=>['projects'],'columns'=>2],['projects'],$state['revision']);
checkSuite($p->boards('17',['projects'])['boards']['main']['columns']===2,'Saved layout missing');
checkSuite($p->boards('18',['projects'])['boards']['main']['name']!=='My view','Other user layout leak');
try{$p->saveBoard('17','main',['widgets'=>['projects']],['projects'],$state['revision']);throw new RuntimeException('Stale write accepted');}catch(DomainException){}
$current=$p->boards('17',['projects']);$p->saveBoard('17','second',['name'=>'Second','widgets'=>['projects']],['projects'],$current['revision']);
checkSuite(count($p->boards('17',['projects'])['boards'])===2,'Multiple dashboards missing');
checkSuite($p->boards('17',[])['boards']['main']['widgets']===[],'Revoked widget retained');
$suite=(new OfficeDashboardKpis($db))->suite('17');
checkSuite($suite['widgets']['projects']['value']===1,'Portfolio scope');
checkSuite(count($suite['projects'])===1&&$suite['projects'][0]['id']===1,'Project leak');
checkSuite(!$suite['finance']&&!isset($suite['widgets']['debtors']),'Missing finance ACL grants access');
checkSuite($suite['widgets']['planned']['value']===null,'Missing planning became zero');
$db->exec('DELETE FROM office_project_memberships WHERE operator_id=17');
checkSuite((new OfficeDashboardKpis($db))->suite('17')['widgets']['projects']['value']===0,'Live revocation');
$policy=OfficeTheme::policy("default-src 'none'; script-src 'none'; script-src-elem 'none'; form-action 'self'");
checkSuite(str_contains($policy,"form-action 'self'")&&!str_contains($policy,"script-src 'none'")&&!str_contains($policy,"script-src 'unsafe-inline'"),'Theme CSP widened');
checkSuite(substr_count(OfficeTheme::controls(),'aria-pressed="false"')===3,'Three theme controls required');
// Portfolio KPI: the five exact locked cost categories, partial coverage and no implied forecast.
require_once __DIR__.'/../src/Dashboard/OfficeMainKpiView.php';
use Brebo\Office\Dashboard\OfficePortfolioFinance;
use Brebo\Office\Dashboard\OfficeMainKpiView;
use Brebo\Office\Dashboard\OfficeLabourWeeks;
$lines=[];
foreach(array_keys(OfficePortfolioFinance::CATEGORIES) as $key)$lines[]=['cost_type'=>$key,'baseline_cents'=>20000];
$allocation=OfficePortfolioFinance::distribution([['currency'=>'EUR','vat_basis'=>'excluding','lines'=>$lines],null]);
checkSuite($allocation['cents']===100000&&$allocation['covered']===1&&$allocation['projects']===2,'Exact portfolio MAMOS coverage');
$pie=OfficeMainKpiView::allocation($allocation);
checkSuite(str_contains($pie,'€ 1.000,00')&&substr_count($pie,'<td>20,0%</td>')===5&&str_contains($pie,'deelportefeuille'),'Pie missing amounts, percentage or partial indicator');
checkSuite(OfficePortfolioFinance::distribution([null])['cents']===null,'Unknown baseline treated as zero');
checkSuite(OfficePortfolioFinance::read($db,'17')===null,'Finance ACL must gate portfolio');
try{OfficePortfolioFinance::distribution([['currency'=>'EUR','vat_basis'=>'excluding','lines'=>[['cost_type'=>'unmapped','baseline_cents'=>100]]]]);throw new RuntimeException('Unexpected MAMOS type silently accepted');}catch(DomainException){}
putenv('OFFICE_BASE_PATH=/office-test');
$tz=new DateTimeZone('Europe/Brussels');
$monday=new DateTimeImmutable('2026-12-14 00:00:00',$tz);
$now=new DateTimeImmutable('2026-12-17 12:00:00',$tz);
$session=['project_id'=>1,'person_id'=>101,'in_event_id'=>'arrival-1','out_event_id'=>'departure-1',
    'started_at'=>'2026-12-14 06:00:00','ended_at'=>'2026-12-14 07:00:00','duration_seconds'=>3600];
$open=['person_id'=>102,'project_id'=>1,'arrival_event_id'=>'arrival-2','entered_at'=>'2026-12-17 07:00:00'];
$evidence=[1=>['available'=>true,'active'=>[$open],'sessions'=>[$session],'exceptions'=>[]]];
$clock=OfficeLabourWeeks::clock($evidence,$monday,$now,[]);
checkSuite($clock['actual']===3600&&$clock['incomplete']===1&&$clock['active']===1&&$clock['anomalies']===0&&$clock['pending']===1,'Open shift must be separate, not invented or flagged as invalid');
$evidence[1]['active'][0]['entered_at']='2026-12-16 07:00:00';
$clock=OfficeLabourWeeks::clock($evidence,$monday,$now,[]);
checkSuite($clock['anomalies']>0&&$clock['actual']===3600,'Missing previous clock-out must be an alert and partial total');
// A long closed interval can have no raw source exceptions, yet the clock must flag it.
$long=$session;
$long['ended_at']='2026-12-15 12:00:00';
$long['duration_seconds']=108000;
$longEvidence=[1=>['available'=>true,'active'=>[],'sessions'=>[$long],'exceptions'=>[]]];
$longClock=OfficeLabourWeeks::clock($longEvidence,$monday,$now);
checkSuite($longClock['anomalies']>0&&$longClock['actual']===null,'Long closed clock session must not appear as zero signals or reliable hours');
$w=['monday'=>$monday,'year'=>2026,'week'=>51,'planned'=>28800,'actual'=>3600,'approved'=>null,
    'incomplete'=>1,'active'=>0,'anomalies'=>2,'pending'=>1,'rejected'=>0,'written'=>null,'ftd_mismatch'=>1,'ftd_review'=>false,'ongoing'=>true];
$old=$w;$old['monday']=$monday->modify('-7 days');$old['week']=50;$old['ongoing']=false;
$chart=OfficeMainKpiView::labour([$old,$w]);
checkSuite(str_contains($chart,'office-main-week-chart')&&str_contains($chart,'week=2026-W51')&&str_contains($chart,'week=2026-W50'),'Chart must route to the selected full ISO week');
checkSuite(str_contains($chart,'Uren vragen aandacht')&&str_contains($chart,'tab=planning&amp;year=2026&amp;week=51')&&str_contains($chart,'Deelstand'),'Clock and FTD signals, distinct week routes and partial status');
checkSuite(str_contains(OfficeMainKpiView::labour([$w],5,false),'id=5&amp;tab=arbeid-inzet&amp;year=2026&amp;week=51'),'Project labour must route to the same week');
echo "OFFICE_DASHBOARD_SUITE_PASS\n";
