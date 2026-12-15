<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OfficeInzetShiftCommand;
use Brebo\Office\Inzet\OfficeInzetShiftWriter;
use Brebo\Office\Inzet\OfficeInzetVerifiedAssignmentPreflight;
use Brebo\Office\Inzet\OfficeInzetVerifiedShiftCommand;
use Brebo\Office\Inzet\OfficeInzetWeekShiftReadRepository;

$dsn = getenv('OFFICE_INZET_TEST_DSN');
if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:') || !str_contains($dsn, 'dbname=office_inzet_ci')) {
    throw new RuntimeException('Dedicated office_inzet_ci MySQL database required');
}
$db = new PDO($dsn, (string)getenv('OFFICE_INZET_TEST_USER'), (string)getenv('OFFICE_INZET_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$base = dirname(__DIR__) . '/src/Inzet/';
foreach ([
    'OfficeInzetIdentityMappingGuard.php',
    'OfficeInzetProjectIdentityGuard.php',
    'OfficeInzetVerifiedAssignmentResolver.php',
    'OfficeInzetIdentityTargetVerifier.php',
    'OfficeInzetVerifiedAssignmentEligibility.php',
    'OfficeInzetVerifiedAssignmentPreflight.php',
    'OfficeInzetShiftAssignmentControl.php',
    'OfficeInzetShiftWriter.php',
    'OfficeInzetShiftCommand.php',
    'OfficeInzetVerifiedShiftCommand.php',
    'OfficeInzetWeekShiftReadRepository.php',
    'OfficeInzetSchema.php',
    'OfficeInzetPlanningWorkbench.php',
    'OfficeInzetLocalTime.php',
    'OfficeInzetShiftCsrf.php',
    'OfficeInzetShiftSubmission.php',
    'OfficeInzetShiftPostHandler.php',
] as $file) require_once $base . $file;

$db->exec('CREATE TABLE office_projects (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_operator_accounts (id VARCHAR(128) NOT NULL PRIMARY KEY, active TINYINT(1) NOT NULL) ENGINE=InnoDB');
$db->exec("CREATE TABLE office_project_memberships (operator_id VARCHAR(128) NOT NULL, project_id BIGINT UNSIGNED NOT NULL, permission VARCHAR(16) NOT NULL) ENGINE=InnoDB");
foreach (\Brebo\Office\Inzet\OfficeInzetSchema::statements() as $sql) $db->exec($sql);
$db->exec('INSERT INTO office_projects VALUES (17)');
$db->exec("INSERT INTO office_operator_accounts VALUES ('manager',1),('intruder',1)");
$db->exec("INSERT INTO office_project_memberships VALUES ('manager',17,'manage')");
$db->exec("INSERT INTO office_inzet_people (id,display_name,personnel_number,active) VALUES (101,'Test medewerker','BREBO-101',1)");
$db->exec("INSERT INTO office_inzet_project_team (project_id,person_id) VALUES (17,101)");

$preflight = new OfficeInzetVerifiedAssignmentPreflight($db,
    [['source_system'=>'legacy_drupal','source_person_id'=>'uid-8','office_person_id'=>101]],
    [['source_system'=>'legacy_drupal','source_project_id'=>'node-4538','office_project_id'=>17]]
);
$command = new OfficeInzetVerifiedShiftCommand($preflight, new OfficeInzetShiftCommand($db, new OfficeInzetShiftWriter($db)));
$shift = ['starts_at'=>'2026-10-19 06:00:00','ends_at'=>'2026-10-19 14:00:00'];
$id = $command->createForOperator('manager','legacy_drupal','node-4538','uid-8',$shift);
if ($id < 1) throw new RuntimeException('No shift ID returned');
$week = (new OfficeInzetWeekShiftReadRepository($db))->listWeek('manager',[17],2026,43);
if (count($week) !== 1 || (int)$week[0]['id'] !== $id || (int)$week[0]['person_id'] !== 101
    || $week[0]['person_name'] !== 'Test medewerker') {
    throw new RuntimeException('MySQL shift not returned in authorized week');
}
$html = \Brebo\Office\Inzet\OfficeInzetPlanningWorkbench::renderWeek($week,[17],2026,43,[17=>'Testproject']);
if (!str_contains($html,'Test medewerker') || !str_contains($html,'Testproject')
    || !str_contains($html,'Weekplanning 2026-W43') || !str_contains($html,'08:00')) {
    throw new RuntimeException('MySQL persisted shift missing from native week UI');
}
if ((new OfficeInzetWeekShiftReadRepository($db))->listWeek('intruder',[17],2026,43) !== []) {
    throw new RuntimeException('Unauthorized MySQL week read');
}
foreach ([
    ['manager','legacy_drupal','node-4538','uid-8',$shift],
    ['intruder','legacy_drupal','node-4538','uid-8',['starts_at'=>'2026-10-20 08:00:00','ends_at'=>'2026-10-20 16:00:00']],
] as $attempt) {
    try { $command->createForOperator(...$attempt); }
    catch (RuntimeException | InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Rejected MySQL write unexpectedly succeeded');
}
if ((int)$db->query('SELECT COUNT(*) FROM office_inzet_shifts')->fetchColumn() !== 1) {
    throw new RuntimeException('MySQL failed-write transaction altered shift count');
}
// Exercise the real browser form boundary against MySQL, not just the native command.
$handler = new \Brebo\Office\Inzet\OfficeInzetShiftPostHandler(
    new \Brebo\Office\Inzet\OfficeInzetShiftSubmission(
        new \Brebo\Office\Inzet\OfficeInzetShiftCommand($db, new \Brebo\Office\Inzet\OfficeInzetShiftWriter($db))
    )
);
$form = [
    'project_id'=>17,'person_id'=>101,
    'starts_at_local'=>'2026-10-20T08:00',
    'ends_at_local'=>'2026-10-20T16:00',
    'csrf_token'=>str_repeat('a',64),
];
foreach ([
    ['GET','manager',$form,str_repeat('a',64)],
    ['POST','manager',$form,str_repeat('b',64)],
    ['POST','intruder',$form,str_repeat('a',64)],
] as $rejected) {
    try { $handler->handle(...$rejected); }
    catch (RuntimeException | InvalidArgumentException $expected) { continue; }
    throw new RuntimeException('Untrusted HTTP form write accepted');
}
if ((int)$db->query('SELECT COUNT(*) FROM office_inzet_shifts')->fetchColumn() !== 1) {
    throw new RuntimeException('Rejected form altered MySQL');
}
$formId = $handler->handle('POST','manager',$form,str_repeat('a',64));
if ($formId < 1 || (int)$db->query('SELECT COUNT(*) FROM office_inzet_shifts')->fetchColumn() !== 2) {
    throw new RuntimeException('Authorized HTTP form not persisted');
}
$afterForm = (new \Brebo\Office\Inzet\OfficeInzetWeekShiftReadRepository($db))->listWeek('manager',[17],2026,43);
if (count($afterForm) !== 2) throw new RuntimeException('Form shift not visible in weekly read');

// Exercise the personnel profile POST application boundary against real MySQL ACL.
foreach (['OfficeInzetPersonnelProfileRepository.php','OfficeInzetPersonnelProfileCsrf.php',
    'OfficeInzetPersonnelProfileAction.php'] as $file) require_once $base . $file;
$profile = new \Brebo\Office\Inzet\OfficeInzetPersonnelProfileAction(
    new \Brebo\Office\Inzet\OfficeInzetPersonnelProfileRepository($db));
$profileSession = str_repeat('c',64);
$profileSecret = str_repeat('d',48);
$profileForm = [
    'csrf_token'=>\Brebo\Office\Inzet\OfficeInzetPersonnelProfileCsrf::token($profileSession,$profileSecret),
    'project_id'=>'17','person_id'=>'101','personnel_number'=>'BREBO-102',
];
foreach ([
    ['intruder',$profileForm,$profileSession],
    ['manager',array_merge($profileForm,['csrf_token'=>str_repeat('0',64)]),$profileSession],
    ['manager',array_merge($profileForm,['person_id'=>'999']),$profileSession],
] as [$actor,$payload,$session]) {
    try {
        $changed = $profile->update($payload,$actor,$session,$profileSecret);
        if ($changed) throw new RuntimeException('Unauthorized personnel profile write succeeded');
    } catch (DomainException|InvalidArgumentException $expected) {}
}
if ($db->query('SELECT personnel_number FROM office_inzet_people WHERE id=101')->fetchColumn() !== 'BREBO-101') {
    throw new RuntimeException('Rejected personnel profile write changed MySQL data');
}
// A non-manager must not learn whether a personnel number is already taken.
$duplicateProbe = array_merge($profileForm,['personnel_number'=>'BREBO-101']);
if ($profile->update($duplicateProbe,'intruder',$profileSession,$profileSecret)) {
    throw new RuntimeException('Unauthorized duplicate-number probe accepted');
}
// Existing personnel numbers are unique across the Office personnel table.
$db->exec("INSERT INTO office_inzet_people (id,display_name,personnel_number,active)
    VALUES (102,'Tweede medewerker','BREBO-200',1)");
$duplicateForm = array_merge($profileForm,['personnel_number'=>'BREBO-200']);
try {
    $profile->update($duplicateForm,'manager',$profileSession,$profileSecret);
    throw new RuntimeException('Duplicate personnel number was accepted');
} catch (InvalidArgumentException $expected) {}
if ($db->query('SELECT personnel_number FROM office_inzet_people WHERE id=101')->fetchColumn() !== 'BREBO-101') {
    throw new RuntimeException('Duplicate number attempt altered existing personnel record');
}
if (!$profile->update($profileForm,'manager',$profileSession,$profileSecret)) {
    throw new RuntimeException('Authorized personnel profile update rejected');
}
if ($db->query('SELECT personnel_number FROM office_inzet_people WHERE id=101')->fetchColumn() !== 'BREBO-102') {
    throw new RuntimeException('Personnel profile update not persisted');
}
echo "MySQL personnel profile authorized write and unauthorized rejection OK\n";
echo "MySQL 8 native shift insert, lock, overlap and week read OK\n";

 // Overtime is an independent planning decision, not a shift, attendance or approval.
require_once $base.'OfficeInzetOvertimeGrants.php';
require_once $base.'OfficeInzetOvertimeWindow.php';
$overtime=\Brebo\Office\Inzet\OfficeInzetOvertimeGrants::class;
$window=\Brebo\Office\Inzet\OfficeInzetOvertimeWindow::class;
$day='2026-10-21';
$db->exec("INSERT INTO office_inzet_project_team(project_id,person_id) VALUES(17,102)");
if($db->query('SELECT DATABASE()')->fetchColumn()!=='office_inzet_ci')throw new RuntimeException('Dedicated fixture database required');
require_once dirname(__DIR__).'/deployment/vps/OfficeInzetOvertimeSchema.php';
$db->exec('CREATE TABLE office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$root=dirname(__DIR__);
if(OfficeInzetOvertimeSchema::plan($db,$root)['status']!=='PENDING')throw new RuntimeException('Fresh overtime schema must be pending');
OfficeInzetOvertimeSchema::install($db,$root);
OfficeInzetOvertimeSchema::install($db,$root);
if(OfficeInzetOvertimeSchema::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('Overtime migration not registered');
$check=static function(bool $value,string $message):void {if(!$value)throw new RuntimeException($message);};
$reject=static function(callable $attempt):void {try{$attempt();}catch(DomainException|RuntimeException $expected){return;}throw new RuntimeException('Invalid overtime operation accepted');};
$resolve=static function(int $person)use($overtime,$window,$db,$day):string{
    $grants=$overtime::authorizedForDay($db,$day,[17]);
    return $window::resolve(new DateTimeImmutable($day,new DateTimeZone('Europe/Brussels')),'18:00',$grants['17:'.$person]??[])['end_label'];
};
$reject(fn()=>$overtime::save($db,17,$day,[101],'20:00','individual','intruder','No ACL',[17]));
$reject(fn()=>$overtime::save($db,17,$day,[101,999],'20:00','team','manager','Invalid team',[17]));
$check((int)$db->query('SELECT COUNT(*) FROM office_inzet_overtime_grants')->fetchColumn()===0,'Failed team decision was not atomic');
$overtime::save($db,17,$day,[101,102],'20:00','team','manager','Team work',[17],[101=>0,102=>0]);
$overtime::save($db,17,$day,[101],'19:00','individual','manager','Individual limit',[17],0);
$check($resolve(101)==='19:00'&&$resolve(102)==='20:00','Individual override did not take precedence');
$overtime::save($db,17,$day,[101,102],'21:00','team','manager','Changed team work',[17],[101=>1,102=>1]);
$check($resolve(101)==='19:00'&&$resolve(102)==='21:00','Team change overwrote individual override');
$reject(fn()=>$overtime::save($db,17,$day,[101,102],'22:00','team','manager','Stale team revision',[17],[101=>2,102=>1]));
$check($resolve(102)==='21:00','Stale revision changed the team');
$overtime::revoke($db,17,$day,101,'manager','Remove team grant',[17],2,'team');
$check($resolve(101)==='19:00','Team revocation removed individual decision');
$overtime::revoke($db,17,$day,101,'manager','Remove individual grant',[17],1,'individual');
$check($resolve(101)==='18:00','Revocation did not restore standard window');
$reject(fn()=>$overtime::revoke($db,17,$day,102,'intruder','No ACL',[17],2,'team'));
$reject(fn()=>$overtime::listForPlanning($db,17,$day,$day,[17],'intruder'));
$check(count($overtime::listForPlanning($db,17,$day,$day,[17],'manager'))===3,'Planning lost revoked decision history');
$check($overtime::authorizedForDay($db,$day,[99])===[],'Overtime escaped selected project scope');
$db->exec("UPDATE office_inzet_people SET active=0 WHERE id=102");
$check($resolve(102)==='18:00','Inactive employee retained live overtime grant');
$check((int)$db->query('SELECT COUNT(*) FROM office_inzet_overtime_audit')->fetchColumn()===7,'Audit or rollback count incorrect');
$check((int)$db->query('SELECT COUNT(*) FROM office_inzet_shifts')->fetchColumn()===2,'Overtime mutated existing shift records');
echo "ONSITE_OVERTIME_SCOPE_REVISION_ACL_AUDIT_MYSQL_PASS\n";

// Real application boundary: session-bound CSRF, live ACL and exact team revisions.
require_once $base.'OfficeInzetOvertimeAction.php';
require_once $base.'OfficeInzetOvertimePlanning.php';
$act=\Brebo\Office\Inzet\OfficeInzetOvertimeAction::class;
$session=str_repeat('a',64);$secret=str_repeat('b',48);
$db->exec("UPDATE office_inzet_people SET active=1 WHERE id=102");
$before=new DateTimeImmutable('2026-10-22 12:00:00',new DateTimeZone('Europe/Brussels'));
$form=['csrf_token'=>$act::token($session,$secret),'project_id'=>'17','work_date'=>'2026-10-22','scope'=>'team',
    'reason'=>'Vooraf gepland','overtime_action'=>'grant','end_time'=>'20:00','person_ids'=>['101','102'],'revisions'=>[101=>'0',102=>'0']];
$reject(fn()=>$act::handle($db,'GET','manager',$session,$secret,$form,$before));
$reject(fn()=>$act::handle($db,'POST','intruder',$session,$secret,$form,$before));
$reject(fn()=>$act::handle($db,'POST','manager',str_repeat('c',64),$secret,$form,$before));
$reject(fn()=>$act::handle($db,'POST','manager',$session,$secret,$form,new DateTimeImmutable('2026-10-22 18:01:00',new DateTimeZone('Europe/Brussels'))));
$check($overtime::authorizedForDay($db,'2026-10-22',[17])===[],'Rejected form mutated grants');
$result=$act::handle($db,'POST','manager',$session,$secret,$form,$before);
$check($result['project']===17&&count($overtime::authorizedForDay($db,'2026-10-22',[17]))===2,'Authorized team form not saved');
$reject(fn()=>$act::handle($db,'POST','manager',$session,$secret,$form,$before));
$panel=\Brebo\Office\Inzet\OfficeInzetOvertimePlanning::class;
$ui=$panel::render($db,'manager',$session,$secret,[['id'=>17,'title'=>'Test <project>']],2026,43,['overtime_day'=>'2026-10-22'],$before);
$check(str_contains($ui,'/office-test/inzet/overwerk')&&str_contains($ui,'Ploegvrijgave')&&str_contains($ui,'Wijzigingshistorie')&&str_contains($ui,'Test &lt;project&gt;'),'Authorized planning UI contract missing');
$check($panel::render($db,'intruder',$session,$secret,[['id'=>17,'title'=>'Test']],2026,43,[],$before)==='','Unmanaged project showed overtime controls');
$rev=['csrf_token'=>$act::token($session,$secret),'project_id'=>'17','work_date'=>'2026-10-22','scope'=>'team','reason'=>'Ingetrokken','overtime_action'=>'revoke','person_id'=>'101','revision'=>'1'];
$act::handle($db,'POST','manager',$session,$secret,$rev,$before);
$check(count($overtime::authorizedForDay($db,'2026-10-22',[17]))===1&&count($overtime::historyForPlanning($db,17,'2026-10-22','manager'))===3,'Revoke or audit history failed');
echo "ONSITE_OVERTIME_AUTHENTICATED_PLANNING_PASS\n";

$db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64) WHERE migration_id='inzet-overtime-20261215-v1'");
$reject(fn()=>OfficeInzetOvertimeSchema::plan($db,$root));
$db->prepare("UPDATE office_development_migrations SET checksum=? WHERE migration_id=?")->execute([OfficeInzetOvertimeSchema::source($root)['checksum'],OfficeInzetOvertimeSchema::ID]);
$db->exec("DELETE FROM office_development_migrations WHERE migration_id='inzet-overtime-20261215-v1'");
$reject(fn()=>OfficeInzetOvertimeSchema::plan($db,$root));
echo "ONSITE_OVERTIME_REGISTERED_MIGRATION_PASS\n";
