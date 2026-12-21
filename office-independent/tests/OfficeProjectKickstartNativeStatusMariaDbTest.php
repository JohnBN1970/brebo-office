<?php
declare(strict_types=1);
// Disposable central-CI MariaDB fixture: mirrors the native office_projects
// contract, which has created_at but no updated_at column.
foreach (['OfficeProjectKickstartPolicy','OfficeProjectKickstartRepository','OfficeProjectKickstartQuestionsRepository'] as $class) {
    require_once dirname(__DIR__).'/src/Project/'.$class.'.php';
}
use Brebo\Office\Project\OfficeProjectKickstartPolicy;
use Brebo\Office\Project\OfficeProjectKickstartRepository;
use Brebo\Office\Project\OfficeProjectKickstartQuestionsRepository;

$dsn = getenv('OFFICE_KICKSTART_CI_DSN');
if ($dsn !== 'mysql:host=127.0.0.1;port=3306;dbname=office_kickstart_ci;charset=utf8mb4') {
    throw new RuntimeException('Dedicated disposable CI database required');
}
$db = new PDO($dsn, getenv('OFFICE_KICKSTART_CI_USER'), getenv('OFFICE_KICKSTART_CI_PASSWORD'), [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'office_kickstart_ci'
    || (int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn() !== 0) {
    throw new RuntimeException('Expected an empty dedicated CI schema');
}
$db->exec("CREATE TABLE office_projects (id BIGINT UNSIGNED PRIMARY KEY, status VARCHAR(32), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$db->exec("CREATE TABLE office_operator_accounts (id VARCHAR(64) PRIMARY KEY, active TINYINT NOT NULL) ENGINE=InnoDB");
$db->exec("CREATE TABLE office_project_memberships (project_id BIGINT UNSIGNED NOT NULL, operator_id VARCHAR(64) NOT NULL, permission VARCHAR(32) NOT NULL, PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB");
$schema = file_get_contents(dirname(__DIR__).'/schema/office-project-kickstart.sql');
if ($schema === false) throw new RuntimeException('Kickstart schema missing');
$schema = preg_replace('/^--[^\r\n]*$/m', '', $schema);
foreach (explode(';', $schema) as $statement) {
    if (trim($statement) !== '') $db->exec($statement);
}
$db->exec("INSERT INTO office_projects (id,status) VALUES (4,'preparation'),(5,'active')");
$db->exec("INSERT INTO office_operator_accounts VALUES ('11',1),('12',1)");
$db->exec("INSERT INTO office_project_memberships VALUES (4,'11','manage'),(4,'12','manage')");
$r = new OfficeProjectKickstartRepository($db);
$q = new OfficeProjectKickstartQuestionsRepository($db);
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$reject = static function (callable $call): void {
    try { $call(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Forbidden action was accepted');
};
$status = static fn(int $id): string => (string)$db->query('SELECT status FROM office_projects WHERE id='.(int)$id)->fetchColumn();
$d = $r->createForAuthorizedProject(4,11,11,true);
$first = $q->add($d,1,11,true,'Synthetic question','Synthetic answer','Test decision',null,null,false);
$check($first['revision'] === 2 && $status(4)==='preparation', 'Draft question must save without native updated_at');
$reject(static fn()=>$q->add($d,1,11,true,'Stale','','',null,null,false));
$reject(static fn()=>$q->add($d,2,11,false,'Denied','','',null,null,false));
$items = array_fill_keys(OfficeProjectKickstartPolicy::REQUIRED_ITEMS,true);
$saved=$r->saveChecklist($d,2,11,true,$items,0);
$check($saved['revision']===3, 'Checklist revision did not advance');
$approve = static function (int $rev) use ($r,$d,$check,$reject): void {
    $r->submitForApproval($d,$rev,11,true);
    $first=$r->approve($d,$rev,11,true,'approve');
    $check($first['status']==='awaiting_second_approval', 'Independent approval must remain required');
    $reject(static fn()=>$r->approve($d,$rev,11,true,'approve'));
    $second=$r->approve($d,$rev,12,true,'approve');
    $check($second['status']==='released', 'Approved dossier not released');
};
$approve(3);
$r->startExecution($d,3,11,true);
$check($status(4)==='active' && $status(5)==='active', 'Execution must update only target project');
$second=$q->add($d,3,11,true,'Synthetic revision','Reviewed','Test change',null,null,false);
$check($second['revision']===4 && $status(4)==='preparation' && $status(5)==='active', 'Question must revoke execution only on target project');
$reject(static fn()=>$r->assertReleased(4,'project',0));
$approve(4);
$r->startExecution($d,4,11,true);
$items['werkinstructie']=false;
$changed=$r->saveChecklist($d,4,11,true,$items,0);
$check($changed['revision']===5 && $status(4)==='preparation' && $status(5)==='active', 'Checklist mutation must revoke stale execution');
$reject(static fn()=>$r->assertReleased(4,'project',0));
$check((int)$db->query('SELECT COUNT(*) FROM office_project_start_questions')->fetchColumn()===2, 'Question persistence or rollback mismatch');
$check((int)$db->query("SELECT COUNT(*) FROM office_project_start_events WHERE event_type='kickstart_question_added'")->fetchColumn()===2, 'Immutable question audit missing');
$check((int)$db->query("SELECT COUNT(*) FROM office_project_start_events WHERE event_type='checklist_updated'")->fetchColumn()===2, 'Immutable checklist audit missing');
$check((int)$db->query("SELECT COUNT(*) FROM office_project_start_events WHERE event_type='execution_started'")->fetchColumn()===2, 'Immutable execution audit missing');
echo "KICKSTART_NATIVE_PROJECT_STATUS_MARIADB=PASS\n";
