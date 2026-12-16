<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetPlanningWorkbench.php';
$rows = [[
  'project_id'=>17,'person_id'=>8,'person_name'=>'Testmedewerker',
  'starts_at'=>'2026-10-19 20:00:00','ends_at'=>'2026-10-20 04:00:00','status'=>'confirmed',
]];
$html = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek($rows,[17],2026,43,[17=>'Testproject']);
if (substr_count($html,'Testproject') !== 2) throw new RuntimeException('Overnight shift not visible on both days');
if (!str_contains($html,'Testmedewerker') || !str_contains($html,'Weekplanning 2026-W43')) throw new RuntimeException('Roster missing personnel or week');
if (str_contains($html,'Project #17')) throw new RuntimeException('Verified project name not shown');
$namesakes = [
  ['project_id'=>17,'person_id'=>101,'person_name'=>'John Boon','personnel_number'=>'BREBO-001','starts_at'=>'2026-10-19 07:00:00','ends_at'=>'2026-10-19 15:00:00','status'=>'planned'],
  ['project_id'=>17,'person_id'=>102,'person_name'=>'John Boon','personnel_number'=>'BREBO-047','starts_at'=>'2026-10-19 08:00:00','ends_at'=>'2026-10-19 16:00:00','status'=>'planned'],
];
$namesakeHtml = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek($namesakes,[17],2026,43);
if (substr_count($namesakeHtml, '<th scope="row"') !== 2) throw new RuntimeException('Employees with same name merged');
if (!str_contains($namesakeHtml,'BREBO-001') || !str_contains($namesakeHtml,'BREBO-047')) throw new RuntimeException('Personnel numbers not displayed');
echo "Office personnel roster overnight and namesake tests OK\n";


$rows[0]['id'] = 42;
$editable = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek($rows,[17],2026,43,[17=>'Testproject'],[17],str_repeat('a',64),true);
$route = '/office-test/inzet/dienst/verplaatsen';
$router = file_get_contents(dirname(__DIR__).'/deployment/hostinger/office-test-index.php');
if (!str_contains($editable,'action="'.$route.'"') || !str_contains($router,"'".$route."' => 'office-inzet-shift-reschedule.php'") || str_contains($editable,'action="/office-test/inzet/dienst/wijzigen"')) {
  throw new RuntimeException('Reschedule form route does not match router');
}
echo "Office Inzet reschedule route OK\n";


$capacityRows = [
  ['project_id'=>17,'person_id'=>8,'person_name'=>'Testmedewerker','starts_at'=>'2026-10-19 06:00:00','ends_at'=>'2026-10-19 14:00:00','status'=>'planned'],
  ['project_id'=>18,'person_id'=>8,'person_name'=>'Testmedewerker','starts_at'=>'2026-10-20 06:00:00','ends_at'=>'2026-10-20 10:00:00','status'=>'planned'],
];
$capacityHtml = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek($capacityRows,[17,18],2026,43);
if (!str_contains($capacityHtml,'Gepland: 8,00 u (100%)')
  || !str_contains($capacityHtml,'Gepland: 4,00 u (50%)')
  || !str_contains($capacityHtml,'12,00 geplande uren')) {
  throw new RuntimeException('Daily capacity or weekly planned hours incorrect');
}
if (!str_contains($html,'Gepland: 2,00 u (25%)') || !str_contains($html,'Gepland: 6,00 u (75%)') || !str_contains($html,'8,00 geplande uren')) {
  throw new RuntimeException('Overnight hours not split across local days');
}
echo "Office Inzet daily capacity and week totals OK\n";


$actualHtml = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek(
  $rows,[17],2026,43,[17=>'Testproject'],[],null,false,
  [8=>['2026-10-19'=>90,'2026-10-20'=>240]]
);
if (!str_contains($actualHtml,'OnSite goedgekeurd: 1,50 u')
  || !str_contains($actualHtml,'Afwijking: -0,50 u')
  || !str_contains($actualHtml,'5,50 OnSite goedgekeurde uren')) {
  throw new RuntimeException('Approved OnSite week comparison incorrect');
}
if (str_contains($html,'OnSite goedgekeurd:')) throw new RuntimeException('Actual hours displayed without verified source');
echo "Office Inzet approved OnSite comparison OK\n";


$traffic = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek(
  $capacityRows,[17,18],2026,43,[],[],null,false,
  [8=>['2026-10-19'=>480,'2026-10-20'=>180]]
);
if (!str_contains($traffic,'inzet-status-green') || !str_contains($traffic,'inzet-status-orange')
  || !str_contains($capacityHtml,'inzet-status-neutral')) {
  throw new RuntimeException('Green/orange/neutral traffic statuses missing');
}
$redTraffic = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek(
  $capacityRows,[17,18],2026,43,[],[],null,false,
  [8=>['2026-10-19'=>300,'2026-10-20'=>240]]
);
if (!str_contains($redTraffic,'inzet-status-red')) throw new RuntimeException('Red deviation status missing');
$overloadRows = [
  ['project_id'=>17,'person_id'=>8,'person_name'=>'Testmedewerker','starts_at'=>'2026-10-19 06:00:00','ends_at'=>'2026-10-19 16:00:00','status'=>'planned'],
];
$overload = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek($overloadRows,[17],2026,43);
if (!str_contains($overload,'Overbezetting boven 100%') || !str_contains($overload,'inzet-status-red')) {
  throw new RuntimeException('Overcapacity must be red even without OnSite actuals');
}
echo "Office Inzet traffic-light statuses OK\n";

$actualOnly=\Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek([], [17],2026,52,[],[],null,false,[55=>['2026-12-24'=>60]],[55=>['2026-12-24'=>90]],[55=>'Test zonder dienst']);
foreach(['Test zonder dienst','OnSite geregistreerd: 1,50 u','OnSite goedgekeurd: 1,00 u','tab=planning'] as $part) {
  if(!str_contains($actualOnly,$part))throw new RuntimeException('Actual-only row missing '.$part);
}
echo "INZET_ACTUAL_ONLY_PASS\n";

require_once dirname(__DIR__).'/src/Inzet/OfficeInzetWeekSnapshot.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetCalendar.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetDashboard.php';
$calendar=\Brebo\Office\Inzet\OfficeInzetCalendar::class;
$snapshotClass=\Brebo\Office\Inzet\OfficeInzetWeekSnapshot::class;
$monday=$calendar::monday(2026,52);
$holiday=$calendar::holidays(2026);
if($holiday['2026-04-05']['codes']!==['easter_1']||$holiday['2026-05-14']['codes']!==['ascension']
  ||$holiday['2026-05-25']['codes']!==['pentecost_2']||$calendar::holidays(2031)['2031-04-26']['codes']!==['kings_day'])throw new RuntimeException('NL calendar dates incorrect');
$christmas=new DateTimeImmutable('2026-12-25',new DateTimeZone('Europe/Brussels'));
if($calendar::day($christmas,[],[])['capacity']!==480
  ||$calendar::day($christmas,[],['christmas_1'])['capacity']!==0)throw new RuntimeException('Holiday must respect explicit company closure');
$leave=[['starts_at'=>'2026-12-23 23:00:00','ends_at'=>'2026-12-24 23:00:00','availability_kind'=>'leave']];
$day=new DateTimeImmutable('2026-12-24',new DateTimeZone('Europe/Brussels'));
if($calendar::day($day,$leave,[])['capacity']!==0)throw new RuntimeException('Full local leave day did not reduce capacity reference');
$registered=$snapshotClass::minutes([['person_id'=>55,'started_at'=>'2026-12-23T22:30:00Z','ended_at'=>'2026-12-24T00:30:00Z']],$monday,'started_at','ended_at');
if($registered!==[55=>['2026-12-23'=>30,'2026-12-24'=>90]])throw new RuntimeException('Registered hours midnight split incorrect');
$week=['year'=>2026,'week'=>52,'monday'=>$monday,'planned'=>[],'registered'=>$registered,'approved'=>[55=>['2026-12-24'=>60]],
  'names'=>[55=>'Test zonder dienst'],'team'=>[55],'availability'=>[55=>$leave],
  'closed_holidays'=>['christmas_1'],'warnings'=>[]];
$calendarHtml=\Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek([], [17],2026,52,[],[],null,false,$week['approved'],$week['registered'],$week['names'],$week);
foreach(['Test zonder dienst','OnSite geregistreerd: 1,50 u','OnSite goedgekeurd: 1,00 u','Vakantie / verlof','Eerste kerstdag','tab=planning'] as $part) {
  if(!str_contains($calendarHtml,$part))throw new RuntimeException('Actual-only or calendar row missing '.$part);
}
$dashboard=\Brebo\Office\Inzet\OfficeInzetDashboard::render([],null,$week);
foreach(['Werkvoorraad','Agenda · verlof en feestdagen','2,00 u','1,00 u','Test zonder dienst','Eerste kerstdag'] as $part) {
  if(!str_contains($dashboard,$part))throw new RuntimeException('Dashboard data missing '.$part);
}
$week['registered']=null;$week['approved']=null;
$unavailable=\Brebo\Office\Inzet\OfficeInzetDashboard::render([],null,$week);
if(!str_contains($unavailable,'Niet beschikbaar')||$snapshotClass::total(null)!==null||$snapshotClass::total([])!==0)throw new RuntimeException('Unknown sources may not become zero');
echo "INZET_ACTUAL_ONLY_CALENDAR_DASHBOARD_PASS\n";

$week['closed_holidays']=null;
if($calendar::day($christmas,[],null)['capacity']!==null)throw new RuntimeException('Unknown company calendar exposed capacity');
$unknownRoster=\Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek([], [17],2026,52,[],[],null,false,null,null,$week['names'],$week);
if(!str_contains($unknownRoster,'Dagreferentie niet beschikbaar')||str_contains($unknownRoster,'inzet-status-green'))throw new RuntimeException('Unknown calendar rendered as verified capacity');
echo "INZET_UNKNOWN_CALENDAR_PASS\n";

if(str_contains($traffic,'background:#f0fdf4')||str_contains($traffic,'background:#fff7ed')||str_contains($redTraffic,'background:#fef2f2')
 ||!str_contains($traffic,'class="inzet-status-label"')||!str_contains($traffic,'class="inzet-capacity-fill"'))throw new RuntimeException('Roster must use shared theme status colors');
$controller=file_get_contents(dirname(__DIR__).'/public/office-projects.php');
if(strpos($controller,'OfficeInzetPlanningWorkbench::renderWeek(')>=strpos($controller,'OfficeInzetPlanningWorkbench::render($projects,$base,$projectTeams)'))throw new RuntimeException('Roster must precede project teams');
echo "INZET_THEME_AND_ROSTER_PRIORITY_PASS\n";

require_once dirname(__DIR__).'/src/Intake/OfficeTheme.php';
$canonical=file_get_contents(dirname(__DIR__).'/resources/office-theme.css');
if(\Brebo\Office\Intake\OfficeTheme::styles()!=='<style data-office-theme="brebo-2026">'.$canonical.'</style>')throw new RuntimeException('Theme compatibility renderer diverged from central CSS');
if(!str_contains($canonical,'.inzet-dash-grid')||!str_contains($canonical,'.inzet-workspace')||!str_contains($canonical,'.inzet-status-label'))throw new RuntimeException('Native Inzet presentation rules missing from actual browser stylesheet');
if(str_contains($traffic,'style=')||str_contains($redTraffic,'style='))throw new RuntimeException('Roster retained local inline styles');
echo "INZET_SINGLE_CENTRAL_CSS_PASS\n";

require_once dirname(__DIR__).'/src/Inzet/OfficeInzetActualTime.php';
$exactClass=\Brebo\Office\Inzet\OfficeInzetActualTime::class;
$session=static fn($person,$in,$start,$end)=>['person_id'=>$person,'project_id'=>17,'in_event_id'=>$in,'started_at'=>$start,'ended_at'=>$end];
$evidence=[
  ['available'=>true,'active'=>[],'exceptions'=>[],'sessions'=>[
    $session(55,'a','2026-12-24T06:00:00Z','2026-12-24T15:00:00Z'),
    $session(56,'b','2026-12-24T06:00:00Z','2026-12-24T11:00:00Z'),
    $session(57,'c','2026-12-24T06:00:00Z','2026-12-24T15:00:01Z'),
    $session(58,'d','2026-12-24T06:00:00Z','2026-12-24T15:00:00Z')]],
  ['available'=>true,'active'=>[],'exceptions'=>[],'sessions'=>[
    $session(56,'e','2026-12-24T11:00:00Z','2026-12-24T15:00:01Z'),
    $session(58,'f','2026-12-24T14:00:00Z','2026-12-24T16:00:00Z')]]
];
$exact=$exactClass::closedWeekNetSeconds($evidence,$monday,(new DateTimeImmutable('2026-12-26T00:00:00Z'))->getTimestamp());
if($exact[55]['2026-12-24']!==28800||$exact[56]['2026-12-24']!==28801||$exact[57]['2026-12-24']!==28801||$exact[58]['2026-12-24']!==null)throw new RuntimeException('Exact net day or cross-project overlap incorrect');
$week['actual_net_seconds']=[55=>['2026-12-23'=>28800,'2026-12-24'=>28801]];
$netRoster=\Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek([], [17],2026,52,[],[],null,false,null,null,$week['names'],$week);
if(substr_count($netRoster,'class="inzet-actual-fill inzet-actual-over"')!==1||!str_contains($netRoster,'08:00:01')||!str_contains($netRoster,'Boven 8 uur'))throw new RuntimeException('Over-eight day bar must use exact net seconds');
echo "INZET_EXACT_NET_DAY_BARS_PASS\n";

$evidence[0]['sessions'][]=$session(59,'g','2026-12-24T06:00:00Z','2026-12-24T14:59:59Z');
$evidence[0]['active'][]=['person_id'=>55,'entered_at'=>'2026-12-24T16:00:00Z'];
$evidence[0]['exceptions'][]=['open_event_id'=>'c'];
$exact2=$exactClass::closedWeekNetSeconds($evidence,$monday,(new DateTimeImmutable('2026-12-26T00:00:00Z'))->getTimestamp());
if($exact2[59]['2026-12-24']!==28799||$exact2[55]['2026-12-24']!==null||$exact2[57]['2026-12-24']!==null)throw new RuntimeException('Below-eight, open or disputed evidence incorrect');
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetWeekCalendar.php';
$review=\Brebo\Office\Inzet\OfficeInzetWeekCalendar::render($evidence[0]['sessions'],$monday,static fn($s)=>htmlspecialchars($s,ENT_QUOTES,'UTF-8'),[],$exact);
if(substr_count($review,'class="inzet-actual-fill inzet-actual-over"')!==2||!str_contains($review,'Netto: 08:00:00'))throw new RuntimeException('Urencontrole did not retain separate exact net bars');
echo "INZET_EXACT_NET_REVIEW_BARS_PASS\n";
