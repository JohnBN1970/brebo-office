<?php
declare(strict_types=1);
// Executed after the isolated financial fixture. No real Office credentials or HTTP host.
require_once dirname(__DIR__).'/src/Inzet/OfficeManualHoursService.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetSessionCsrf.php';
use Brebo\Office\Inzet\OfficeManualHoursService;
use Brebo\Office\Inzet\OfficeInzetSessionCsrf;
$dsn=getenv('OFFICE_INZET_TEST_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:') || !str_contains($dsn,'dbname=office_inzet_manual_ci;')) throw new RuntimeException('Disposable manual hours database required');
$db=new PDO($dsn,(string)getenv('OFFICE_INZET_TEST_USER'),(string)getenv('OFFICE_INZET_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('ALTER TABLE office_operator_accounts ADD can_edit_crm TINYINT NOT NULL DEFAULT 0');
$db->exec('CREATE TABLE office_operator_sessions (token_hash CHAR(64) PRIMARY KEY,operator_id VARCHAR(128),expires_at DATETIME,revoked_at DATETIME NULL) ENGINE=InnoDB');
$tokens=[];
foreach (['creator','reviewer','worker','outsider'] as $name) {
    $tokens[$name]=bin2hex(random_bytes(32));
    $q=$db->prepare('INSERT INTO office_operator_sessions VALUES (?,?,?,NULL)');
    $q->execute([hash('sha256',$tokens[$name]),$name,gmdate('Y-m-d H:i:s',time()+3600)]);
}
$svc=new OfficeManualHoursService($db);
$approved=$svc->create('creator',23,7,'2026-01-08','09:00','12:00',0,'HTTP approve');
$rejected=$svc->create('creator',23,7,'2026-01-09','09:00','12:00',0,'HTTP reject');
$rollback=$svc->create('creator',24,7,'2026-01-09','13:00','15:00',0,'HTTP no effective rate');
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
if (!$socket) throw new RuntimeException('Local socket not available');
$host=stream_socket_get_name($socket,false);
fclose($socket);
$secret=bin2hex(random_bytes(32));
foreach ([
    'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$host,'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled',
    'OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_INZET_MANUAL_HOURS_ENABLED'=>'enabled',
    'OFFICE_TEST_INZET_MANUAL_HOURS_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_INZET_MANUAL_HOURS_APPROVAL_ENABLED'=>'enabled',
    'OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED'=>'enabled','OFFICE_TEST_ACTUAL_LABOUR_COSTS_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_LABOUR_BUDGET_DEBIT_ENABLED'=>'disabled',
    'OFFICE_TEST_LABOUR_SHIFT_AGGREGATE_ENABLED'=>'disabled','OFFICE_TEST_INZET_CSRF_SECRET'=>$secret,
    'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>(string)getenv('OFFICE_INZET_TEST_USER'),
    'OFFICE_INTAKE_DB_PASSWORD'=>(string)getenv('OFFICE_INZET_TEST_PASSWORD')
] as $k=>$v) putenv($k.'='.$v);
$router=tempnam(sys_get_temp_dir(),'office-hours-http-');
$log=tempnam(sys_get_temp_dir(),'office-hours-log-');
if (!$router || !$log) throw new RuntimeException('Fixture temp files missing');
$route='/office-test/inzet/uren/beoordelen';
$endpoint=dirname(__DIR__).'/public/office-inzet-manual-hours-review.php';
// Loopback fixture simulates the application's trusted TLS termination only.
file_put_contents($router,'<?php if (parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)!=='.var_export($route,true).') { http_response_code(404); exit; } $_SERVER["HTTPS"]="on"; require '.var_export($endpoint,true).';');
$process=proc_open([PHP_BINARY,'-S',$host,$router],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes);
if (!is_resource($process)) throw new RuntimeException('Loopback PHP server not available');
fclose($pipes[0]);
try {
    for ($i=0;$i<100;$i++) {
        $probe=@stream_socket_client('tcp://'.$host,$errno,$error,0.1);
        if ($probe) { fclose($probe); break; }
        usleep(100000);
    }
    if ($i===100) throw new RuntimeException('Loopback PHP server did not start');
    $request=static function(string $who,int $id,string $decision,int $expected,string $mode='normal') use($host,$tokens,$secret,$route):void {
        $headers=['Content-Type: application/x-www-form-urlencoded','Origin: '.($mode==='bad-origin'?'https://other.invalid':'https://'.$host)];
        $token=$tokens[$who]??'';
        if ($token!=='') $headers[]='Cookie: office_test_session='.$token;
        $csrf=$token===''||$mode==='bad-csrf'?str_repeat('0',64):OfficeInzetSessionCsrf::token(hash('sha256',$token),$secret);
        $body=http_build_query(['registration_id'=>$id,'revision'=>1,'decision'=>$decision,'reason'=>'HTTP fixture','week'=>'2026-W02','csrf_token'=>$csrf,'reviewer'=>'reviewer']);
        $context=stream_context_create(['http'=>['method'=>$mode==='get'?'GET':'POST','header'=>implode("\r\n",$headers),'content'=>$body,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5]]);
        $result=file_get_contents('http://'.$host.$route,false,$context);
        $status=$http_response_header[0]??'';
        if ($result===false || !preg_match('/^HTTP\/\S+ '.$expected.'(?: |$)/',$status)) throw new RuntimeException('Expected HTTP '.$expected.' for '.$mode.' got '.$status.' '.substr((string)$result,0,180));
    };
    $request('reviewer',$approved,'approve',405,'get');
    $request('',$approved,'approve',401);
    $request('reviewer',$approved,'approve',403,'bad-origin');
    $request('reviewer',$approved,'approve',403,'bad-csrf');
    $request('creator',$approved,'approve',422);
    $request('worker',$approved,'approve',422);
    $request('outsider',$approved,'approve',422);
    $request('reviewer',$approved,'approve',303);
    $request('reviewer',$approved,'approve',422);
    $request('reviewer',$rejected,'reject',303);
    $request('reviewer',$rejected,'reject',422);
    $request('reviewer',$rollback,'approve',422);
    $st=$db->prepare('SELECT status FROM office_inzet_manual_hours WHERE id=?');
    foreach ([$approved=>'approved',$rejected=>'rejected',$rollback=>'pending'] as $id=>$state) {
        $st->execute([$id]);if ($st->fetchColumn()!==$state) throw new RuntimeException('Unexpected HTTP decision state');
    }
    $q=$db->prepare('SELECT c.amount_cents,h.approved_by FROM office_inzet_approved_hours h JOIN office_inzet_actual_labour_costs c ON c.approved_hours_id=h.id WHERE h.source_kind=? AND h.source_reference=?');
    $q->execute(['manual_review','manual:'.$approved.':1']);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['amount_cents']!==14250 || $row['approved_by']!=='reviewer') throw new RuntimeException('HTTP cost ledger missing or wrong');
    foreach ([$rejected,$rollback] as $id) {
        $q->execute(['manual_review','manual:'.$id.':1']);if ($q->fetch()) throw new RuntimeException('Unexpected financial posting');
    }
    echo "MANUAL_HOURS_HTTP_SESSION_CSRF_APPROVE_REJECT_ROLLBACK_OK\n";
} finally {
    proc_terminate($process);proc_close($process);
    unlink($router);unlink($log);
}
