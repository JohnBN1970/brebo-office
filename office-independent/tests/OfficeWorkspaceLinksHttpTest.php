<?php
declare(strict_types=1);

/** Real home/building handlers with isolated sessions; no production or external services. */
$dir=sys_get_temp_dir().'/office-workspace-http-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$db=new PDO('sqlite:'.$dir.'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
  CREATE TABLE office_module_permissions(operator_id INTEGER,module VARCHAR(32),permission VARCHAR(32));
INSERT INTO office_module_permissions VALUES (17,'crm','read_all'),(17,'crm','edit');
CREATE TABLE office_operator_sessions(token_hash TEXT PRIMARY KEY,operator_id TEXT,expires_at TEXT,revoked_at TEXT);
  CREATE TABLE office_projects(id INTEGER PRIMARY KEY,code TEXT,title TEXT,status TEXT);
  CREATE TABLE office_project_memberships(operator_id INTEGER,project_id INTEGER,permission TEXT);
  CREATE TABLE office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,active INTEGER);
  CREATE TABLE office_project_buildings(project_id INTEGER,building_id INTEGER);
  CREATE TABLE office_building_register_grants(building_id INTEGER,operator_id INTEGER);
  INSERT INTO office_operator_accounts VALUES(17,1,1),(18,1,1);
CREATE TABLE office_test_site_administrators(operator_id INTEGER PRIMARY KEY);
INSERT INTO office_test_site_administrators VALUES(17);

  INSERT INTO office_projects VALUES(101,'FICT-101','Toegestaan <project>','active'),(102,'FICT-102','Verborgen projectnaam','active');
  INSERT INTO office_project_memberships VALUES(17,101,'read'),(18,102,'manage');
  INSERT INTO office_buildings VALUES(11,'Gedeeld <gebouw>','Teststraat 11','1234 AB','Testplaats',1),(12,'Verborgen gebouw','Teststraat 12','1234 AB','Testplaats',1),(13,'Registergebouw','Teststraat 13','1234 AB','Testplaats',1);
  INSERT INTO office_project_buildings VALUES(101,11),(102,11),(102,12),(102,13);
  INSERT INTO office_building_register_grants VALUES(13,17);");
// Fictitious Mail fixture. Neither SMTP nor any real mailbox is used.
$db->exec("CREATE TABLE office_mail_mailboxes(id INTEGER PRIMARY KEY,address TEXT,label TEXT,mailbox_type TEXT,active INTEGER,owner_operator_id TEXT);
  CREATE TABLE office_mail_mailbox_access(mailbox_id INTEGER,operator_id TEXT,can_read INTEGER);
  CREATE TABLE office_mail_messages(id INTEGER PRIMARY KEY,mailbox_id INTEGER,sender TEXT,recipient TEXT,subject TEXT,received_at TEXT,body_text TEXT,classification_status TEXT);
  CREATE TABLE office_mail_board_routes(message_id INTEGER PRIMARY KEY,module_key TEXT,suggested_module TEXT,suggestion_reason TEXT);
  CREATE TABLE office_mail_attachments(id INTEGER PRIMARY KEY,message_id INTEGER,filename TEXT,content_type TEXT,byte_size INTEGER,sha256 TEXT,private_storage_key TEXT);
  INSERT INTO office_mail_mailboxes VALUES(1,'inbox@example.invalid','Verzamelbox','functional',1,NULL),(2,'priv@example.invalid','Verborgen account','personal',1,'18');
  INSERT INTO office_mail_mailbox_access VALUES(1,'17',1);
  INSERT INTO office_mail_messages VALUES(71,1,'supplier@example.invalid','inbox@example.invalid','Factuur <proef>','2026-12-12 10:00:00','Fictieve factuurtekst & controle.','new'),(72,2,'other@example.invalid','priv@example.invalid','Verborgen privemail','2026-12-12 10:01:00','Verborgen inhoud.','new');
  INSERT INTO office_mail_board_routes VALUES(71,'nieuw','finance','Fictief voorstel');");
$token=bin2hex(random_bytes(32));
$q=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
$q->execute([hash('sha256',$token),'17',gmdate('Y-m-d H:i:s',time()+3600)]);
$root=realpath(__DIR__.'/..');
$router='<?php $_SERVER["HTTPS"]="on"; $path=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); '
  .'$routes=["/office-test/"=>"office-home.php","/office-test/gebouwen"=>"office-buildings.php","/office-test/documenten"=>"office-documents.php","/office-test/documenten/nieuw"=>"office-documents.php","/office-test/calculatie/start"=>"office-calc-crm-start.php","/office-test/crm/verkoopkansen"=>"office-crm-opportunities.php","/office-test/projecten"=>"office-projects.php","/office-test/email"=>"office-email.php","/office-test/projecten/onsite-meldingen"=>"office-onsite-project-reports.php","/office-test/projecten/werkpakketten"=>"office-onsite-work-package-management.php"]; '
  .'if(!isset($routes[$path])){http_response_code(404);exit;} '
  .'if(in_array($path,["/office-test/projecten/onsite-meldingen","/office-test/projecten/werkpakketten"],true)){putenv("OFFICE_PUBLIC_HOST=office-test.brebobv.nl");foreach(["OFFICE_ONSITE_SCHEMA_VERIFIED","OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED","OFFICE_TEST_ONSITE_WORKPACKAGES_SCHEMA_VERIFIED","OFFICE_TEST_ONSITE_WORKPACKAGES_ENABLED","OFFICE_TEST_ONSITE_REPORTS_SCHEMA_VERIFIED","OFFICE_TEST_ONSITE_REPORTS_ENABLED"] as $flag)putenv($flag."=enabled");} '
  .'if($path==="/office-test/projecten"){putenv("OFFICE_TEST_INZET_SHIFTS_ENABLED=enabled");putenv("OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED=enabled");putenv("OFFICE_TEST_INZET_SHIFT_FORM_PREVIEW=enabled");putenv("OFFICE_TEST_INZET_SHIFT_WRITE_ENABLED=disabled");putenv("OFFICE_ONSITE_SCHEMA_VERIFIED=disabled");putenv("OFFICE_TEST_INZET_CLOSED_HOLIDAYS=");} '
  .'if(in_array($path,["/office-test/","/office-test/crm/verkoopkansen"],true)){putenv("OFFICE_LOGIN_ENABLED=enabled");putenv("OFFICE_QUOTATIONS_SCHEMA_VERIFIED=enabled");putenv("OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED=enabled");} '
  .'if($path==="/office-test/calculatie/start"){putenv("OFFICE_CALC_CRM_DRAFT_LAUNCH_ENABLED=enabled");putenv("OFFICE_CALC_CRM_SCHEMA_VERIFIED=enabled");putenv("OFFICE_CRM_DEAL_MULTI_CALC_SCHEMA_VERIFIED=enabled");} '
  .'if($path==="/office-test/email"){putenv("OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED=enabled");putenv("OFFICE_MAIL_BOARD_SCHEMA_VERIFIED=enabled");putenv("OFFICE_MAIL_BOARD_CSRF_SECRET=fictitious-local-fixture-key-32-chars");putenv("OFFICE_MAIL_STATES_SCHEMA_VERIFIED=disabled");putenv("OFFICE_MAIL_DRAFTS_SCHEMA_VERIFIED=disabled");putenv("OFFICE_TEST_MAIL_CONTEXT_LINKS_ENABLED=disabled");putenv("OFFICE_MAIL_OUTBOUND_ENABLED=disabled");putenv("OFFICE_MAIL_TRANSPORT_ENABLED=disabled");putenv("OFFICE_TEST_CRM_ENABLED=disabled");putenv("OFFICE_NATIVE_PROJECTS_ENABLED=disabled");putenv("OFFICE_TEST_AI_PROPOSALS_ENABLED=enabled");putenv("OFFICE_TEST_AI_MAIL_ENABLED=enabled");putenv("OFFICE_TEST_AI_MAIL_PRIVACY_VERIFIED=enabled");putenv("OFFICE_TEST_AI_MAIL_PDF_ENABLED=disabled");putenv("OFFICE_INTEGRATION_SHARED_SECRET=");putenv("DOCUMENT_EXTRACTION_TOKEN=");putenv("BREBO_DOCUMENT_EXTRACTION_ENDPOINT=");} '
  .'require '.var_export($root.'/src/Intake/OfficeNavigation.php',true).'; '
  .'\\Brebo\\Office\\Intake\\OfficeNavigation::register(); '
  .'require '.var_export($root.'/public/',true).'.$routes[$path];';
file_put_contents($dir.'/router.php',$router);
$socket=stream_socket_server('tcp://127.0.0.1:0');
$address=stream_socket_get_name($socket,false);
fclose($socket);
$env=array_merge(getenv(),[
  'OFFICE_AGENDA_HTTP_FIXTURE'=>'isolated','OFFICE_TEST_INZET_CSRF_SECRET'=>bin2hex(random_bytes(32)),
  'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$address,'OFFICE_PRIVATE_ROOT'=>$root,
  'OFFICE_CRM_SESSION_MODE'=>'enabled','OFFICE_INTAKE_PDO_DSN'=>'sqlite:'.$dir.'/fixture.sqlite',
  'OFFICE_INTAKE_DB_USER'=>'','OFFICE_INTAKE_DB_PASSWORD'=>'',
  'OFFICE_TEST_NAV_V2_ENABLED'=>'enabled','OFFICE_TEST_CRM_ENABLED'=>'enabled','OFFICE_CRM_AUTH_MODE'=>'session_only',
  'OFFICE_CRM_LEADS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED'=>'enabled','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'=>'enabled','OFFICE_BUILDING_CREATE_ENABLED'=>'disabled',
  'OFFICE_BUILDING_BAG_SCHEMA_VERIFIED'=>'disabled','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED'=>'disabled',
  'OFFICE_TEST_CL204_OPNAMES_READ_ENABLED'=>'disabled','OFFICE_TEST_CL204_OPNAMES_WRITE_ENABLED'=>'disabled',
  'OFFICE_TEST_REPORT_STUDIO_ENABLED'=>'enabled','OFFICE_TEST_REPORT_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_TEST_PROJECTMANAGER_ENABLED'=>'enabled',
  'OFFICE_LOGIN_ENABLED'=>'disabled','OFFICE_FINANCE_ENABLED'=>'disabled','OFFICE_RECENT_WORK_ENABLED'=>'disabled',
  'OFFICE_INZET_IMPORT_REVIEW_ENABLED'=>'disabled','OFFICE_PERSONAL_DASHBOARD_ENABLED'=>'disabled',
]);
$process=proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$root,$env);
if(!is_resource($process))throw new RuntimeException('Cannot start workspace fixture server');
$must=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
try{
  fclose($pipes[0]);
  for($i=0;$i<100;$i++){
    $connection=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
    if($connection){fclose($connection);break;}
    usleep(50000);
  }
  $request=static function(string $path,?string $cookie,string $hostOverride='',?array $post=null,?string $origin=null)use($address):array{
    $options=['ignore_errors'=>true,'follow_location'=>0,'timeout'=>5,
      'header'=>implode("\r\n",array_filter([$cookie===null?'':'Cookie: office_test_session='.$cookie,$hostOverride===''?'':'Host: '.$hostOverride,
        $post===null?'':'Content-Type: application/x-www-form-urlencoded',$origin===null?'':'Origin: '.$origin]))];
    if($post!==null){$options['method']='POST';$options['content']=http_build_query($post);}
    $context=stream_context_create(['http'=>$options]);
    $body=file_get_contents('http://'.$address.$path,false,$context);
    preg_match('/\s(\d{3})\s/',$http_response_header[0]??'',$match);
    return [(int)($match[1]??0),(string)$body,$http_response_header??[]];
  };
  // Real OnSite handlers: SQLite deliberately fails the MySQL scope guard.
  // No report/package writes are possible in this fixture. Check the actual
  // response policy and ensure the strict Origin guard still fails closed.
  foreach ([
    '/office-test/projecten/onsite-meldingen?id=101'=>'OnSite-meldingen tijdelijk niet beschikbaar.',
    '/office-test/projecten/werkpakketten?id=101'=>'Werkpakketten tijdelijk niet beschikbaar.',
  ] as $route=>$unavailable) {
    [$status,$body,$headers]=$request($route,null,'office-test.brebobv.nl');
    $must($status===503&&$body===$unavailable,'OnSite GET did not reach isolated DB guard: '.$route);
    $policies=array_values(array_filter($headers,static fn($h)=>stripos($h,'Referrer-Policy:')===0));
    $must(count($policies)===1&&strtolower(trim($policies[0]))==='referrer-policy: same-origin','OnSite form suppresses legitimate Origin: '.$route);
    $must(str_contains(implode(' ',$headers),"form-action 'self'"),'OnSite form CSP weakened: '.$route);
    foreach ([null,'null','https://foreign.example.invalid','https://office-test.brebobv.nl.evil.invalid','http://office-test.brebobv.nl'] as $origin) {
      [$status,$body]=$request($route,null,'office-test.brebobv.nl',['csrf'=>'invalid'],$origin);
      $must($status===403&&$body==='Ongeldige oorsprong.','OnSite accepted missing/null/foreign Origin: '.$route);
    }
    [$status,$body]=$request($route,null,'office-test.brebobv.nl',['csrf'=>'invalid'],'https://office-test.brebobv.nl');
    $must($status===503&&$body===$unavailable,'Legitimate same-origin POST did not reach isolated DB guard: '.$route);
  }
  echo "ONSITE_FORM_ORIGIN_HTTP_CONTRACT=PASS\n";
  [$status,$body,$headers]=$request('/office-test/?onsite_notifications=1',null);
  $must($status===401&&json_decode($body,true)===['available'=>false],'Anonymous notification feed must not leak project information');
  [$status,$body,$headers]=$request('/office-test/?onsite_notifications=1',$token);
  $must($status===503&&json_decode($body,true)===['available'=>false]
    &&str_contains(strtolower(implode(' ',$headers)),'no-store'),'Notification feed must fail closed on non-Office-test database/host');
  echo "ONSITE_NOTIFICATION_HTTP_GUARD=PASS\n";
  [$status,$home,$headers]=$request('/office-test/',$token);
  $must($status===200&&str_contains($home,'</html>'),'Authenticated home did not render completely');
  $must(str_contains($home,'<h1>Welkom in CompanyControl</h1>')&&str_contains($home,'href="/office-test/assets/office-home.css"'),'Home branding or external styling missing');
  $must(str_contains(implode(' ',$headers),"style-src 'self'")&&!str_contains($home,'<style>'),'Home CSP or inline styling regressed');
  $must(substr_count($home,'<h2>Mijn projecten</h2>')===1,'Home repeats the project KPI');
  $must(substr_count($home,'data-commercial-kpi=')===4&&str_contains($home,'data-commercial-kpi="leads" data-data-state="unavailable"'),'Commercial cards missing or absent source displayed as zero');
  $must(str_contains($home,'Toegestaan &lt;project&gt;')&&!str_contains($home,'Verborgen projectnaam'),'Home project visibility or escaping failed');
  foreach(['/office-test/gebouwen','/office-test/calculatie','/office-test/crm/relaties']as$url)$must(str_contains($home,'href="'.$url.'"'),'Home lost existing entrypoint '.$url);
  foreach(['/office-test/crm/bedrijven','/office-test/calculatie-offertes','/office-test/informatie']as$url)$must(!str_contains($home,'href="'.$url.'"'),'Home advertises an unavailable destination');

  // Personal greeting uses the own active personnel link; never a requested/other account name.
  $db->exec("CREATE TABLE office_inzet_people(id INTEGER PRIMARY KEY,display_name TEXT,active INTEGER);
    CREATE TABLE office_account_personnel_links(operator_id INTEGER PRIMARY KEY,person_id INTEGER UNIQUE);
    INSERT INTO office_inzet_people VALUES(701,'Fictief<&> Voorbeeld',1),(702,'VerborgenNaam Voorbeeld',1);
    INSERT INTO office_account_personnel_links VALUES(17,701),(18,702);");
  [$greetingStatus,$personalHome]=$request('/office-test/?operator_id=18',$token);
  $must($greetingStatus===200&&str_contains($personalHome,'<h1>Welkom in CompanyControl, Fictief&lt;&amp;&gt;</h1>')
    &&!str_contains($personalHome,'VerborgenNaam'),'Personal greeting must use own active profile and escape its given name');
  $db->exec('UPDATE office_inzet_people SET active=0 WHERE id=701');
  [$greetingStatus,$inactiveHome]=$request('/office-test/',$token);
  $must($greetingStatus===200&&str_contains($inactiveHome,'<h1>Welkom in CompanyControl</h1>'),'Inactive profile must use generic greeting');
  $db->exec('DROP TABLE office_account_personnel_links; DROP TABLE office_inzet_people;');
  echo "HOME_PERSONAL_GREETING_HTTP_CONTRACT=PASS\n";

  [$mailStatus,$mailInbox]=$request('/office-test/email',$token);
  $must($mailStatus===200&&str_contains($mailInbox,'office-mail-page')&&str_contains($mailInbox,'Factuur &lt;proef&gt;'),'Authorized native Mail inbox fixture missing');
  $must(!str_contains($mailInbox,'Verborgen privemail')&&!str_contains($mailInbox,'Verborgen account')&&!str_contains($mailInbox,'<style>'),'Mailbox ACL or external CSS contract failed');
  [$mailStatus,$mailReader]=$request('/office-test/email?inspect_mail=71',$token);
  $must($mailStatus===200&&str_contains($mailReader,'Fictieve factuurtekst &amp; controle.')&&str_contains($mailReader,'mail-reading'),'Authorized native Mail reader fixture missing');
  [$mailStatus,$privateReader]=$request('/office-test/email?inspect_mail=72',$token);
  $must($mailStatus===200&&!str_contains($privateReader,'Verborgen inhoud.')&&!str_contains($privateReader,'Verborgen privemail'),'Private direct selection leaked');
  $must(str_contains($mailReader,'Lees en herken')&&str_contains($mailReader,'business_confirmation')&&!str_contains($privateReader,'Lees en herken'),'Explicit AI action shown outside authorized reader');
  $must(preg_match('/name="csrf" value="([a-f0-9]{64})"/',$mailReader,$mailToken)===1,'Mail AI CSRF field missing');
  $aiPost=['action'=>'mail_ai_preview','csrf'=>$mailToken[1],'message_id'=>'71','business_confirmation'=>'1','attachment_id'=>''];
  $must($request('/office-test/email',$token,'',$aiPost,'https://foreign.example.invalid')[0]===403,'Foreign AI request accepted');
  $must($request('/office-test/email',$token,'',array_replace($aiPost,['csrf'=>'invalid']),'https://'.$address)[0]===403,'Missing AI CSRF accepted');
  $must($request('/office-test/email',$token,'',array_replace($aiPost,['business_confirmation'=>'0']),'https://'.$address)[0]===422,'Missing explicit confirmation accepted');
  $must($request('/office-test/email',$token,'',array_replace($aiPost,['message_id'=>'72']),'https://'.$address)[0]===403,'Private AI POST accepted');
  $must($request('/office-test/email',$token,'',array_replace($aiPost,['attachment_id'=>'99']),'https://'.$address)[0]===403,'Disabled PDF AI request accepted');
  // No positive HTTP request calls the live provider; the domain fixture tests the positive path with fake transports.
  if(($argv[1]??null)==='--fixtures'&&isset($argv[2])){
    if(!is_dir($argv[2])&&!mkdir($argv[2],0700,true))throw new RuntimeException('Cannot create mail browser fixture directory');
    foreach(['mail-inbox'=>$mailInbox,'mail-reader'=>$mailReader] as $name=>$html){
      $fixture=str_replace('</head>','<!-- COMPANYCONTROL TEST FIXTURE: isolated authorized Mail --></head>',$html);
      $must(file_put_contents($argv[2].'/'.$name.'.html',$fixture)!==false,'Cannot write Mail browser fixture');
    }
  }

  [$status,$building]=$request('/office-test/gebouwen?id=11',$token);
  $must($status===200&&str_contains($building,'</html>'),'Authorized building did not render completely');
  $must(str_contains($building,'Gedeeld &lt;gebouw&gt;')&&str_contains($building,'Toegestaan &lt;project&gt;'),'Building/project labels must be escaped');
  $must(str_contains($building,'href="/office-test/projecten/detail?id=101"')&&str_contains($building,'id=101&amp;tab=gebouwen'),'Building lost project return links');
  $must(!str_contains($building,'Verborgen projectnaam')&&!str_contains($building,'id=102'),'Shared building exposed another project');
  $must(str_contains($building,'<dt>Actieve zones</dt><dd>Niet beschikbaar</dd>'),'Missing zone source displayed as zero');
  $must(str_contains($building,'<section id="werkbanken"')&&!str_contains($building,'href="/office-test/onderhoud?building_id=11"'),'Unready maintenance cannot advertise launch');
  require_once $root.'/src/Maintenance/OfficeMaintenanceSchema.php';
  foreach(\Brebo\Office\Maintenance\OfficeMaintenanceSchema::statements('sqlite') as $sql)$db->exec($sql);
  [$status,$building]=$request('/office-test/gebouwen?id=11',$token);
  $must($status===200,'Ready building workbench overview did not render');
  $must(substr_count($building,'href="/office-test/onderhoud?building_id=11"')===1,'Exactly one contextual MJOP launch');
  $must(preg_match('~<nav class="office-dossier-nav office-building-tabs"[^>]*>.*?</nav>~s',$building,$tabMatch)===1&&!str_contains($tabMatch[0],'/office-test/onderhoud'),'MJOP remains outside building tabs');
  $must(preg_match('~<section id="werkbanken"[^>]*>.*?</section>~s',$building,$workbenchMatch)===1
      &&str_contains($workbenchMatch[0],'Werkbanken bij dit gebouw')
      &&str_contains($workbenchMatch[0],'href="/office-test/onderhoud?building_id=11" target="_blank" rel="noopener"')
      &&str_contains($building,'<section id="projecten">'),'Project and workbench blocks with authorized standalone link');
  [$status,$buildingDetails]=$request('/office-test/gebouwen?id=11&tab=projecten',$token);
  $must($status===200&&str_contains($buildingDetails,'<section id="projecten">')&&!str_contains($buildingDetails,'<section id="werkbanken"')
      &&!str_contains($buildingDetails,'href="/office-test/onderhoud?building_id=11"'),'Project tab retained; workbench shown only on overview');
  $db->exec('CREATE TABLE office_building_zones(id INTEGER PRIMARY KEY,building_id INTEGER,active INTEGER)');
  [$status,$building]=$request('/office-test/gebouwen?id=11',$token);
  $must($status===200&&str_contains($building,'<dt>Actieve zones</dt><dd>0</dd>'),'Confirmed empty zone register lost its real zero');

  [$status,$building]=$request('/office-test/gebouwen?id=13',$token);
  $must($status===200&&str_contains($building,'Registergebouw'),'Standalone register grant lost');
  $must(str_contains($building,'geen gekoppelde projecten waarvoor je toegang hebt')&&!str_contains($building,'Verborgen projectnaam'),'Building grant incorrectly granted project access');
  $must(str_contains($building,'href="/office-test/onderhoud?building_id=13"')&&!str_contains($building,'href="/office-test/onderhoud?building_id=11"'),'Register building has its own contextual launch, no arbitrary project selection');
  [$status,$body]=$request('/office-test/gebouwen?id=12',$token);
  $must($status===404&&!str_contains($body,'Verborgen gebouw'),'Unauthorized building leaked');

  [$status,$documents]=$request('/office-test/documenten?view=reports',$token);
  $must($status===200&&str_contains($documents,'<h1>Rapportages</h1>'),'Reports landing must offer a usable project picker');
  $must(str_contains($documents,'Toegestaan &lt;project&gt;')&&!str_contains($documents,'Verborgen projectnaam'),'Documents picker leaked a project');
  $must(str_contains($documents,'/office-test/rapportagestudio?context=project&amp;id=101')&&!str_contains($documents,'href="/office-test/rapportagestudio"'),'Report links lost their required context');
  [$status,$manager]=$request('/office-test/documenten?view=projectmanager',$token);
  $must($status===200&&str_contains($manager,'<h1>Projectmanager</h1>'),'Projectmanager landing missing');
  $must(str_contains($manager,'Toegestaan &lt;project&gt;')&&!str_contains($manager,'Verborgen projectnaam'),'Projectmanager picker leaked a project');
  $must(str_contains($manager,'href="/office-test/projecten/projectmanager?id=101"')&&!str_contains($manager,'id=102'),'Projectmanager lost authorized context');
  $must(str_contains($manager,'name="view" value="projectmanager"'),'Projectmanager search lost workbench context');
  $must(str_contains($manager,'aria-current="page" href="/office-test/documenten?view=projectmanager"'),'Projectmanager menu selection lost');
  [$status,$manager]=$request('/office-test/documenten?view=projectmanager&q=Verborgen',$token);
  $must($status===200&&str_contains($manager,'Geen toegankelijke projecten gevonden')&&!str_contains($manager,'Verborgen projectnaam'),'Projectmanager search leaked project');
  [$status,$manager,$headers]=$request('/office-test/documenten?view=projectmanager&project_id=101',$token);
  $must($status===302&&str_contains(implode(' ',$headers),'Location: /office-test/projecten/projectmanager?id=101'),'Projectmanager selection lost redirect');
  [$status,$manager]=$request('/office-test/documenten?view=projectmanager&project_id=102',$token);
  $must($status===404&&!str_contains($manager,'Verborgen'),'Projectmanager picker bypassed ACL');
  [$status,$manager]=$request('/office-test/documenten?view=projectmanager',null);
  $must($status===302,'Anonymous Projectmanager picker accessible');
  [$status,$documents]=$request('/office-test/documenten?project_id=101',$token);
  $must($status===200&&str_contains($documents,'Gedeeld &lt;gebouw&gt;')&&str_contains($documents,'href="/office-test/gebouwen?id=11"'),'Project documents lost building context');
  $must(str_contains($documents,'/office-test/projecten/projectmanager?id=101'),'Projectmanager connection missing');
  $must(str_contains($documents,'/office-test/assets/office-documents.css')&&!str_contains($documents,'<style>'),'Document page styling not external');
  [$status,$documents]=$request('/office-test/documenten/nieuw?project_id=101',$token);
  $must($status===200&&str_contains($documents,'Rapportage maken of openen'),'New-document entrypoint remains unusable');
  [$status,$documents]=$request('/office-test/documenten?building_id=11',$token);
  $must($status===200&&str_contains($documents,'Toegestaan &lt;project&gt;')&&!str_contains($documents,'Verborgen projectnaam'),'Building document scope leaked a project');
  [$status,$documents]=$request('/office-test/documenten?building_id=13',$token);
  $must($status===200&&str_contains($documents,'geen projecten gekoppeld die je kunt openen')&&!str_contains($documents,'Verborgen projectnaam'),'Building grant leaked document/project access');
  [$status,$documents]=$request('/office-test/documenten?q=Verborgen',$token);
  $must($status===200&&str_contains($documents,'Geen toegankelijke projecten gevonden')&&!str_contains($documents,'Verborgen projectnaam'),'Document search bypasses project access');
  foreach(['/office-test/documenten?project_id=102','/office-test/documenten?project_id=102&operator_id=18','/office-test/documenten?building_id=12','/office-test/documenten?project_id=101&building_id=13']as$path){
    [$status,$body]=$request($path,$token);$must($status===404&&!str_contains($body,'Verborgen'),'Documents accepted forbidden or unrelated context');
  }
  foreach(['/office-test/documenten?project_id=-1','/office-test/documenten?project_id[]=101','/office-test/documenten?building_id[]=11','/office-test/documenten?q[]=x']as$path){
    [$status]=$request($path,$token);$must($status===400,'Documents accepted malformed context');
  }
  [$status]=$request('/office-test/documenten',$token,'invalid.example');
  $must($status===403,'Documents accepted another host');

  // Exercise the real calculation start GET, using the same router decorator and
  // a disposable dataset with two numbered calculations and an existing offer.
  // This is a layout/read acceptance; POST business logic is tested elsewhere.
  $db->exec("CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,title TEXT,revision INTEGER,stage TEXT,status TEXT);
    CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,created_by INTEGER,project_id INTEGER,calculation_id INTEGER);
    CREATE TABLE office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER);
    CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_calculation_id INTEGER,status TEXT);
    CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT NOT NULL DEFAULT 'draft');
    CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,status TEXT);
    CREATE TABLE office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,draft_id INTEGER);
    CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER);
    INSERT INTO office_crm_opportunities VALUES(201,'FICTIEVE calculatie <Deal>',1,'negotiation','open');
    INSERT INTO office_calc_crm_drafts VALUES(301,201,1,17,NULL,401),(302,201,1,17,NULL,402);
    INSERT INTO office_order_number_series VALUES(2,401),(8,402);
    INSERT INTO calculations VALUES(501,401,'draft'),(502,402,'draft');
    INSERT INTO calculation_versions VALUES(601,501,1,'draft'),(602,502,1,'draft'),(603,501,2,'external_history');
    INSERT INTO office_quotations VALUES(701,'draft');
    INSERT INTO office_quotation_budget_bindings VALUES(701,1,302);
    INSERT INTO office_order_quotation_numbers VALUES(701,1,8,1);");
  [$status,$start,$headers]=$request('/office-test/calculatie/start?opportunity_id=201',$token);
  $must($status===200&&str_contains($start,'FICTIEVE calculatie &lt;Deal&gt;'),'Real Deal calculation start did not render');
  $must(str_contains($start,'<body class="office-ui">')&&str_contains($start,'</main></div></body></html>'),'Deal Calc lost the central body and shell');
  $must(substr_count($start,'class="office-shell"')===1&&substr_count($start,'class="office-app-bar"')===1,'Deal Calc shell or app bar missing/duplicated');
  $must(preg_match('~<head>.*office-theme\.css.*</head>~s',$start)===1&&!str_contains($start,'<style>'),'Deal Calc lost external head assets');
  $csp=implode(' ',$headers);
  $must(str_contains($csp,"style-src 'self'")&&str_contains($csp,"script-src 'self'")&&str_contains($csp,"img-src 'self'")&&!str_contains($csp,"'unsafe-inline'"),'Deal Calc CSP blocks shared assets or allows unsafe inline');
  foreach(['C-000002-01','C-000008-01','O-000008-01','/office-test/calculatie?draft_id=301','/office-test/calculatie?draft_id=302','+ Nieuwe calculatie'] as $expected){
    $must(str_contains($start,$expected),'Deal Calc lost existing list or action: '.$expected);
  }
  $must(!str_contains($start,'C-000002-02'),'Historical external version must not replace the active calculation number');
  $must(!str_contains($start,'href="/office-test/crm/aanvragen/nieuw"'),'Old lead action remains in main navigation');
  [$status]=$request('/office-test/calculatie/start?opportunity_id=201',null);
  $must($status===403,'Anonymous Deal Calc start unexpectedly accessible');
  if (($argv[1]??null)==='--fixtures' && isset($argv[2])) {
    $fixtureDir=$argv[2];
    if(!is_dir($fixtureDir)&&!mkdir($fixtureDir,0700,true))throw new RuntimeException('Cannot create workspace browser fixture directory');
    $fixture=str_replace('</head>','<!-- COMPANYCONTROL TEST FIXTURE: isolated SQLite Deal and calculations --></head>',$start);
    $must(file_put_contents($fixtureDir.'/calc-start.html',$fixture)!==false,'Cannot write calculation start browser fixture');
  }

  // Complete the existing isolated Deal fixture and read the actual management row.
  $db->exec("CREATE TABLE office_crm_relations(id INTEGER PRIMARY KEY,display_name TEXT);
    INSERT INTO office_crm_relations VALUES(1,'Fictieve relatie');
    ALTER TABLE office_crm_opportunities ADD COLUMN relation_id INTEGER;
    ALTER TABLE office_crm_opportunities ADD COLUMN next_action TEXT;
    ALTER TABLE office_crm_opportunities ADD COLUMN next_action_at TEXT;
    UPDATE office_crm_opportunities SET relation_id=1;
    INSERT INTO office_crm_opportunities(id,title,revision,stage,status,relation_id) VALUES(202,'Afgesloten deal',1,'won','closed',1);
    CREATE TABLE office_crm_leads(id INTEGER PRIMARY KEY,status TEXT,stage TEXT,converted_opportunity_id INTEGER);
    INSERT INTO office_crm_leads VALUES(1,'active','new',NULL),(2,'active','contacted',NULL);
    CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER);
    INSERT INTO office_calc_crm_drafts VALUES(303,201,1,18,NULL,403);
    ALTER TABLE office_quotations ADD COLUMN opportunity_id INTEGER;
    ALTER TABLE office_quotations ADD COLUMN title TEXT;
    ALTER TABLE office_quotations ADD COLUMN version INTEGER;
    UPDATE office_quotations SET opportunity_id=201,title='Offerte <proef>',version=2;
    CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER);
    INSERT INTO office_quotation_versions VALUES(701,1),(701,2);");
  [$status,$commercialHome]=$request('/office-test/',$token);
  $must($status===200,'Home unavailable with completed commercial sources');
  foreach(['leads'=>1,'deals'=>1,'calculations'=>2,'quotations'=>1] as $key=>$value){
    $must(preg_match('~data-commercial-kpi="'.$key.'" data-data-state="available"><h2>[^<]+</h2><div class="number">'.$value.'</div>~',$commercialHome)===1,'Incorrect native commercial KPI: '.$key);
  }
  $must(strpos($commercialHome,'data-commercial-kpi="leads"')<strpos($commercialHome,'id="arbeid-kpi"'),'Commercial cards must precede labour');
  [$status,$openDeals]=$request('/office-test/crm/verkoopkansen?view=list&scope=open',$token);
  $must($status===200&&str_contains($openDeals,'1 open deals')&&str_contains($openDeals,'FICTIEVE calculatie &lt;Deal&gt;')&&!str_contains($openDeals,'Afgesloten deal'),'Open deal worklist not matched');
  [$status,$openQuotes]=$request('/office-test/crm/verkoopkansen?view=offertes',$token);
  $must($status===200&&str_contains($openQuotes,'1 open offertes')&&str_contains($openQuotes,'Offerte &lt;proef&gt;')&&str_contains($openQuotes,'fase?id=201&amp;tab=offertes'),'Direct existing Deal quotation worklist lost');
  [$status]=$request('/office-test/crm/verkoopkansen?view=offertes',null);
  $must($status===302,'Anonymous quotation worklist exposed');
  $db->exec('ALTER TABLE office_projects RENAME TO unavailable_projects');
  [$status,$building]=$request('/office-test/gebouwen?id=11',$token);
  $must($status===200&&str_contains($building,'Gekoppelde projecten zijn tijdelijk niet beschikbaar.'),'Project source failure broke building or fabricated an empty relation');
  $db->exec('ALTER TABLE unavailable_projects RENAME TO office_projects');

  $db->exec('DELETE FROM office_project_memberships WHERE operator_id=17');
  foreach(['/office-test/documenten?project_id=101','/office-test/documenten/nieuw?project_id=101','/office-test/documenten?view=projectmanager&project_id=101']as$path){
    [$status]=$request($path,$token);$must($status===404,'Revoked membership still grants document access');
  }
  [$status]=$request('/office-test/gebouwen?id=11',$token);
  $must($status===404,'Revoked project membership still grants building access');
  [$status]=$request('/office-test/gebouwen?id=13',$token);
  $must($status===200,'Revoking project access wrongly removes independent register access');
  foreach(['/office-test/','/office-test/gebouwen?id=11','/office-test/documenten']as$path){
    [$status]=$request($path,null);$must($status===302,'Anonymous workspace was not redirected');
  }
  $db->exec('UPDATE office_operator_accounts SET active=0 WHERE id=17');
  [$status]=$request('/office-test/gebouwen?id=13',$token);
  $must($status===302,'Inactive account retained register access');
  [$status]=$request('/office-test/documenten',$token);
  $must($status===302,'Inactive account retained document access');
  // Separate authorized fixture, created only after the existing access cases.
  $db->exec("INSERT INTO office_operator_accounts VALUES(19,1,1);
    INSERT INTO office_projects VALUES(103,'FICT-103','Weekproject','active');
    INSERT INTO office_project_memberships VALUES(19,103,'manage');
    CREATE TABLE office_inzet_people(id INTEGER PRIMARY KEY,display_name TEXT,personnel_number TEXT,active INTEGER);
    CREATE TABLE office_inzet_project_team(project_id INTEGER,person_id INTEGER);
    CREATE TABLE office_inzet_shifts(id INTEGER PRIMARY KEY,project_id INTEGER,person_id INTEGER,starts_at TEXT,ends_at TEXT,status TEXT);
    CREATE TABLE office_inzet_availability(person_id INTEGER,starts_at TEXT,ends_at TEXT,availability_kind TEXT);
    INSERT INTO office_inzet_people VALUES(701,'Testmedewerker','TEST-701',1),(702,'Verborgen medewerker','TEST-702',1);
    INSERT INTO office_inzet_project_team VALUES(103,701),(102,702);
    INSERT INTO office_inzet_shifts VALUES(1,103,701,'2026-12-07 06:00:00','2026-12-07 10:00:00','planned'),
      (2,103,701,'2026-12-08 06:00:00','2026-12-08 14:00:00','planned'),
      (3,103,701,'2026-12-09 06:00:00','2026-12-09 16:00:00','planned'),
      (4,102,702,'2026-12-07 06:00:00','2026-12-07 14:00:00','planned');");
  $inzetToken=bin2hex(random_bytes(32));
  $q->execute([hash('sha256',$inzetToken),'19',gmdate('Y-m-d H:i:s',time()+3600)]);
  [$status,$inzet]=$request('/office-test/projecten?view=inzet&tab=planning&year=2026&week=50',$inzetToken);
  $must($status===200&&str_contains($inzet,'Weekplanning 2026-W50')&&str_contains($inzet,'TEST-701'),'Native Inzet week route not populated');
  $must(!preg_match('/<style\b/i',$inzet)&&substr_count($inzet,'href="/office-test/assets/office-theme.css"')===1,'Inzet must not emit a legacy local stylesheet');
  $must(!preg_match('/style="[^"]*background\s*:/i',$inzet),'Inzet planning retained fixed inline surface colors');
  $must(!str_contains($inzet,'Verborgen medewerker')&&!str_contains($inzet,'TEST-702'),'Inzet fixture leaked inaccessible employee');
  $must(strpos($inzet,'class="inzet-week"')<strpos($inzet,'<details class="inzet-planning"'),'Week roster must be before collapsed project teams');
  foreach(['inzet-status-green','inzet-status-orange','inzet-status-red','inzet-status-neutral'] as $state)$must(str_contains($inzet,$state),'Inzet status fixture missing '.$state);
  [$status,$control]=$request('/office-test/projecten?view=inzet&tab=controle&week=2026-W50',$inzetToken);
  $must($status===200&&str_contains($control,'Kloksignalen (alle projecten): onbekend')&&str_contains($control,'Kloksignalen: onbekend'),'Missing OnSite source must not fabricate a zero clock-signal count');
  $must(str_contains($control,'Weekproject')&&!str_contains($control,'Verborgen projectnaam')&&str_contains($control,'tab=arbeid-inzet&amp;year=2026&amp;week=50'),'Week detail lost project scope or exact week link');
  [$status,$inzetDashboard]=$request('/office-test/projecten?view=inzet&tab=overzicht&year=2026&week=50',$inzetToken);
  $must($status===200&&str_contains($inzetDashboard,'class="inzet-dash-grid"')&&str_contains($inzetDashboard,'Geplande uren'),'Real Inzet dashboard fixture missing');
  $must(!preg_match('/<style\b/i',$inzetDashboard)&&substr_count($inzetDashboard,'href="/office-test/assets/office-theme.css"')===1,'Dashboard retained a parallel theme');
  if(($argv[1]??null)==='--fixtures'&&isset($argv[2])) {
    $fixture=str_replace('</head>','<!-- COMPANYCONTROL TEST FIXTURE: isolated authorized Inzet dashboard --></head>',$inzetDashboard);
    $must(file_put_contents($argv[2].'/inzet-dashboard.html',$fixture)!==false,'Cannot write Inzet dashboard browser fixture');
    $fixture=str_replace('</head>','<!-- COMPANYCONTROL TEST FIXTURE: isolated authorized Inzet roster --></head>',$inzet);
    $must(file_put_contents($argv[2].'/inzet-planning.html',$fixture)!==false,'Cannot write Inzet browser fixture');
  }
  $db->exec("CREATE TABLE office_calendar_versions(event_key, revision INTEGER, organizer, subject, starts_at, ends_at, context_type, context_id, visibility, people, responses, shared_write INTEGER, changed_by INTEGER, cancelled INTEGER, recorded_at DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(event_key,revision));
    CREATE TABLE office_account_personnel_links(operator_id INTEGER PRIMARY KEY,person_id INTEGER UNIQUE);
    INSERT INTO office_account_personnel_links VALUES(19,701),(18,702)");
  $agendaPath='/office-test/?agenda=2026-12-08&new=1&context=project%3A103';
  [$status,$form]=$request($agendaPath,$inzetToken);
  $must($status===200 && str_contains($form,'name="people[]" value="701"') && !str_contains($form,'name="people[]" value="702"'),'Agenda project participants');
  preg_match('/name="token" value="([a-f0-9]{64})"/',$form,$match);
  $save='/office-test/?agenda_save=1';
  $entry=['token'=>$match[1]??'','event'=>bin2hex(random_bytes(16)),'rev'=>0,'subject'=>'Agenda HTTP proef','context'=>'project:103',
    'start'=>'2026-12-08T09:00','end'=>'2026-12-08T11:00','people'=>[701],'visibility'=>'invited'];
  $must($request($save,$inzetToken,'',['people'=>[702]]+$entry)[0]===422,'Unexpected participant');
  $must($request($save,$inzetToken,'',$entry)[0]===303,'Agenda create');
  $must(str_contains($request($agendaPath,$inzetToken)[1],'Agenda HTTP proef'),'Agenda read');
  $must($request($save,$inzetToken,'',['rev'=>1,'subject'=>'Gewijzigde afspraak']+$entry)[0]===303,'Agenda edit');
  $must($request($save,$inzetToken,'',['rev'=>2,'cancel'=>1]+$entry)[0]===303,'Agenda cancellation');
  $must(!str_contains($request($agendaPath,$inzetToken)[1],'Gewijzigde afspraak'),'Cancellation visible');
  echo "Office workspace HTTP links, scope isolation, Inzet layout and source availability OK\n";
}finally{
  proc_terminate($process);proc_close($process);
  foreach(glob($dir.'/*')?:[]as$file)unlink($file);
  rmdir($dir);
}
