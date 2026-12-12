<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Inzet/OnSitePresenceIntervalProjector.php';
require_once __DIR__.'/../src/Inzet/OnSitePresenceReviewRepository.php';
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_operator_accounts (id TEXT,active INTEGER)');
$db->exec('CREATE TABLE office_project_memberships (operator_id TEXT,project_id INTEGER,permission TEXT)');
$db->exec('CREATE TABLE office_onsite_event_inbox (event_id TEXT,person_id INTEGER,project_id TEXT,zone_id TEXT,event_kind TEXT,occurred_at_utc TEXT)');
$db->exec("INSERT INTO office_operator_accounts VALUES ('leader',1),('reader',1)");
$db->exec("INSERT INTO office_project_memberships VALUES ('leader',7,'manage'),('reader',7,'read')");
$q=$db->prepare('INSERT INTO office_onsite_event_inbox VALUES (?,?,?,?,?,?)');
foreach ([
    ['sun-in',1,'7','z','in','2026-11-15T07:00:00Z'],
    ['sun-out',1,'7','z','out','2026-11-15T15:00:00Z'],
    ['cutoff-in',2,'7','z','in','2026-11-15T23:00:00Z'],
    ['cutoff-out',2,'7','z','out','2026-11-16T01:00:00Z'],
    ['sql-in',3,'7','z','in','2026-11-15 08:00:00'],
    ['sql-out',3,'7','z','out','2026-11-15 09:00:00'],
] as $row) $q->execute($row);
$reader=new \Brebo\Office\Inzet\OnSitePresenceReviewRepository($db);
$week=$reader->forManagerWeek('leader','7','2026-11-15 23:00:00');
if (count($week['intervals'])!==2 || array_sum(array_column($week['intervals'],'elapsed_seconds'))!==32400
    || $week['active']!==[]) throw new RuntimeException('ISO UTC Sunday events omitted or boundary events leaked');
$denied=$reader->forManagerWeek('reader','7','2026-11-15 23:00:00');
if ($denied['intervals']!==[]) throw new RuntimeException('Read-only member accessed manager presence');
echo "ONSITE_ISO_UTC_WEEK_BOUNDARY=PASS\n";

require_once __DIR__.'/../src/Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/../src/Inzet/OfficeInzetHoursOverview.php';
$db->exec('CREATE TABLE office_projects (id INTEGER PRIMARY KEY)');
$db->exec('INSERT INTO office_projects VALUES (7)');
$db->exec("ATTACH DATABASE ':memory:' AS information_schema");
$db->exec('CREATE TABLE information_schema.tables (table_schema TEXT, table_name TEXT)');
$db->exec("INSERT INTO information_schema.tables VALUES ('office','office_onsite_event_inbox')");
$db->sqliteCreateFunction('DATABASE', static fn(): string => 'office');
$overview = new \Brebo\Office\Inzet\OfficeInzetHoursOverview($db);
foreach (['reader', 'leader'] as $account) {
    $result = $overview->forProject($account, 7);
    if (!$result['available'] || count($result['sessions']) !== 3) {
        throw new RuntimeException('Authorized Office account lost registered OnSite sessions');
    }
}
$db->exec("INSERT INTO office_operator_accounts VALUES ('01',1),('1',1)");
$db->exec("INSERT INTO office_project_memberships VALUES ('01',7,'read')");
if (count($overview->forProject('01', 7)['sessions']) !== 3) {
    throw new RuntimeException('Leading zero lost from Office identity');
}
try {
    $overview->forProject('1', 7);
    throw new RuntimeException('OnSite evidence leaked to a different account');
} catch (DomainException $expected) {
}
echo "ONSITE_INZET_OPERATOR_IDENTITY=PASS\n";

require_once __DIR__.'/../src/Inzet/OfficeInzetWeekSnapshot.php';
$db->exec('CREATE TABLE office_inzet_people(id INTEGER PRIMARY KEY,display_name TEXT,personnel_number TEXT,active INTEGER)');
$db->exec('CREATE TABLE office_inzet_project_team(project_id INTEGER,person_id INTEGER)');
$db->exec('CREATE TABLE office_inzet_availability(person_id INTEGER,starts_at TEXT,ends_at TEXT,availability_kind TEXT)');
$db->exec('CREATE TABLE office_onsite_hours_decisions(person_id INTEGER,project_id INTEGER,work_date TEXT,reviewed_seconds INTEGER,status TEXT)');
$db->exec("INSERT INTO office_inzet_people VALUES (1,'Tester','T1',1),(3,'Test zonder dienst','T3',1),(99,'Niet toegankelijk','T99',1)");
$db->exec("INSERT INTO office_inzet_project_team VALUES (7,1),(7,3),(8,99)");
$db->exec("INSERT INTO office_inzet_availability VALUES (1,'2026-11-12 23:00:00','2026-11-13 23:00:00','leave'),(99,'2026-11-12 23:00:00','2026-11-13 23:00:00','leave')");
$db->exec("INSERT INTO office_onsite_hours_decisions VALUES (3,7,'2026-11-15',1800,'approved'),(99,8,'2026-11-15',3600,'approved'),(1,7,'2026-11-15',3600,'rejected')");
putenv('OFFICE_ONSITE_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_TEST_INZET_ONSITE_WEEK_ACTUALS_ENABLED=enabled');
putenv('OFFICE_TEST_INZET_CLOSED_HOLIDAYS=');
$week=\Brebo\Office\Inzet\OfficeInzetWeekSnapshot::read($db,'reader',[['id'=>7]],2026,46,[]);
if($week['registered']!==[1=>['2026-11-15'=>480],3=>['2026-11-15'=>60]]
  ||$week['approved']!==[3=>['2026-11-15'=>30]]
  ||isset($week['names'][99])||isset($week['availability'][99])||!isset($week['availability'][1]))throw new RuntimeException('Real snapshot sources not scoped/paired correctly: '.json_encode($week));
putenv('OFFICE_TEST_INZET_ONSITE_WEEK_ACTUALS_ENABLED=disabled');
$disabled=\Brebo\Office\Inzet\OfficeInzetWeekSnapshot::read($db,'reader',[['id'=>7]],2026,46,[]);
if($disabled['approved']!==null||$disabled['registered']!==$week['registered'])throw new RuntimeException('Registration and approval gates are not independent');
echo "ONSITE_INZET_WEEK_SOURCE_WIRING_PASS\n";

require_once __DIR__.'/../src/Inzet/PausePolicy.php';
$policy=\Brebo\Office\Inzet\PausePolicy::class;
if($policy::netSecondsAfterBreak(9*3600,60)!==8*3600||$policy::netSecondsAfterBreak(9*3600+15,60)!==8*3600+15)throw new RuntimeException('Break deduction did not preserve verified gross seconds');
try {$policy::netSecondsAfterBreak(3600,60);throw new RuntimeException('Zero net approval accepted');}catch(DomainException $expected){}
putenv('OFFICE_TEST_INZET_CLOSED_HOLIDAYS=invalid');
$invalidCalendar=\Brebo\Office\Inzet\OfficeInzetWeekSnapshot::read($db,'reader',[['id'=>7]],2026,46,[]);
if($invalidCalendar['closed_holidays']!==null)throw new RuntimeException('Invalid calendar became an empty verified policy');
echo "ONSITE_MANUAL_BREAK_AND_CALENDAR_PASS\n";

require_once __DIR__.'/../src/Inzet/OfficeInzetLiveClock.php';
$clock=\Brebo\Office\Inzet\OfficeInzetLiveClock::class;
$tz=new DateTimeZone('UTC');
$q->execute(['live-in',3,'7','z','in','2026-11-17T06:00:00Z']);
$t1=$clock::read($db,'reader',[['id'=>7,'title'=>'Testproject']],new DateTimeImmutable('2026-11-17 10:00:00',$tz));
$t2=$clock::read($db,'reader',[['id'=>7,'title'=>'Testproject']],new DateTimeImmutable('2026-11-17 10:00:20',$tz));
if(count($t1['rows'])!==1||$t1['rows'][0]['status']!=='active'||$t1['rows'][0]['session_seconds']!==14400
  ||$t2['rows'][0]['session_seconds']!==14420||$t1['breaks_available']!==false
  ||$t1['rows'][0]['active_pause_seconds']!==900||$t2['rows'][0]['active_pause_seconds']!==900)throw new RuntimeException('Live presence does not advance independently of approvals');
$q->execute(['live-out',3,'7','z','out','2026-11-17T10:01:00Z']);
$t3=$clock::read($db,'reader',[['id'=>7,'title'=>'Testproject']],new DateTimeImmutable('2026-11-17 10:02:00',$tz));
if($t3['rows'][0]['status']!=='closed'||$t3['rows'][0]['closed_seconds']!==14460||$t3['rows'][0]['session_seconds']!==0)throw new RuntimeException('Live clock did not stop at recorded departure');
try {$clock::read($db,'1',[['id'=>7]],new DateTimeImmutable('2026-11-17 10:02:00',$tz));throw new RuntimeException('Live clock leaked outside ACL');}
catch(DomainException $expected){}
$q->execute(['stale-in',1,'7','z','in','2026-11-16T05:00:00Z']);
$stale=$clock::read($db,'reader',[['id'=>7]],new DateTimeImmutable('2026-11-17 10:02:00',$tz));
$staleByPerson=array_column($stale['rows'],null,'person_id');
if($staleByPerson[1]['status']!=='review'||$staleByPerson[1]['session_seconds']!==0)throw new RuntimeException('Stale open evidence was counted as labour');
$markup=$clock::render('fixtureNonce',7);
if(!str_contains($markup,'live_project=7')||!str_contains($markup,'nonce="fixtureNonce"')||!str_contains($markup,'Netto uren zijn voorlopig.'))throw new RuntimeException('Live view scope/nonce/provisional label missing');
$summaryStart=strpos($markup,'<table class="inzet-live-summary">');
$detailsStart=strpos($markup,'<details class="inzet-live-details">');
if($summaryStart===false||$detailsStart===false||$summaryStart>=$detailsStart||str_contains($markup,'<details open'))throw new RuntimeException('Live summary must precede collapsed details');
$compact=substr($markup,$summaryStart,$detailsStart-$summaryStart);
if(substr_count($compact,'<th ')!==2||!str_contains($compact,'>Project</th>')||!str_contains($compact,'>Netto uren</th>')||str_contains($compact,'Medewerker'))throw new RuntimeException('Compact live view must show only project and net hours');
foreach(['data-clock-summary','data-clock-rows','data-clock-updated','inzet-live-status-text','stale?\'neutral\'','\'orange\'','\'green\'','\'red\'','summary.replaceChildren(compact)','summary.replaceChildren();','setInterval(poll,15000)'] as $contract)if(!str_contains($markup,$contract))throw new RuntimeException('Live clock presentation contract missing: '.$contract);
if(!str_contains($markup,'09:30–09:45')||!str_contains($markup,'Netto vandaag')||!str_contains($markup,'Aanwezig sinds'))throw new RuntimeException('Live details lost original information');
echo "ONSITE_LIVE_CLOCK_PASS\n";

require_once __DIR__.'/../src/Inzet/OfficeInzetStandardTime.php';
$standard=\Brebo\Office\Inzet\OfficeInzetStandardTime::class;
$localZone=new DateTimeZone('Europe/Brussels');
$ts=static fn(string $s)=>(new DateTimeImmutable($s,$localZone))->getTimestamp();
$begin=$ts('2026-11-18 06:55:00');$finish=$ts('2026-11-18 16:12:00');
$measurement=$standard::measure($begin,$finish);
if($measurement['gross_seconds']!==33420||$measurement['pause_seconds']!==3600||$measurement['net_seconds']!==29820
 ||$standard::standardApproval($begin,$finish,0)!==28800)throw new RuntimeException('Normday or original net hours incorrect');
if($standard::measure($ts('2026-11-18 09:40:00'),$ts('2026-11-18 10:00:00'))['net_seconds']!==900
 ||$standard::standardApproval($begin,$finish,21600)!==7200)throw new RuntimeException('Partial break or shared day allocation incorrect');
if($standard::measure($ts('2026-11-18 09:30:00'),$ts('2026-11-18 09:31:00'))['net_seconds']!==0)throw new RuntimeException('Net clock should stop during standard break');
try {$standard::standardApproval($begin,$finish,28800);throw new RuntimeException('A second full day was accepted');}catch(DomainException $expected){}
try {$standard::standardApproval($ts('2026-11-18 23:00:00'),$ts('2026-11-19 01:00:00'),0);throw new RuntimeException('Overnight allocation was assumed');}catch(DomainException $expected){}
echo "ONSITE_STANDARD_DAY_AND_ORIGINAL_NET_PASS\n";

require_once __DIR__.'/../src/Inzet/OfficeInzetActualTime.php';
$actual=\Brebo\Office\Inzet\OfficeInzetActualTime::class;
$db->exec('ALTER TABLE office_onsite_hours_decisions ADD COLUMN in_event_id TEXT');
$db->exec('ALTER TABLE office_onsite_hours_decisions ADD COLUMN out_event_id TEXT');
$db->exec("UPDATE office_onsite_hours_decisions SET in_event_id='sql-in',out_event_id='sql-out' WHERE person_id=3 AND work_date='2026-11-15' AND status='approved'");
$q->execute(['norm-in',3,'7','z','in','2026-11-18T05:55:00Z']);
$q->execute(['norm-out',3,'7','z','out','2026-11-18T15:12:00Z']);
$db->exec("INSERT INTO office_onsite_hours_decisions(person_id,project_id,work_date,reviewed_seconds,status,in_event_id,out_event_id) VALUES(3,7,'2026-11-18',28800,'approved','norm-in','norm-out')");
$result=$actual::forProject($db,'reader',7,'2026-11-18');
if($result['gross_seconds']!==37020||$result['pause_seconds']!==4500||$result['net_seconds']!==32520
 ||$result['approved_seconds']!==30600||$result['variance_seconds']!==1920||$result['entries']!==2)throw new RuntimeException('Nacalculatie used rounded or unauthorized hours');
try {$actual::forProject($db,'1',7,'2026-11-18');throw new RuntimeException('Nacalculatie escaped project ACL');}catch(DomainException $expected){}
$q->execute(['ambiguous-in',3,'7','z','in','2026-11-19T06:00:00Z']);
$q->execute(['ambiguous-second-in',3,'7','z','in','2026-11-19T07:00:00Z']);
$q->execute(['ambiguous-out',3,'7','z','out','2026-11-19T14:00:00Z']);
$ambiguousClock=$clock::read($db,'reader',[['id'=>7,'title'=>'Testproject']],new DateTimeImmutable('2026-11-19 15:00:00',$tz));
$ambiguousRows=array_column($ambiguousClock['rows'],null,'person_id');
if($ambiguousRows[3]['status']!=='review'||$ambiguousRows[3]['closed_seconds']!==0)throw new RuntimeException('Disputed closed session silently became complete');
echo "ONSITE_ACTUAL_VS_NORM_AND_AMBIGUITY_PASS\n";
