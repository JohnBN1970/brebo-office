<?php
declare(strict_types=1);

$dir = sys_get_temp_dir().'/office-marketing-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
$db = new PDO('sqlite:'.$dir.'/fixture.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE office_operator_accounts (id TEXT PRIMARY KEY, active INTEGER, can_edit_crm INTEGER)');
$db->exec('CREATE TABLE office_operator_sessions (token_hash TEXT PRIMARY KEY, operator_id TEXT, expires_at TEXT, revoked_at TEXT)');
$db->exec("INSERT INTO office_operator_accounts VALUES ('7',1,1)");
$token = bin2hex(random_bytes(32));
$stmt = $db->prepare('INSERT INTO office_operator_sessions VALUES (?, ?, ?, NULL)');
$stmt->execute([hash('sha256',$token),'7',gmdate('Y-m-d H:i:s',time()+3600)]);
$public = realpath(__DIR__.'/../public');
// The VPS router deliberately requires a deployed release and a fixed production host.
// Exercise the Marketing controller directly in this isolated HTTP fixture.
file_put_contents($dir.'/router.php', '<?php $_SERVER["HTTPS"]="on"; require '.var_export($public.'/office-marketing.php',true).';');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket,false);
fclose($socket);
$env = array_merge(getenv(), [
 'OFFICE_BASE_PATH'=>'/office-test', 'OFFICE_PUBLIC_HOST'=>$address,
 'OFFICE_TEST_MARKETING_ENABLED'=>'enabled', 'OFFICE_CRM_AUTH_MODE'=>'session_only',
 'OFFICE_CRM_SESSION_MODE'=>'enabled', 'OFFICE_LOGIN_ENABLED'=>'enabled',
 'OFFICE_INTAKE_PDO_DSN'=>'sqlite:'.$dir.'/fixture.sqlite',
 'OFFICE_INTAKE_DB_USER'=>'', 'OFFICE_INTAKE_DB_PASSWORD'=>'',
]);
$process = proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],
 [0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$public,$env);
if (!is_resource($process)) throw new RuntimeException('Cannot start fixture server');
try {
 fclose($pipes[0]);
 for ($i=0;$i<100;$i++) {
  $conn=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
  if ($conn) { fclose($conn); break; }
  usleep(50000);
 }
 $request = static function (?string $cookie) use ($address): array {
  $context=stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'timeout'=>5,
   'header'=>$cookie===null?'':'Cookie: office_test_session='.$cookie]]);
  $body=file_get_contents('http://'.$address.'/office-test/marketing',false,$context);
  return [$http_response_header??[], $body];
 };
 [$headers,$body]=$request($token);
 if (!str_contains($headers[0]??'',' 200 ') || !is_string($body) ||
     !str_contains($body,'href="/office-test/crm/aanvragen"') || !str_contains($body,'BREBO Marketing')) {
  throw new RuntimeException('Authenticated Marketing failed: '.implode(' ', $headers).' Body: '.substr((string)$body,0,300).' Server log: '.substr((string)@file_get_contents($dir.'/server.log'),-2500));
 }
 foreach ([null, str_repeat('x',64)] as $invalid) {
  [$headers]=$request($invalid);
  if (!str_contains($headers[0]??'',' 302 ') || !in_array('Location: /office-test/inloggen',$headers,true))
   throw new RuntimeException('Anonymous or invalid session not redirected');
 }
 $db->exec("UPDATE office_operator_accounts SET active=0");
 [$headers]=$request($token);
 if (!str_contains($headers[0]??'',' 302 ')) throw new RuntimeException('Inactive account accepted');
 echo "Marketing authenticated HTTP regression: PASS\n";
} finally {
 proc_terminate($process); proc_close($process);
 $db=null;
 foreach (glob($dir.'/*') as $file) unlink($file);
 rmdir($dir);
}
