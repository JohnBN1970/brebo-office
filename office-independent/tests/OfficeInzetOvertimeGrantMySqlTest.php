<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Inzet/OfficeInzetOvertimeGrantSchema.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetOvertimeGrantCommand.php';

use Brebo\\Office\\Inzet\\OfficeInzetOvertimeGrantSchema;
use Brebo\\Office\\Inzet\\OfficeInzetOvertimeGrantCommand;

$dsn=getenv('OFFICE_INZET_TEST_DSN');
if (!$dsn) { fwrite(STDERR,"OFFICE_INZET_TEST_DSN is required\\n"); exit(2); }
$db=new PDO($dsn,getenv('OFFICE_INZET_TEST_USER')?:'',getenv('OFFICE_INZET_TEST_PASSWORD')?:'',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES=>false,
]);
$tables=['office_inzet_overtime_grant_audit','office_inzet_overtime_grants','office_inzet_project_team','office_inzet_people','office_project_memberships','office_operator_accounts'];
try {
    foreach ($tables as $table) $db->exec('DROP TABLE IF EXISTS '.$table);
    $db->exec('CREATE TABLE office_operator_accounts (id BIGINT PRIMARY KEY, active TINYINT NOT NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_project_memberships (operator_id BIGINT NOT NULL, project_id BIGINT NOT NULL, permission VARCHAR(16) NOT NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_inzet_people (id BIGINT PRIMARY KEY, active TINYINT NOT NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_inzet_project_team (project_id BIGINT NOT NULL, person_id BIGINT NOT NULL, PRIMARY KEY(project_id,person_id)) ENGINE=InnoDB');
    foreach (OfficeInzetOvertimeGrantSchema::statements() as $sql) $db->exec($sql);
    $db->exec("INSERT INTO office_operator_accounts VALUES (1,1),(2,0)");
    $db->exec("INSERT INTO office_project_memberships VALUES (1,17,'manage'),(2,17,'manage')");
    $db->exec("INSERT INTO office_inzet_people VALUES (8,1),(9,1),(10,0)");
    $db->exec("INSERT INTO office_inzet_project_team VALUES (17,8),(17,9),(17,10)");
    $command=new OfficeInzetOvertimeGrantCommand($db);
    $tomorrow=(new DateTimeImmutable('tomorrow',new DateTimeZone('Europe/Brussels')))->format('Y-m-d');
    $ids=$command->grant('1',17,$tomorrow,'20:00','Test individueel',8);
    if (count($ids)!==1) throw new RuntimeException('Individual grant not created');
    $row=$db->query('SELECT person_id,status,allowed_until FROM office_inzet_overtime_grants WHERE id='.(int)$ids[0])->fetch(PDO::FETCH_ASSOC);
    if ((int)$row['person_id']!==8 || $row['status']!=='active' || !str_ends_with($row['allowed_until'],'20:00:00')) throw new RuntimeException('Individual grant persisted incorrectly');

    $rejected=false;
    try { $command->grant('1',17,$tomorrow,'21:00','Duplicate',8); } catch (RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Duplicate active grant accepted');

    $teamDay=(new DateTimeImmutable('+2 days',new DateTimeZone('Europe/Brussels')))->format('Y-m-d');
    $teamIds=$command->grant('1',17,$teamDay,'19:30','Test ploeg');
    if (count($teamIds)!==2) throw new RuntimeException('Team grant did not expand to active team only');

    $rejected=false;
    try { $command->grant('2',17,$teamDay,'20:00','Inactive operator',8); } catch (RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Inactive operator grant accepted');

    $rejected=false;
    try { $command->grant('1',17,$teamDay,'20:00','Not on team',10); } catch (RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Inactive employee grant accepted');

    $command->revoke('1',(int)$ids[0]);
    $revoked=$db->prepare("SELECT status,revision,revoked_by FROM office_inzet_overtime_grants WHERE id=?");
    $revoked->execute([$ids[0]]);
    $state=$revoked->fetch(PDO::FETCH_ASSOC);
    if ($state['status']!=='revoked' || (int)$state['revision']!==2 || $state['revoked_by']!=='1') throw new RuntimeException('Revocation state incorrect');
    $audit=$db->prepare('SELECT action,revision FROM office_inzet_overtime_grant_audit WHERE grant_id=? ORDER BY revision');
    $audit->execute([$ids[0]]);
    $history=$audit->fetchAll(PDO::FETCH_ASSOC);
    if (count($history)!==2 || $history[0]['action']!=='grant' || $history[1]['action']!=='revoke') throw new RuntimeException('Grant/revoke audit history incomplete');

    $rejected=false;
    try { $command->revoke('2',(int)$teamIds[0]); } catch (RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Unauthorized revocation accepted');
    echo "OnSite overtime MySQL grant/revoke integration OK\\n";
} finally {
    foreach ($tables as $table) $db->exec('DROP TABLE IF EXISTS '.$table);
}
