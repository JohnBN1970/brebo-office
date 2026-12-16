<?php
declare(strict_types=1);

/** Real controller/session/read-model regression with disposable, fictitious data. */
$dir = sys_get_temp_dir().'/office-marketing-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
$token = bin2hex(random_bytes(32));
$readerToken = bin2hex(random_bytes(32));
$db = new PDO('sqlite:'.$dir.'/fixture.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_operator_accounts (id TEXT PRIMARY KEY, username TEXT, active INTEGER, can_edit_crm INTEGER)');
$db->exec('CREATE TABLE office_operator_sessions (token_hash TEXT PRIMARY KEY, operator_id TEXT, expires_at TEXT, revoked_at TEXT)');
$db->exec("INSERT INTO office_operator_accounts VALUES ('7','Marketing CI',1,1),('8','Lezer CI',1,0)");
$stmt = $db->prepare('INSERT INTO office_operator_sessions VALUES (?, ?, ?, NULL)');
$stmt->execute([hash('sha256',$token),'7',gmdate('Y-m-d H:i:s',time()+3600)]);
$stmt->execute([hash('sha256',$readerToken),'8',gmdate('Y-m-d H:i:s',time()+3600)]);
$db->exec('CREATE TABLE office_crm_lead_sources (id INTEGER PRIMARY KEY, code TEXT, label TEXT, active INTEGER)');
$db->exec("INSERT INTO office_crm_lead_sources VALUES (1,'website','Website',1),(2,'google_ads','Google Ads',1),(3,'referral','Doorverwijzing',0)");
$db->exec('CREATE TABLE office_crm_opportunities (id INTEGER PRIMARY KEY, title TEXT, stage TEXT, status TEXT)');
$db->exec("INSERT INTO office_crm_opportunities VALUES (31,'Fictieve gevelrenovatie','won','active')");
$db->exec('CREATE TABLE office_crm_leads (id INTEGER PRIMARY KEY, source_id INTEGER, source_detail TEXT, campaign TEXT, title TEXT, description TEXT, contact_name TEXT, contact_email TEXT, owner_operator_id TEXT, stage TEXT, status TEXT, relation_id INTEGER, building_id INTEGER, converted_opportunity_id INTEGER, converted_at TEXT, received_at TEXT, created_at TEXT, updated_at TEXT)');
$insert = $db->prepare('INSERT INTO office_crm_leads (id,source_id,source_detail,campaign,title,stage,status,converted_opportunity_id,received_at) VALUES (?,?,?,?,?,?,?,?,?)');
$campaign = 'Gevel & onderhoud 2026';
foreach ([
 [11,1,'Websiteformulier',$campaign,'Fictief project: gevelonderhoud en kozijnrenovatie voor Vereniging van Eigenaars Voorbeeldstraat 100–180','qualified','active',31,'2026-03-10 09:00:00'],
 [12,2,'Advertentie',null,'Fictieve aanvraag zonder campagne','new','active',null,'2026-04-02 10:00:00'],
 [13,1,'Formulier','<script>alert(1)</script>','Fictieve junk-aanvraag','junk','active',null,'2026-05-01 11:00:00'],
 [14,1,'Websiteformulier',$campaign,'Fictieve gearchiveerde aanvraag','rejected','archived',null,'2026-06-02 12:00:00'],
] as $row) $insert->execute($row);
$db->exec('CREATE TABLE office_intake_requests (id INTEGER PRIMARY KEY, source TEXT, source_request_id TEXT, relation_id INTEGER, building_id INTEGER, building_resolution TEXT, status TEXT, received_at TEXT)');
$db->exec("INSERT INTO office_intake_requests VALUES (101,'website','CI-IN-101',NULL,NULL,'required','received','2026-03-10 08:55:00'),(102,'website','CI-IN-102',NULL,NULL,'required','received','2026-03-10 08:57:00'),(103,'website','CI-IN-103',NULL,NULL,'required','received','2026-04-02 08:00:00')");
$db->exec('CREATE TABLE office_intake_attribution (request_id INTEGER PRIMARY KEY, campaign_id INTEGER, campaign_source_code TEXT, first_touch_channel TEXT, captured_at TEXT)');
$db->exec("INSERT INTO office_intake_attribution VALUES (101,500,'gevel-2026','search','2026-03-10'),(102,500,'gevel-2026','search','2026-03-10'),(103,501,'onderhoud-2026','website','2026-04-02')");
$db->exec('CREATE TABLE office_intake_lead_links (intake_id INTEGER PRIMARY KEY, lead_id INTEGER, verified_by TEXT, verified_at TEXT)');
$db->exec("INSERT INTO office_intake_lead_links VALUES (101,11,'7','2026-03-10'),(102,11,'7','2026-03-10')");
copy($dir.'/fixture.sqlite', $dir.'/unavailable.sqlite');
$unavailable = new PDO('sqlite:'.$dir.'/unavailable.sqlite');
$unavailable->exec('DROP TABLE office_crm_leads');
$unavailable = null;
$public = realpath(__DIR__.'/../public');
$src = realpath(__DIR__.'/../src');
// Match the native router's buffer registration. In particular, do not call
// decorate() with a fabricated text/html type: the controller must emit the
// Content-Type that OfficeNavigation::register() reads from the real response.
$router = '<?php $_SERVER["HTTPS"]="on"; require_once '.var_export($src.'/Intake/OfficeNavigation.php',true).';'
    .'$case=is_string($_GET["_case"]??null)?$_GET["_case"]:"";'
    .'if($case==="disabled")putenv("OFFICE_TEST_MARKETING_ENABLED=disabled");'
    .'if($case==="schema-off")putenv("OFFICE_CRM_LEADS_SCHEMA_VERIFIED=disabled");'
    .'if($case==="login-off")putenv("OFFICE_LOGIN_ENABLED=disabled");'
    .'if($case==="read-only")putenv("OFFICE_CRM_LEADS_WRITE_ENABLED=disabled");'
    .'if($case==="deals-off")putenv("OFFICE_CRM_OPPORTUNITIES_WRITE_ENABLED=disabled");'
    .'if($case==="intake-off")putenv("OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED=disabled");'
    .'if($case==="http")$_SERVER["HTTPS"]="off";'
    .'if($case==="unavailable")putenv('.var_export('OFFICE_INTAKE_PDO_DSN=sqlite:'.$dir.'/unavailable.sqlite',true).');'
    .'\Brebo\Office\Intake\OfficeNavigation::register();'
    .'require '.var_export($public.'/office-marketing.php',true).';';
file_put_contents($dir.'/router.php', $router);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket,false);
fclose($socket);
$env = array_merge(getenv(), [
 'OFFICE_BASE_PATH'=>'/office-test', 'OFFICE_PUBLIC_HOST'=>$address,
 'OFFICE_PRIVATE_ROOT'=>dirname($public),
 'OFFICE_TEST_MARKETING_ENABLED'=>'enabled', 'OFFICE_TEST_CRM_ENABLED'=>'enabled',
 'OFFICE_CRM_AUTH_MODE'=>'session_only', 'OFFICE_CRM_SESSION_MODE'=>'enabled', 'OFFICE_LOGIN_ENABLED'=>'enabled',
 'OFFICE_CRM_LEADS_SCHEMA_VERIFIED'=>'enabled', 'OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED'=>'enabled',
 'OFFICE_CRM_OPPORTUNITIES_WRITE_ENABLED'=>'enabled',
 'OFFICE_CRM_LEADS_WRITE_ENABLED'=>'enabled', 'OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED'=>'enabled',
 'OFFICE_TEST_NAV_V2_ENABLED'=>'enabled', 'OFFICE_TEST_UI_V2_ROLLOUT_ALLOWED'=>'enabled',
 'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled', 'OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
 'OFFICE_INTAKE_PDO_DSN'=>'sqlite:'.$dir.'/fixture.sqlite', 'OFFICE_INTAKE_DB_USER'=>'', 'OFFICE_INTAKE_DB_PASSWORD'=>'',
]);
$process = proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],
 [0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$public,$env);
if (!is_resource($process)) throw new RuntimeException('Cannot start fixture server');
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$expectWorkspaceShell = static function (string $html) use ($expect): void {
 $dom = new DOMDocument();
 $previous = libxml_use_internal_errors(true);
 $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
 libxml_clear_errors();
 libxml_use_internal_errors($previous);
 $xpath = new DOMXPath($dom);
 $expect($xpath->query('//body[contains(concat(" ",normalize-space(@class)," ")," office-ui ")]')->length===1,
     'Shared CompanyControl body theme missing from real controller response');
 $expect($xpath->query('//div[@class="office-shell"]/main[@class="office-marketing-page"]')->length===1,
     'Marketing main is not inside the shared workspace shell');
 $expect($xpath->query('//nav[@aria-label="Hoofdnavigatie"]')->length===1,
     'Shared main navigation missing or duplicated');
 $expect($xpath->query('//header[@class="office-app-bar"]')->length===1,
     'Shared workspace controls missing or duplicated');
 foreach (['office-navigation.css','office-theme.css'] as $asset) {
  $expect($xpath->query('//link[@rel="stylesheet" and @href="/office-test/assets/'.$asset.'"]')->length===1,
      'Shared workspace stylesheet missing or duplicated: '.$asset);
 }
 $marketingCss='/office-test/assets/office-marketing.css?v='.substr(hash_file('sha256',__DIR__.'/../resources/office-marketing.css'),0,12);
 $expect($xpath->query('//link[@rel="stylesheet" and @href="'.$marketingCss.'"]')->length===1
     && $xpath->query('//link[@rel="stylesheet" and starts-with(@href,"/office-test/assets/office-marketing.css")]')->length===1,
     'Marketing stylesheet URL is missing, duplicated or does not carry its current content hash');
 $expect($xpath->query('//script[@src="/office-test/assets/office-theme.js"]')->length===1,
     'Real theme script missing or duplicated');
 foreach (['day','night','system'] as $theme) {
  $expect($xpath->query('//button[@data-office-mode="'.$theme.'"]')->length===1,
      'Shared theme control missing: '.$theme);
 }
};
try {
 fclose($pipes[0]);
 for ($i=0;$i<100;$i++) {
  $conn=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
  if ($conn) { fclose($conn); break; }
  usleep(50000);
 }
 $request = static function (?string $cookie, string $query='', string $method='GET', array $extra=[]) use ($address): array {
  $headers=$cookie===null?[]:['Cookie: office_test_session='.$cookie];
  $context=stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'timeout'=>5,
   'method'=>$method,'header'=>implode("\r\n", array_merge($headers,$extra))]]);
  $body=file_get_contents('http://'.$address.'/office-test/marketing?jaar=2026'.($query===''?'':'&'.$query),false,$context);
  $response=$http_response_header??[];
  preg_match('~HTTP/\S+\s+(\d+)~',$response[0]??'', $match);
  return [(int)($match[1]??0), (string)$body, $response];
 };
 [$status,$body,$headers]=$request($token);
 $expect($status===200 && str_contains($body,'office-marketing-page') && str_contains($body,'CompanyControl'),
     'Authenticated Marketing failed: '.$status.' '.substr($body,0,200));
 $expectWorkspaceShell($body);
 $expect(str_contains($body,'Fictief project:') && str_contains($body,'/office-test/crm/aanvragen/detail?id=11'),
     'Existing lead data or lead drilldown missing');
 $expect(str_contains($body,'/office-test/crm/verkoopkansen/fase?id=31'), 'Existing deal drilldown missing');
 $expect(str_contains($body,'/office-test/documenten'), 'Document workspace missing');
 $expect(!str_contains($body,'<script>alert(1)</script>') && str_contains($body,'&lt;script&gt;'), 'Campaign label not escaped');
 $expect(!str_contains($body,'volgende fase') && !str_contains($body,'wordt hier beheerd'), 'Marketing placeholders remain');
 $expect(!preg_match('/\sstyle\s*=|<style\b/i',$body), 'Static presentation is not centralized');
 $expect(str_contains(implode("\n",$headers),'no-store'), 'Marketing data must not be cached');
 [$status,$filtered]=$request($token, 'bron=website&campagne='.rawurlencode($campaign));
 $expect($status===200 && str_contains($filtered,'Fictief project:') && !str_contains($filtered,'Fictieve aanvraag zonder campagne'),
     'Exact source/campaign selection did not reach existing CRM data');
 foreach (['jaar[]=2026','jaar=10000','bron[]=website','bron=does-not-exist','campagne[]=bad','campagne=%FF','campagne='.str_repeat('x',256)] as $invalid) {
  [$status]=$request($token,$invalid);
  $expect($status===400,'Malformed filter accepted: '.substr($invalid,0,40));
 }
 foreach (['disabled','schema-off','login-off'] as $case) {
  [$status,$denied]=$request($token,'_case='.$case);
  $expect($status===503 && !str_contains($denied,'Fictief'), 'Disabled boundary leaked Marketing data');
 }
 [$status]=$request($token,'_case=http');
 $expect($status===403, 'Insecure transport accepted');
 [$status]=$request($token,'','GET',['Host: attacker.invalid']);
 $expect($status===403, 'Untrusted host accepted');
 [$status,,$headers]=$request($token,'','POST');
 $expect($status===405 && in_array('Allow: GET',$headers,true), 'Read workspace accepted a mutation');
 [$status,$readonly]=$request($token,'_case=read-only');
 preg_match('~<main class="office-marketing-page".*?</main>~s', $readonly, $readonlyMain);
 $expect($status===200 && !str_contains($readonlyMain[0]??'', '/crm/aanvragen/intake-koppelen')
     && !str_contains($readonlyMain[0]??'', '/crm/aanvragen/nieuw'), 'Write-disabled controls advertised');
 [$status,$reader]=$request($readerToken);
 $expect($status===200 && !str_contains($reader,'/crm/aanvragen/intake-koppelen'), 'CRM reader received intake write control');
 [$status,$dealsOff]=$request($token,'_case=deals-off');
 $expect($status===200 && !str_contains($dealsOff,'/crm/verkoopkansen/fase?id='), 'Unavailable Deal destination advertised');
 [$status,$intakeOff]=$request($token,'_case=intake-off');
 $expect($status===200 && !str_contains($intakeOff,'CI-IN-101'), 'Unverified intake data exposed');
 [$status,$empty]=$request($token,'jaar=2027');
 $expect($status===200 && !str_contains($empty,'Fictief project:'), 'Empty cohort contains previous-year data');
 $expectWorkspaceShell($empty);
 [$status,$missing]=$request($token,'_case=unavailable');
 $expect($status===200 && !str_contains($missing,'Fictief project:')
     && str_contains($missing,'unavailable'), 'Missing source was not shown as unavailable');
 $expectWorkspaceShell($missing);
 if (($argv[1]??'')==='--fixtures') {
  $target=$argv[2]??'';
  if ($target==='' || (!is_dir($target) && !mkdir($target,0700,true))) throw new RuntimeException('Fixture directory unavailable');
  foreach (['marketing'=>$body,'marketing-empty'=>$empty,'marketing-unavailable'=>$missing] as $name=>$html) {
   file_put_contents($target.'/'.$name.'.html',str_replace('<html','<!-- COMPANYCONTROL TEST FIXTURE: fictitious CRM only -->'."\n".'<html',$html));
  }
 }
 foreach ([null, str_repeat('x',64)] as $invalid) {
  [$status,,$headers]=$request($invalid);
  $expect($status===302 && in_array('Location: /office-test/inloggen',$headers,true),'Invalid session was not redirected');
 }
 $db->exec("UPDATE office_operator_sessions SET revoked_at='2026-01-01' WHERE operator_id='7'");
 [$status]=$request($token);
 $expect($status===302, 'Revoked session accepted');
 $db->exec("UPDATE office_operator_sessions SET revoked_at=NULL, expires_at='2000-01-01' WHERE operator_id='7'");
 [$status]=$request($token);
 $expect($status===302, 'Expired session accepted');
 $db->exec("UPDATE office_operator_accounts SET active=0 WHERE id='8'");
 [$status]=$request($readerToken);
 $expect($status===302, 'Inactive account accepted');
 echo "Marketing authenticated HTTP regression: PASS\n";
} catch (Throwable $error) {
 fwrite(STDERR, substr((string)@file_get_contents($dir.'/server.log'),-3500)."\n");
 throw $error;
} finally {
 proc_terminate($process); proc_close($process);
 $db=null;
 foreach (glob($dir.'/*') as $file) unlink($file);
 rmdir($dir);
}
