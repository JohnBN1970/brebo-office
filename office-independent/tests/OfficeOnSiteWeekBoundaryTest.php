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
foreach(['data-clock-summary','data-clock-rows','data-clock-updated','inzet-live-status-text','stale?\'neutral\'','\'orange\'','\'green\'','\'red\'','summary.replaceChildren(compact)','summary.replaceChildren();','setInterval(poll,15000)','data-clock-day-bars','dayTotals','day_overlap','seconds>28800','inzet-actual-over','data-onsite-day-person'] as $contract)if(!str_contains($markup,$contract))throw new RuntimeException('Live clock presentation contract missing: '.$contract);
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

 // Isolated fixture: the live display is bounded, the original IN/OUT evidence is not.
$db->exec('DELETE FROM office_onsite_event_inbox');
putenv('OFFICE_ONSITE_LIVE_START');
putenv('OFFICE_ONSITE_LIVE_END');
$q->execute(['window-in',3,'7','z','in','2026-11-20T04:30:00Z']);
$at=static function(string $time)use($clock,$db,$localZone):array {
    return $clock::read($db,'reader',[['id'=>7,'title'=>'Testproject']],new DateTimeImmutable($time,$localZone));
};
$early=$at('2026-11-20 05:59:50');
$before=$early['rows'][0];
if($before['status']!=='waiting'||$before['active_today_seconds']!==0
  ||$before['tick_from']!==$ts('2026-11-20 06:00:00')||$before['tick_until']!==$ts('2026-11-20 18:00:00'))
    throw new RuntimeException('Live time before opening or interpolation bounds incorrect');
$opening=$at('2026-11-20 06:00:00')['rows'][0];
$morning=$at('2026-11-20 07:00:00')['rows'][0];
if($opening['status']!=='active'||$opening['active_today_seconds']!==0
  ||$morning['active_today_seconds']!==3600||$morning['session_seconds']!==3600)
    throw new RuntimeException('Early presence did not start counting at configured opening');
$last=$at('2026-11-20 17:59:50')['rows'][0];
$closing=$at('2026-11-20 18:00:00')['rows'][0];
$evening=$at('2026-11-20 23:00:00')['rows'][0];
if($last['status']!=='active'||$last['tick_until']!==$ts('2026-11-20 18:00:00')
  ||$closing['status']!=='capped'||$evening!==$closing
  ||$closing['active_today_seconds']!==43200||$closing['active_pause_seconds']!==3600)
    throw new RuntimeException('Missing OUT did not freeze at the closing boundary');
$next=$at('2026-11-21 06:30:00')['rows'][0];
if($next['status']!=='review'||$next['active_today_seconds']!==0||$next['session_seconds']!==0)
    throw new RuntimeException('Previous-day IN restarted a live clock');
if((int)$db->query('SELECT COUNT(*) FROM office_onsite_event_inbox')->fetchColumn()!==1)
    throw new RuntimeException('Live projection fabricated OUT evidence');
$q->execute(['window-out',3,'7','z','out','2026-11-20T18:00:00Z']);
$closed=$at('2026-11-20 20:00:00')['rows'][0];
if($closed['status']!=='closed'||!$closed['outside_window']||$closed['closed_seconds']!==43200
  ||$closed['closed_pause_seconds']!==3600)
    throw new RuntimeException('Late OUT lost capped total or outside-window indication');
$raw=$overview->forProject('reader',7)['sessions'][0];
if($raw['duration_seconds']!==48600)
    throw new RuntimeException('Actual duration was silently truncated');
$q->execute(['late-in',3,'7','z','in','2026-11-21T17:30:00Z']);
$late=$at('2026-11-21 19:00:00')['rows'][0];
if($late['status']!=='capped'||$late['active_today_seconds']!==0)
    throw new RuntimeException('IN after closing produced hours');
$q->execute(['late-out',3,'7','z','out','2026-11-21T18:30:00Z']);
$q->execute(['normal-in',3,'7','z','in','2026-11-22T06:15:00Z']);
$q->execute(['normal-out',3,'7','z','out','2026-11-22T15:00:00Z']);
$normal=$at('2026-11-22 16:01:00')['rows'][0];
if($normal['status']!=='closed'||$normal['closed_seconds']!==31500||$normal['outside_window'])
    throw new RuntimeException('Normal actual OUT no longer stops the clock');
putenv('OFFICE_ONSITE_LIVE_START=07:30');
putenv('OFFICE_ONSITE_LIVE_END=16:30');
$custom=$at('2026-11-22 17:00:00');
if($custom['rows'][0]['closed_seconds']!==30600||$custom['day_window']['start_label']!=='07:30'||$custom['day_window']['end_label']!=='16:30')
    throw new RuntimeException('Configured window did not replace defaults');
putenv('OFFICE_ONSITE_LIVE_END=07:00');
try {$at('2026-11-22 17:00:00');throw new RuntimeException('Reversed live window accepted');}catch(DomainException $expected){}
putenv('OFFICE_ONSITE_LIVE_START=6:00');
try {$at('2026-11-22 17:00:00');throw new RuntimeException('Invalid live time accepted');}catch(DomainException $expected){}
putenv('OFFICE_ONSITE_LIVE_START');
putenv('OFFICE_ONSITE_LIVE_END');
foreach(['2026-03-29','2026-10-25'] as $date) {
    $bounds=$clock::dayWindow(new DateTimeImmutable($date.' 12:00:00',$localZone));
    if($bounds['start']!==$ts($date.' 06:00:00')||$bounds['end']!==$ts($date.' 18:00:00')
      ||$bounds['end']-$bounds['start']!==43200)throw new RuntimeException('Local DST boundary incorrect');
}
if(!str_contains($markup,'row.tick_from')||!str_contains($markup,'Math.min(estimate,row.tick_until)')
  ||!str_contains($markup,'Automatisch gestopt')||!str_contains($markup,'Wacht op starttijd'))
    throw new RuntimeException('Browser interpolation/stop labels missing');
echo "ONSITE_DAILY_CLOCK_WINDOW_PASS\n";

 // Existing native clock fixture: overtime changes the projection only.
$db->exec('DELETE FROM office_onsite_event_inbox');
putenv('OFFICE_ONSITE_LIVE_START');putenv('OFFICE_ONSITE_LIVE_END');
$q->execute(['overtime-in',3,'7','z','in','2026-11-20T06:00:00Z']);
$overAt=new DateTimeImmutable('2026-11-20 21:00:00',$localZone);
$plain=$clock::read($db,'reader',[['id'=>7]],$overAt)['rows'][0];
$grant=$clock::read($db,'reader',[['id'=>7]],$overAt,['7:3'=>[['scope'=>'team','end'=>'20:00']]])['rows'][0];
$override=$clock::read($db,'reader',[['id'=>7]],$overAt,['7:3'=>[['scope'=>'team','end'=>'20:00'],['scope'=>'individual','end'=>'19:00']]])['rows'][0];
if($plain['session_seconds']!==39600||$grant['session_seconds']!==46800||$override['session_seconds']!==43200
 ||$grant['status']!=='capped'||$grant['overtime']!==true||$grant['active_pause_seconds']!==3600
 ||$override['tick_until']!==$ts('2026-11-20 19:00:00'))throw new RuntimeException('Overtime clock limit or pause calculation incorrect');
$q->execute(['overtime-out',3,'7','z','out','2026-11-20T19:00:00Z']);
$closed=$clock::read($db,'reader',[['id'=>7]],$overAt,['7:3'=>[['scope'=>'team','end'=>'19:00']]])['rows'][0];
if($closed['status']!=='closed'||$closed['closed_seconds']!==43200||$closed['outside_window']!==true
 ||(int)$db->query('SELECT COUNT(*) FROM office_onsite_event_inbox')->fetchColumn()!==2)throw new RuntimeException('Overtime projection changed original late OUT evidence');
echo "ONSITE_OVERTIME_CLOCK_PROJECTION_PASS\n";

require __DIR__.'/OfficeInzetOvertimeGrantsValidationTest.php';
require __DIR__.'/OfficeInzetOvertimeWindowTest.php';

require_once __DIR__.'/../src/Inzet/OfficeInzetWeekCalendar.php';
$calendar = \Brebo\Office\Inzet\OfficeInzetWeekCalendar::class;
$monday = new DateTimeImmutable('2026-11-16 00:00:00',new DateTimeZone('Europe/Amsterdam'));
$records = [
    ['person_id'=>1,'project_id'=>7,'started_at'=>'2026-11-15T22:00:00Z','ended_at'=>'2026-11-16T01:00:00Z'],
    ['person_id'=>2,'project_id'=>7,'started_at'=>'2026-11-18T07:00:00Z','ended_at'=>'2026-11-18T16:00:00Z'],
    ['person_id'=>3,'project_id'=>7,'started_at'=>'2026-11-13T07:00:00Z','ended_at'=>'2026-11-13T15:00:00Z'],
    ['person_id'=>4,'project_id'=>7,'started_at'=>'2026-11-18T07:00:00Z','ended_at'=>null],
];
$registrations = $calendar::registrations($records,$monday);
if (count($registrations)!==2 || $registrations[0]['person_id']!==2 || $registrations[1]['seconds']!==7200) throw new RuntimeException('Tracker week boundaries or ordering incorrect');
$trackerMarkup = $calendar::renderRegistrations($records,$monday,static fn($v)=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),[7=>'<Test>']);
if (!str_contains($trackerMarkup,'&lt;Test&gt;') || str_contains($trackerMarkup,'<Test>') || !str_contains($trackerMarkup,'16-11-2026 02:00:00 +01:00') || !str_contains($trackerMarkup,'Bruto deze week') || str_contains($trackerMarkup,'Medewerker #3')) throw new RuntimeException('Tracker details incorrect');
echo "ONSITE_TRACKER_REGISTRATIONS_PASS\n";

require_once __DIR__.'/../src/Inzet/OfficeManualHoursPolicy.php';
require_once __DIR__.'/../src/Inzet/OfficeManualHoursForm.php';
$policy = \Brebo\Office\Inzet\OfficeManualHoursPolicy::class;
$worked = $policy::calculate(0,36000,60);
if ($worked !== ['gross_seconds'=>36000,'pause_seconds'=>3600,'net_seconds'=>32400,'regular_seconds'=>28800,'overtime_seconds'=>3600]) throw new RuntimeException('Manual hours regular and overtime split incorrect');
$second = $policy::calculate(0,7200,0,25200);
if ($second['regular_seconds']!==3600 || $second['overtime_seconds']!==3600) throw new RuntimeException('Daily norm must include prior approved time');
foreach ([[0,0,0],[3600,0,0],[0,3600,60],[0,3600,-1],[0,86401,0],[0,3600,0,-1]] as $invalid) {
    try {$policy::calculate(...$invalid); throw new RuntimeException('Invalid manual duration accepted');} catch (DomainException $expected) {}
}
$manualForm = \Brebo\Office\Inzet\OfficeManualHoursForm::render(
    [['id'=>7,'title'=>'<Test>']], [['id'=>3,'display_name'=>'<Medewerker>','project_ids'=>[7]]],
    '/office-test/inzet/uren/nieuw',str_repeat('a',64),'2026-11-18');
if (!str_contains($manualForm,'&lt;Test&gt;') || !str_contains($manualForm,'&lt;Medewerker&gt;') || str_contains($manualForm,'<Test>') || !str_contains($manualForm,'data-projects="7"')) throw new RuntimeException('Manual hours form identity/escaping incorrect');
echo "MANUAL_HOURS_POLICY_FORM_PASS\n";
