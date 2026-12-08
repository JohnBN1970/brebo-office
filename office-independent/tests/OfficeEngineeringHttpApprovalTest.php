<?php
declare(strict_types=1);
// Isolated end-to-end HTTP regression: real Office cookie sessions and POST route.
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringMemoRepository.php';
use Brebo\Office\Engineering\OfficeEngineeringReview;
use Brebo\Office\Engineering\OfficeEngineeringMemoRepository;

$dsn = getenv('ENGINEERING_TEST_DSN');
if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) throw new RuntimeException('Isolated MariaDB DSN required');
$db = new PDO($dsn, getenv('ENGINEERING_TEST_USER') ?: '', getenv('ENGINEERING_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'engineering_ci') throw new RuntimeException('Unsafe test database');
$db->exec("CREATE TABLE office_projects (id INT PRIMARY KEY, code VARCHAR(32), title VARCHAR(128), status VARCHAR(32))");
$db->exec("CREATE TABLE office_operator_accounts (id INT PRIMARY KEY, active TINYINT NOT NULL, can_edit_crm TINYINT NOT NULL)");
$db->exec("CREATE TABLE office_project_memberships (project_id INT NOT NULL, operator_id INT NOT NULL, permission VARCHAR(16) NOT NULL)");
$db->exec("CREATE TABLE office_project_buildings (project_id INT NOT NULL, building_id INT NOT NULL)");
$db->exec("CREATE TABLE office_operator_sessions (token_hash CHAR(64) PRIMARY KEY, operator_id INT NOT NULL, expires_at DATETIME NOT NULL, revoked_at DATETIME NULL)");
$db->exec("INSERT INTO office_projects VALUES (77,'CI-77','HTTP regression','active')");
$db->exec("INSERT INTO office_operator_accounts VALUES (101,1,1),(202,1,1),(303,1,0),(404,0,1)");
$db->exec("INSERT INTO office_project_memberships VALUES (77,101,'manage'),(77,202,'manage'),(77,303,'read'),(77,404,'manage')");
$db->exec("INSERT INTO office_project_buildings VALUES (77,8)");
$tokens=[];
foreach ([101,202,303,404] as $actor) {
    $tokens[$actor]=bin2hex(random_bytes(32));
    $stmt=$db->prepare('INSERT INTO office_operator_sessions VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), NULL)');
    $stmt->execute([hash('sha256',$tokens[$actor]),$actor]);
}
$db->exec('CREATE TABLE office_buildings (id BIGINT UNSIGNED PRIMARY KEY)');
$db->exec('INSERT INTO office_buildings (id) VALUES (8)');
$repo=new OfficeEngineeringMemoRepository($db);
$memo=$repo->createDraft(OfficeEngineeringReview::draft(['project_id'=>77,'building_id'=>8],[
    ['discipline'=>'glas','question'=>'Welke glasopbouw?','source_ref'=>'plan:A']
]),'ci');
$question=(int)$db->query('SELECT id FROM office_engineering_questions LIMIT 1')->fetchColumn();
$db->prepare("UPDATE office_engineering_memos SET status='sent' WHERE id=?")->execute([$memo]);
// The answer must enter through the authenticated HTTP route, never directly via the repository.

$router=tempnam(sys_get_temp_dir(),'engineering-router-');
file_put_contents($router, "<?php \$_SERVER['HTTPS']='on'; require ".var_export(realpath(__DIR__.'/../public/office-project.php'),true).";");
$port=random_int(20000,45000);
$env=array_merge(getenv(),[
    'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>'127.0.0.1:'.$port,
    'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_TEST_ENGINEERING_ENABLED'=>'enabled',
    'OFFICE_INTAKE_PDO_DSN'=>$dsn,
    'OFFICE_INTAKE_DB_USER'=>getenv('ENGINEERING_TEST_USER') ?: '',
    'OFFICE_INTAKE_DB_PASSWORD'=>getenv('ENGINEERING_TEST_PASSWORD') ?: ''
]);
$serverLog=sys_get_temp_dir().'/engineering-http-server-'.bin2hex(random_bytes(6)).'.log';
$proc=proc_open(['php','-S','127.0.0.1:'.$port,$router],[0=>['pipe','r'],1=>['file',$serverLog,'a'],2=>['file',sys_get_temp_dir().'/engineering-http-server.log','a']],$pipes,null,$env);
if (!is_resource($proc)) throw new RuntimeException('Could not start isolated HTTP server');
$csrf=bin2hex(random_bytes(32));
$request=static function (?int $actor, array $changes=[], bool $sendCsrf=true) use ($port,$tokens,$csrf,$memo,$question): array {
    $fields=array_merge(['engineering_action'=>'approve_answer','engineering_memo_id'=>$memo,
        'engineering_question_id'=>$question,'engineering_building_id'=>8,'csrf'=>$csrf],$changes);
    $cookies=['office_project_csrf='.$csrf];
    if ($actor!==null) $cookies[]='office_test_session='.$tokens[$actor];
    if (!$sendCsrf) unset($fields['csrf']);
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/x-www-form-urlencoded\r\nCookie: ".implode('; ',$cookies)."\r\n",
        'content'=>http_build_query($fields),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5]]);
    $body=@file_get_contents('http://127.0.0.1:'.$port.'/office-test/projecten/detail?id=77',false,$ctx);
    $headers=$http_response_header ?? [];
    preg_match('/^HTTP\/\S+\s+(\d+)/',$headers[0] ?? '',$match);
    return [(int)($match[1] ?? 0),$body,$headers];
};
$assert=static function (int $expected, ?int $actor, array $changes=[], bool $sendCsrf=true) use ($request,$serverLog): void {
    [$status,$body]=$request($actor,$changes,$sendCsrf);
    if ($status!==$expected) {
        $log=is_file($serverLog) ? (string) file_get_contents($serverLog) : '';
        throw new RuntimeException("HTTP actor ".($actor??'anonymous').": expected $expected, got $status: ".substr((string)$body,0,200)." Server diagnostics: ".substr($log,-3000));
    }
};
try {
    usleep(500000);
    // Record the answer through the real HTTP route and an authenticated author session.
    $record=['engineering_action'=>'record_answer','engineering_answer'=>'Volgens leveranciersblad',
      'engineering_answer_source_ref'=>'reply:ci'];
    $assert(302,null,$record);
    $assert(403,303,$record);
    $assert(302,404,$record);
    $assert(403,101,$record,false);
    $assert(422,101,array_merge($record,['engineering_answer'=>'']));
    $assert(403,101,array_merge($record,['engineering_building_id'=>9]));
    $assert(403,101,array_merge($record,['engineering_memo_id'=>$memo+999]));
    $assert(303,101,$record);
    $assert(403,101,$record);
    $recorded=$repo->find($memo);
    $answerEvents=(int)$db->query("SELECT COUNT(*) FROM office_engineering_events WHERE event_type='answer_recorded' AND actor_operator_id='101'")->fetchColumn();
    if ($recorded['questions'][0]['status']!=='answered_pending_review' || $answerEvents!==1) throw new RuntimeException('HTTP answer recording/audit verification failed');
    $assert(302,null);
    $assert(403,101);
    $assert(403,303);
    $assert(302,404);
    $assert(403,202,[],false);
    $assert(422,202,['engineering_question_id'=>'invalid']);
    $assert(403,202,['engineering_building_id'=>9]);
    $assert(403,202,['engineering_memo_id'=>$memo+999]);
    $assert(303,202);
    $assert(403,202);
    $state=$repo->find($memo);
    $count=(int)$db->query("SELECT COUNT(*) FROM office_engineering_events WHERE event_type='answer_approved' AND actor_operator_id='202'")->fetchColumn();
    if ($state['questions'][0]['status']!=='answer_approved' || $count!==1) throw new RuntimeException('HTTP audit/state verification failed');
    echo "Engineering authenticated HTTP approval PASS\n";
} finally {
    proc_terminate($proc);
    proc_close($proc);
    @unlink($router);
    @unlink($serverLog);
}
