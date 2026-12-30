<?php
declare(strict_types=1);
foreach (['OfficeManualHoursSchema','OfficeManualHoursDecisionSchema','OfficeManualHoursMigration','OfficeApprovedHoursSchema','OfficeApprovedLabourCostSchema','OfficeManualHoursService','OfficeManualHoursApprovalService','OfficeManualHoursReviewAction','OfficeManualHoursReviewForm'] as $class) {
    require_once dirname(__DIR__).'/src/Inzet/'.$class.'.php';
}
use Brebo\Office\Inzet\OfficeManualHoursService;
use Brebo\Office\Inzet\OfficeManualHoursApprovalService;
use Brebo\Office\Inzet\OfficeApprovedHoursBooking;
use Brebo\Office\Inzet\OfficeManualHoursReviewAction;
use Brebo\Office\Inzet\OfficeManualHoursReviewForm;
$dsn=getenv('OFFICE_INZET_TEST_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:') || !str_contains($dsn,'dbname=office_inzet_manual_ci;')) {
    throw new RuntimeException('Disposable manual hours database required');
}
$db=new PDO($dsn,(string)getenv('OFFICE_INZET_TEST_USER'),(string)getenv('OFFICE_INZET_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
]);
foreach ([
    'CREATE TABLE office_inzet_people (id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB',
    'CREATE TABLE office_operator_accounts (id VARCHAR(128) PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB',
    'CREATE TABLE office_project_memberships (project_id BIGINT UNSIGNED NOT NULL,operator_id VARCHAR(128) NOT NULL,permission VARCHAR(32) NOT NULL,PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB',
    'CREATE TABLE office_account_personnel_links (operator_id VARCHAR(128) NOT NULL,person_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB',
    'CREATE TABLE office_inzet_project_team (project_id BIGINT UNSIGNED NOT NULL,person_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(project_id,person_id)) ENGINE=InnoDB',
    'CREATE TABLE office_onsite_event_inbox (event_id VARCHAR(128) PRIMARY KEY,person_id BIGINT UNSIGNED,project_id BIGINT UNSIGNED,zone_id BIGINT UNSIGNED,event_kind VARCHAR(32),occurred_at_utc DATETIME) ENGINE=InnoDB',
    'CREATE TABLE office_inzet_overtime_grants (project_id BIGINT UNSIGNED,person_id BIGINT UNSIGNED,work_date DATE,scope VARCHAR(32),end_time TIME,revision INT,revoked_at DATETIME NULL) ENGINE=InnoDB'
] as $sql) $db->exec($sql);
foreach (['OfficeApprovedHoursSchema','OfficeApprovedLabourCostSchema'] as $class) {
    foreach (('Brebo\\Office\\Inzet\\'.$class)::statements() as $sql) $db->exec($sql);
}
$db->exec('CREATE TABLE office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL,applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
if (\Brebo\Office\Inzet\OfficeManualHoursMigration::plan($db)!=='PENDING') throw new RuntimeException('Expected fresh migration');
\Brebo\Office\Inzet\OfficeManualHoursMigration::install($db);
\Brebo\Office\Inzet\OfficeManualHoursMigration::install($db);
if (\Brebo\Office\Inzet\OfficeManualHoursMigration::plan($db)!=='VERIFIED') throw new RuntimeException('Migration verification failed');
$db->exec("INSERT INTO office_inzet_people VALUES (7,1),(8,1),(9,1)");
$db->exec("INSERT INTO office_operator_accounts VALUES ('creator',1),('reviewer',1),('worker',1),('outsider',1)");
$db->exec("INSERT INTO office_account_personnel_links VALUES ('creator',9),('reviewer',8),('worker',7),('outsider',9)");
$db->exec("INSERT INTO office_project_memberships VALUES (23,'creator','manage'),(23,'reviewer','manage'),(23,'worker','manage'),(24,'creator','manage'),(24,'reviewer','manage')");
$db->exec("INSERT INTO office_inzet_project_team VALUES (23,7),(24,7)");
foreach (['OFFICE_TEST_INZET_MANUAL_HOURS_ENABLED','OFFICE_TEST_INZET_MANUAL_HOURS_SCHEMA_VERIFIED','OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED','OFFICE_TEST_ACTUAL_LABOUR_COSTS_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
putenv('OFFICE_TEST_LABOUR_BUDGET_DEBIT_ENABLED=disabled');
putenv('OFFICE_TEST_LABOUR_SHIFT_AGGREGATE_ENABLED=disabled');
putenv('OFFICE_TEST_INZET_MANUAL_HOURS_APPROVAL_ENABLED=disabled');
$service=new OfficeManualHoursService($db);
$approval=new OfficeManualHoursApprovalService($db);
$expectDenied=static function(callable $fn,string $label): void {
    try { $fn(); } catch (DomainException $e) { echo $label." BLOCKED\n"; return; }
    throw new RuntimeException($label.' unexpectedly permitted');
};
$count=fn(string $table): int=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
$id=$service->create('creator',23,7,'2026-01-05','09:00','16:00',60,'Fixture');
$expectDenied(fn()=>$approval->approve($id,'reviewer',1,'Check'),'Disabled approvals');
putenv('OFFICE_TEST_INZET_MANUAL_HOURS_APPROVAL_ENABLED=enabled');
$expectDenied(fn()=>$service->create('creator',24,7,'2026-01-05','15:00','17:00',0,'Overlap'),'Manual overlap');
$expectDenied(fn()=>$approval->approve($id,'creator',1,'Check'),'Creator self-approval');
$expectDenied(fn()=>$approval->approve($id,'worker',1,'Check'),'Employee self-approval');
$expectDenied(fn()=>$approval->approve($id,'outsider',1,'Check'),'No project right');
$expectDenied(fn()=>$approval->approve($id,'reviewer',2,'Check'),'Stale revision');
$expectDenied(fn()=>$approval->approve($id,'reviewer',1,'No rate'),'Missing rate');
if ($count('office_inzet_manual_hours_decisions')!==0 || $count('office_inzet_approved_hours')!==0 || $count('office_inzet_actual_labour_costs')!==0
    || $db->query('SELECT status FROM office_inzet_manual_hours WHERE id='.$id)->fetchColumn()!=='pending') throw new RuntimeException('Partial financial approval escaped rollback');
$db->exec("INSERT INTO office_inzet_actual_labour_rates (project_id,person_id,valid_from,hourly_rate_cents,authorized_by,authorized_at) VALUES (23,7,'2026-01-01',4750,'finance','2026-01-01 09:00:00')");
$booking=$approval->approve($id,'reviewer',1,'Checked');
$row=$db->query('SELECT h.source_kind,h.approved_seconds,h.approved_by,c.amount_cents,c.hourly_rate_cents FROM office_inzet_approved_hours h JOIN office_inzet_actual_labour_costs c ON c.approved_hours_id=h.id WHERE h.id='.$booking)->fetch();
if (!$row || $row['source_kind']!=='manual_review' || (int)$row['approved_seconds']!==21600 || $row['approved_by']!=='reviewer' || (int)$row['amount_cents']!==28500 || (int)$row['hourly_rate_cents']!==4750) {
    throw new RuntimeException('Incorrect actual labour posting');
}
$expectDenied(fn()=>$approval->approve($id,'reviewer',1,'Retry'),'Duplicate approval');
if ($count('office_inzet_manual_hours_decisions')!==1 || $count('office_inzet_approved_hours')!==1 || $count('office_inzet_actual_labour_costs')!==1) throw new RuntimeException('Duplicate financial booking');
$second=$service->create('creator',23,7,'2026-01-05','16:00','19:00',0,'Overtime');
$expectDenied(fn()=>$approval->approve($second,'reviewer',1,'Check overtime'),'Overtime without grant');
if ($count('office_inzet_approved_hours')!==1) throw new RuntimeException('Unexpected overtime posting');
$db->exec("INSERT INTO office_inzet_overtime_grants VALUES (23,7,'2026-01-05','individual','19:00:00',1,NULL)");
$approval->approve($second,'reviewer',1,'Authorized overtime');
$decision=$db->query('SELECT regular_seconds,overtime_seconds FROM office_inzet_manual_hours_decisions WHERE registration_id='.$second)->fetch();
if ((int)$decision['regular_seconds']!==7200 || (int)$decision['overtime_seconds']!==3600 || $count('office_inzet_actual_labour_costs')!==2) throw new RuntimeException('Incorrect multi-project day allocation');
$db->exec("INSERT INTO office_onsite_event_inbox VALUES ('event-in',7,23,1,'in','2026-01-06 08:00:00'),('event-out',7,23,1,'out','2026-01-06 10:00:00')");
$expectDenied(fn()=>$service->create('creator',24,7,'2026-01-06','09:00','12:00',0,'OnSite overlap'),'OnSite overlap');
// The HTTP action dispatches authenticated identity, ignores submitted reviewer, and
// rejects invalid rows without writing approved-hours or cost ledgers.
$rejected=$service->create('creator',23,7,'2026-01-07','09:00','12:00',0,'Check rejection');
$db->exec("INSERT INTO office_operator_accounts VALUES ('creator-alias',1)");
$db->exec("INSERT INTO office_account_personnel_links VALUES ('creator-alias',9)");
$db->exec("INSERT INTO office_project_memberships VALUES (23,'creator-alias','manage')");
$input=['registration_id'=>(string)$rejected,'revision'=>'1','decision'=>'reject','reason'=>'Overlap ontdekt','reviewer'=>'reviewer'];
$expectDenied(fn()=>OfficeManualHoursReviewAction::apply($approval,'creator',$input),'Reject creator');
$expectDenied(fn()=>OfficeManualHoursReviewAction::apply($approval,'creator-alias',$input),'Reject creator alias');
$expectDenied(fn()=>OfficeManualHoursReviewAction::apply($approval,'worker',$input),'Reject employee');
$expectDenied(fn()=>OfficeManualHoursReviewAction::apply($approval,'outsider',$input),'Reject without ACL');
$expectDenied(fn()=>$approval->reject($rejected,'reviewer',2,'Stale'),'Reject stale revision');
$expectDenied(fn()=>$approval->reject($rejected,'reviewer',1,' '),'Reject without reason');
// Simulate new OnSite evidence after manual capture: approve must fail, reject must work.
$db->exec("INSERT INTO office_onsite_event_inbox VALUES ('event-in-2',7,23,1,'in','2026-01-07 08:00:00'),('event-out-2',7,23,1,'out','2026-01-07 10:00:00')");
$expectDenied(fn()=>$approval->approve($rejected,'reviewer',1,'Overlap'),'Approval after new OnSite overlap');
putenv('OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED=disabled');
if (OfficeManualHoursReviewAction::apply($approval,'reviewer',$input)!=='rejected') throw new RuntimeException('Unexpected decision');
$row=$db->query('SELECT h.status,h.review_reason,d.decision,d.regular_seconds,d.overtime_seconds,d.reviewer_id,d.evidence_json FROM office_inzet_manual_hours h JOIN office_inzet_manual_hours_decisions d ON d.registration_id=h.id WHERE h.id='.$rejected)->fetch();
if (!$row || $row['status']!=='rejected' || $row['decision']!=='rejected' || $row['reviewer_id']!=='reviewer'
    || $row['review_reason']!=='Overlap ontdekt' || (int)$row['regular_seconds']!==0 || (int)$row['overtime_seconds']!==0
    || json_decode($row['evidence_json'],true,512,JSON_THROW_ON_ERROR)['decision']!=='rejected') throw new RuntimeException('Rejection proof missing');
$expectDenied(fn()=>$approval->reject($rejected,'reviewer',1,'Duplicate'),'Duplicate rejection');
putenv('OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED=enabled');
$expectDenied(fn()=>$approval->approve($rejected,'reviewer',1,'Cannot approve'),'Rejected cannot approve');
if ($count('office_inzet_manual_hours_decisions')!==3 || $count('office_inzet_approved_hours')!==2 || $count('office_inzet_actual_labour_costs')!==2) throw new RuntimeException('Rejection affected financial ledgers');
$token=str_repeat('a',64);
$form=OfficeManualHoursReviewForm::render($rejected,1,'2026-W02',$token,true);
if (!str_contains($form,'value="approve"') || !str_contains($form,'value="reject"') || !str_contains($form,$token)
    || str_contains(OfficeManualHoursReviewForm::render($rejected,1,'2026-W02',$token,false),'value="approve"')) throw new RuntimeException('Review screen gating missing');
try { OfficeManualHoursReviewAction::apply($approval,'reviewer',array_replace($input,['decision'=>'other'])); throw new RuntimeException('Invalid decision accepted'); } catch (InvalidArgumentException $expected) {}
echo "MANUAL_HOURS_FOUR_EYES_ACTUAL_COST_ROLLBACK_REJECTION_OK\n";
