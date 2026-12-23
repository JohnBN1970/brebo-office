<?php
declare(strict_types=1);

/** Real isolated MariaDB + two authenticated controller hops. No external API or live records. */
$dsn=getenv('TWELVEBUILD_CI_DSN');
$user=getenv('TWELVEBUILD_CI_USER');
$pass=getenv('TWELVEBUILD_CI_PASSWORD');
if($dsn!=='mysql:host=127.0.0.1;port=3306;dbname=brebo_office_test;charset=utf8mb4'||$user!=='twelvebuild_ci'||$pass!=='twelvebuild_ci_fixture')
    throw new RuntimeException('Dedicated disposable loopback 12Build fixture required.');
$root=realpath(dirname(__DIR__));
$db=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')throw new RuntimeException('Wrong fixture database.');
foreach(['Client','Authentication','Invitations','InvitationMapping','SyncStore'] as $name)
    require_once $root.'/src/Integrations/TwelveBuild/TwelveBuild'.$name.'.php';
foreach(['OfficeCrmRelationsSchema','OfficeCrmLeadSchema','OfficeIntakeLeadLinkSchema'] as $name)require_once $root.'/src/Crm/'.$name.'.php';
require_once $root.'/src/Intake/OfficeCanonicalIntakeSchema.php';
require_once $root.'/deployment/vps/OfficeTwelveBuildSyncSchema.php';
require_once $root.'/deployment/vps/OfficeTwelveBuildAutoLeadSchema.php';
require_once $root.'/src/Integrations/TwelveBuild/OfficeTwelveBuildAutoLead.php';
require_once $root.'/deployment/vps/OfficeTwelveBuildDetailSchema.php';
foreach(['DetailMapping','DetailStore','DocumentSelection','FileService'] as $name)require_once $root.'/src/Integrations/TwelveBuild/TwelveBuild'.$name.'.php';

use Brebo\Office\Integrations\TwelveBuild\{TwelveBuildClient,TwelveBuildAuthentication,TwelveBuildInvitations,TwelveBuildSyncStore};
use Brebo\Office\Crm\{OfficeCrmRelationsSchema,OfficeCrmLeadSchema,OfficeIntakeLeadLinkSchema};
use Brebo\Office\Integrations\TwelveBuild\{OfficeTwelveBuildAutoLead,TwelveBuildDetailStore,TwelveBuildFileService};
use Brebo\Office\Intake\OfficeCanonicalIntakeSchema;

$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$db->exec('CREATE TABLE office_development_migrations(migration_id VARCHAR(128) PRIMARY KEY,checksum CHAR(64) NOT NULL) ENGINE=InnoDB');
$expect(OfficeTwelveBuildSyncSchema::plan($db,$root)['status']==='PENDING','New migration not pending.');
OfficeTwelveBuildSyncSchema::install($db,$root);
OfficeTwelveBuildSyncSchema::install($db,$root);
$expect(OfficeTwelveBuildSyncSchema::plan($db,$root)['status']==='VERIFIED','Migration not verified.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===1,'Migration replay duplicated ledger.');
$expect(OfficeTwelveBuildDetailSchema::plan($db)['status']==='PENDING','Detail migration not pending.');
OfficeTwelveBuildDetailSchema::install($db);
OfficeTwelveBuildDetailSchema::install($db);
$expect(OfficeTwelveBuildDetailSchema::plan($db)['status']==='VERIFIED','Detail migration not verified.');
$db->exec(OfficeCrmRelationsSchema::statements()[0]);
$db->exec('CREATE TABLE office_buildings(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_crm_opportunities(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
foreach(OfficeCrmLeadSchema::statements() as $sql)$db->exec($sql);
foreach(OfficeCrmLeadSchema::seedStatements() as $sql)$db->exec($sql);
foreach(OfficeCanonicalIntakeSchema::statements() as $sql)$db->exec($sql);
foreach(OfficeIntakeLeadLinkSchema::statements() as $sql)$db->exec($sql);
$db->exec("INSERT INTO office_crm_relations(id,relation_kind,display_name,chamber_of_commerce,status) VALUES
 (1,'company','Fictieve relatie','00123456','active'),(2,'organization','Fictief dubbel A','12345678','active'),
 (3,'company','Fictief dubbel B','12345678','archived')");
$db->exec("INSERT INTO office_crm_leads(id,source_id,relation_id,status,title) SELECT 101,id,1,'active','Fictieve bestaande lead' FROM office_crm_lead_sources WHERE code='platform'");
$expect(OfficeTwelveBuildAutoLeadSchema::plan($db)['status']==='PENDING','Auto-lead migration not pending.');
OfficeTwelveBuildAutoLeadSchema::install($db);
OfficeTwelveBuildAutoLeadSchema::install($db);
$expect(OfficeTwelveBuildAutoLeadSchema::plan($db)['status']==='VERIFIED','Auto-lead migration not verified.');
// Exercise the real table-scoped runtime privileges, not only the fixture schema administrator.
if(getenv('TWELVEBUILD_CI_ADMIN_PASSWORD')!=='report_ci_root')throw new RuntimeException('Dedicated disposable fixture admin required.');
$admin=new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4','root',getenv('TWELVEBUILD_CI_ADMIN_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE USER 'twelvebuild_ci_source'@'%' IDENTIFIED BY 'source_fixture_only'");
$admin->exec("CREATE USER 'twelvebuild_ci_leads'@'%' IDENTIFIED BY 'leads_fixture_only'");
foreach(['office_twelvebuild_sync_state','office_twelvebuild_invitations','office_twelvebuild_details'] as $table)
    $admin->exec("GRANT SELECT, INSERT, UPDATE ON brebo_office_test.".$table." TO 'twelvebuild_ci_source'@'%'");
foreach(['office_crm_lead_sources','office_crm_relations','office_intake_requests','office_intake_lead_links','office_twelvebuild_sync_state','office_twelvebuild_invitations'] as $table)
    $admin->exec("GRANT SELECT ON brebo_office_test.".$table." TO 'twelvebuild_ci_leads'@'%'");
foreach(['office_crm_leads','office_crm_lead_events','office_twelvebuild_auto_lead_links'] as $table)
    $admin->exec("GRANT SELECT, INSERT ON brebo_office_test.".$table." TO 'twelvebuild_ci_leads'@'%'");
$admin=null;
$sourceDb=new PDO($dsn,'twelvebuild_ci_source','source_fixture_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$leadDb=new PDO($dsn,'twelvebuild_ci_leads','leads_fixture_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach([
    [$sourceDb,'SELECT id FROM office_crm_leads LIMIT 0'],
    [$sourceDb,'UPDATE office_crm_leads SET title=title WHERE 1=0'],
    [$leadDb,'UPDATE office_twelvebuild_invitations SET collection=collection WHERE 1=0'],
    [$leadDb,'UPDATE office_crm_leads SET title=title WHERE 1=0'],
    [$leadDb,'DELETE FROM office_crm_leads WHERE 1=0'],
] as [$restricted,$statement]){
    try{$restricted->exec($statement);throw new LogicException('Restricted worker received forbidden rights.');}
    catch(PDOException $e){$expect(in_array((int)($e->errorInfo[1]??0),[1142,1143],true),'Unexpected privilege test error.');}
}

$db->exec('CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,username VARCHAR(128),active TINYINT,can_edit_crm TINYINT) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_operator_sessions(token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT UNSIGNED,expires_at DATETIME,revoked_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_module_permissions(operator_id BIGINT UNSIGNED,module VARCHAR(32),permission VARCHAR(32),PRIMARY KEY(operator_id,module,permission)) ENGINE=InnoDB');
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Fictieve reviewer',1,1),(8,'Fictieve lezer',1,0),(9,'CRM zonder Marketing',1,1)");
$db->exec("INSERT INTO office_module_permissions VALUES(7,'marketing','read'),(7,'marketing','review'),(8,'marketing','read'),(8,'marketing','review')");
$db->exec("INSERT INTO office_module_permissions VALUES(7,'crm','read_all'),(7,'crm','edit'),(7,'crm','assign'),(8,'crm','read_all'),(9,'crm','read_all')");

$tokens=[];
$session=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
foreach([7,8,9] as $actor){
    $tokens[(string)$actor]=bin2hex(random_bytes(32));
    $session->execute([hash('sha256',$tokens[(string)$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);
}
$row=static fn(int $id,int|string $revision=1760000000,string $status='closed'):array=>[
    'id'=>$id,'status'=>$status,'lastUpdated'=>$revision,
    'project'=>['name'=>$id===11?'Fictieve <script>actuele aanvraag</script>':'Fictief archief '.$id,
        'client'=>'Fictieve opdrachtgever '.$id.' <script>bron</script>','manager'=>'Fictieve projectmanager '.$id,
        'architect'=>'Fictieve architect '.$id,'address'=>'Fictieve straat '.$id,'zip'=>'1234 AB','city'=>'Fictieve plaats',
        'plannedStart'=>'2027-01-15','plannedComplete'=>'2027-06-30'],
    'contractor'=>['name'=>'Fictieve aannemer','cocNumber'=>$id===11?'00123456':'12345678'],
];
$recent=[$row(11,1760000000,'open')];
$archive=array_map(static fn(int $id):array=>$row($id),range(1,10));
$failDetails=false;
$documents=static fn(int $count):array=>array_map(static fn(int $id):array=>[
    'id'=>$id,'type'=>'project','name'=>'Fictieve tekening <script> '.$id,'extension'=>'pdf','size'=>1000+$id,
    'path'=>'private-fixture-path-must-not-be-stored',
],range(1,$count));
$transport=static function(string $url,array $request)use(&$recent,&$archive,&$failDetails,$documents):array{
    if(str_ends_with($url,'/tokens'))return ['token'=>'fixture-token'];
    if(preg_match('~/invitation/([0-9]+)/projectDocuments$~',$url,$m)){
        if($failDetails&&$m[1]==='11')throw new RuntimeException('fixture detail unavailable');
        return $documents($m[1]==='11'?102:230);
    }
    if(preg_match('~/invitation/([0-9]+)/communication$~',$url,$m)){
        $attachments=$documents($m[1]==='11'?15:7);
        foreach($attachments as &$attachment)$attachment['type']='attachment';
        unset($attachment);
        return [
            ['id'=>1,'type'=>'request','subject'=>'Fictief bericht','dateSent'=>1760000000,
                'companyName'=>'Fictief bronbedrijf '.$m[1],
                'sender'=>['contactName'=>'Fictieve afzender '.$m[1],'email'=>'fixture@example.invalid','phone'=>'000-0000000'],
                'description'=>"Fictieve berichttekst <script>onveilig</script>\nTweede regel",'attachments'=>$attachments],
            ['id'=>2,'type'=>'message','subject'=>'Fictief vervolg','dateSent'=>1760000001,'description'=>'Vervolg','attachments'=>[]],
        ];
    }
    $q=$request['query'];$all=$q['type']==='recent'?$recent:$archive;
    $page=array_slice($all,$q['offset'],$q['limit']);
    return ['count'=>['total'=>count($all),'result'=>count($page)],'rows'=>$page];
};
$api=new TwelveBuildInvitations(new TwelveBuildClient('https://example.invalid','fixture-key','/tokens',$transport),
    static fn(string $key):array=>TwelveBuildAuthentication::request('fixture',$key),[TwelveBuildAuthentication::class,'parse']);
$store=new TwelveBuildSyncStore($sourceDb);
$expect($store->synchronize($api)===['generation'=>1,'recent'=>1,'archive'=>10,'unique'=>11],'MariaDB sync 1 failed.');
$expect($store->synchronize($api)===['generation'=>2,'recent'=>1,'archive'=>10,'unique'=>11],'MariaDB sync replay failed.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_twelvebuild_invitations')->fetchColumn()===11,'MariaDB replay created duplicates.');
$expect((int)$db->query("SELECT COUNT(*) FROM office_twelvebuild_invitations WHERE source_last_updated='1760000000'")->fetchColumn()===11,'Integer provider revisions were not stored losslessly.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_intake_requests')->fetchColumn()===0,'Worker wrote canonical intake.');
$detailStore=new TwelveBuildDetailStore($sourceDb);
$detailStats=$detailStore->synchronize($api);
$expect($detailStats===['synced'=>11,'documents'=>2402,'messages'=>22,'attachments'=>85,'failed'=>0,'deferred'=>0,
    'failed_documents'=>0,'failed_messages'=>0,'failed_mapping'=>0,'failed_publish'=>0],'Live-shaped document and message metadata counts mismatch.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_twelvebuild_details')->fetchColumn()===11,'Detail rows not persisted.');
$expect((int)$db->query("SELECT COUNT(*) FROM office_twelvebuild_details WHERE payload_json LIKE '%private-fixture-path-must-not-be-stored%'")->fetchColumn()===0,'Provider path persisted.');
$expect($detailStore->synchronize($api)['synced']===0,'Unchanged detail replay unnecessarily refetched.');
$fileCalls=0;
$fileService=new TwelveBuildFileService($sourceDb,$api,static function(string $type,string $id)use(&$fileCalls):array{
    $fileCalls++;$size=1000+(int)$id;$stream=tmpfile();
    fwrite($stream,'%PDF-'.str_repeat('x',$size-5));rewind($stream);
    return ['stream'=>$stream,'size'=>$size];
});
$file=$fileService->open('11','1760000000','project','1');
$expect($file['size']===1001&&$file['pdf']===true&&fread($file['stream'],5)==='%PDF-','Verified file service response mismatch.');
fclose($file['stream']);
$file=$fileService->open('11','1760000000','attachment','15');
$expect($file['size']===1015,'Message attachment file service failed.');
fclose($file['stream']);
$file=$fileService->open('1','1760000000','project','230');
$expect($file['size']===1230,'Archived project file service failed.');
fclose($file['stream']);
foreach([['11','1760000000','project','230'],['11','1760000000','attachment','16'],['11','1760000001','project','1'],
    ['999','1760000000','project','1']] as $bad){
    try{$fileService->open(...$bad);throw new LogicException('Unauthorized cross-invitation or stale file accepted.');}
    catch(DomainException $expected){}
}
$expect($fileCalls===3,'Invalid document triggered a binary fetch.');
$badFileService=new TwelveBuildFileService($sourceDb,$api,static function():array{
    $stream=tmpfile();fwrite($stream,str_repeat('x',1001));rewind($stream);return ['stream'=>$stream,'size'=>1001];
});
try{$badFileService->open('11','1760000000','project','1');throw new LogicException('Non-PDF accepted for PDF preview.');}
catch(RuntimeException $e){$expect($e->getMessage()==='TWELVEBUILD_FILE_PDF_MISMATCH','Unexpected file validation result.');}
$expect((int)$db->query('SELECT COUNT(*) FROM office_intake_requests')->fetchColumn()===0,'Detail worker wrote canonical intake.');

$dir=sys_get_temp_dir().'/twelvebuild-http-'.bin2hex(random_bytes(8));
mkdir($dir,0700);mkdir($dir.'/sessions',0700);
file_put_contents($dir.'/router.php','<?php $_SERVER["HTTPS"]="on"; '
    .'if(($_GET["_case"]??"")==="schema-off")putenv("OFFICE_TWELVEBUILD_SYNC_SCHEMA_VERIFIED=disabled"); '
    .'if(($_GET["_case"]??"")==="auto-on"){putenv("OFFICE_TWELVEBUILD_AUTO_LEADS_SCHEMA_VERIFIED=enabled");putenv("OFFICE_TEST_TWELVEBUILD_AUTO_LEADS_ENABLED=enabled");} '
    .'if(($_GET["_case"]??"")==="auto-schema")putenv("OFFICE_TWELVEBUILD_AUTO_LEADS_SCHEMA_VERIFIED=enabled"); '
    .'if(in_array(($_GET["_case"]??""),["details-on","files-on"],true))putenv("OFFICE_TWELVEBUILD_DETAILS_SCHEMA_VERIFIED=enabled"); '
    .'if(($_GET["_case"]??"")==="files-on")putenv("OFFICE_TWELVEBUILD_FILE_DOWNLOAD_ENABLED=enabled"); '
    .'if(in_array(($_GET["_case"]??""),["lead-files","lead-metadata"],true)){putenv("OFFICE_TWELVEBUILD_AUTO_LEADS_SCHEMA_VERIFIED=enabled");putenv("OFFICE_TWELVEBUILD_DETAILS_SCHEMA_VERIFIED=enabled");} '
    .'if(($_GET["_case"]??"")==="lead-files")putenv("OFFICE_TWELVEBUILD_FILE_DOWNLOAD_ENABLED=enabled"); '
    .'$routes=["/office-test/marketing/12build"=>"office-marketing-workspace.php","/office-test/crm/aanvragen/intake-koppelen"=>"office-crm-intake-lead-link.php","/office-test/crm/aanvragen/detail"=>"crm-new-requests.php"]; '
    .'$path=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH);if(!isset($routes[$path])){http_response_code(404);exit;}require '.var_export($root.'/public/',true).'.$routes[$path];');
$socket=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($socket,false);fclose($socket);
$env=array_merge(getenv(),[
    'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$address,'OFFICE_PRIVATE_ROOT'=>$root,
    'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>$user,'OFFICE_INTAKE_DB_PASSWORD'=>$pass,
    'OFFICE_TEST_CRM_ENABLED'=>'enabled','OFFICE_CRM_AUTH_MODE'=>'session_only','OFFICE_CRM_SESSION_MODE'=>'enabled',
    'OFFICE_LOGIN_ENABLED'=>'enabled','OFFICE_CRM_LEADS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_LEADS_WRITE_ENABLED'=>'enabled',
    'OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_MARKETING_ENABLED'=>'enabled',
    'OFFICE_TWELVEBUILD_SYNC_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_TWELVEBUILD_CRM_HANDOFF_ENABLED'=>'enabled','OFFICE_MARKETING_CONTENT_SCHEMA_VERIFIED'=>'disabled',
    'OFFICE_NATIVE_PROJECTS_ENABLED'=>'disabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'disabled',
    'OFFICE_TEST_AI_PROPOSALS_ENABLED'=>'disabled',
]);
$process=proc_open([PHP_BINARY,'-d','session.save_path='.$dir.'/sessions','-d','session.use_strict_mode=1','-S',$address,$dir.'/router.php'],
    [0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$root,$env);
if(!is_resource($process))throw new RuntimeException('Fixture HTTP server unavailable.');
$jars=['anonymous'=>[]];
foreach($tokens as $actor=>$token)$jars[$actor]=['office_test_session'=>$token];
$request=static function(string $actor,string $path,?array $post=null)use($address,&$jars):array{
    $headers=['Cookie: '.implode('; ',array_map(static fn($k,$v)=>$k.'='.$v,array_keys($jars[$actor]),array_values($jars[$actor])))];
    if($post!==null)$headers[]='Content-Type: application/x-www-form-urlencoded';
    $ctx=stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'timeout'=>10,
        'method'=>$post===null?'GET':'POST','header'=>implode("\r\n",$headers),'content'=>$post===null?'':http_build_query($post,'','&',PHP_QUERY_RFC3986)]]);
    $body=file_get_contents('http://'.$address.$path,false,$ctx);$response=$http_response_header??[];
    preg_match('~HTTP/\S+\s+(\d+)~',$response[0]??'',$m);
    $location=null;
    foreach($response as $header){
        if(preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i',$header,$cookie))$jars[$actor][$cookie[1]]=$cookie[2];
        if(str_starts_with($header,'Location: '))$location=substr($header,10);
    }
    return ['status'=>(int)($m[1]??0),'body'=>(string)$body,'location'=>$location];
};
$inputs=static function(string $html):array{
    $dom=new DOMDocument();$previous=libxml_use_internal_errors(true);$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();libxml_use_internal_errors($previous);$xp=new DOMXPath($dom);$values=[];
    foreach($xp->query('//form//input[@type="hidden"]') as $node)$values[$node->getAttribute('name')]=$node->getAttribute('value');
    foreach($xp->query('//form//input[@name="intake_id"]') as $node)$values['intake_id']=$node->getAttribute('value');
    return $values;
};
$route='/office-test/marketing/12build';
try{
    fclose($pipes[0]);$started=false;
    for($i=0;$i<100;$i++){if($c=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1)){fclose($c);$started=true;break;}usleep(50000);}
    $expect($started,'HTTP fixture did not start.');
    $expect($request('anonymous',$route)['status']===302,'Anonymous Marketing access.');
    $ungranted=$request('9',$route);
    $expect($ungranted['status']===200&&!str_contains($ungranted['body'],'data-provider-id='),'CRM-only user saw provider staging.');
    $reader=$request('8',$route);
    $expect($reader['status']===200&&substr_count($reader['body'],'data-provider-id=')===11&&!str_contains($reader['body'],'name="fingerprint"'),'Read-only Marketing permission failed.');
    $page=$request('7',$route);
    $expect($page['status']===200&&substr_count($page['body'],'data-provider-id=')===11&&substr_count($page['body'],'name="fingerprint"')===1,'Reviewed Marketing workspace not available.');
    $expect(str_contains($page['body'],'data-relation-state="candidate"')&&str_contains($page['body'],'data-relation-state="ambiguous"')
        &&str_contains($page['body'],'&lt;script&gt;actuele aanvraag&lt;/script&gt;'),'MySQL relation or escaped provider view failed.');
    $expect(!str_contains($request('7',$route.'?_case=schema-off')['body'],'data-provider-id='),'Disabled schema leaked provider records.');
    $expect(substr_count($reader['body'],'Aanvraag openen')===11,'Overview missing detail links.');
    $detail=$request('8',$route.'?aanvraag=11');
    $expect($detail['status']===200 && str_contains($detail['body'],'data-provider-detail="11"')
        && str_contains($detail['body'],'&lt;script&gt;actuele aanvraag&lt;/script&gt;')
        && str_contains($detail['body'],'data-documents-state="unverified"')
        && !str_contains($detail['body'],'name="fingerprint"'),'Read-only detail contract failed.');
    $expect($request('8',$route.'?aanvraag=1')['status']===200,'Archived invitation cannot be opened.');
    $expect($request('anonymous',$route.'?aanvraag=11')['status']===302,'Anonymous detail disclosed.');
    $expect($request('9',$route.'?aanvraag=11')['status']===403,'CRM-only actor accessed provider detail.');
    $expect($request('7',$route.'?aanvraag=11&_case=schema-off')['status']===503,'Disabled schema detail disclosed.');
    $expect($request('8',$route.'?aanvraag=999')['status']===404,'Unknown invitation accessed.');
    $expect($request('8',$route.'?aanvraag[]=11')['status']===400,'Array identifier accepted.');
    $documentsView=$request('8',$route.'?aanvraag=11&_case=details-on');
    $expect($documentsView['status']===200&&str_contains($documentsView['body'],'data-documents-state="available"')
        &&str_contains($documentsView['body'],'Projectdocumenten (102)')&&str_contains($documentsView['body'],'Bijlagen (15)')
        &&str_contains($documentsView['body'],'Correspondentie (2)')
        &&str_contains($documentsView['body'],'&lt;script&gt;onveilig&lt;/script&gt;')
        &&!str_contains($documentsView['body'],'private-fixture-path-must-not-be-stored'),'Detail document/communication projection failed.');
    $archiveView=$request('8',$route.'?aanvraag=1&_case=details-on');
    $expect($archiveView['status']===200&&str_contains($archiveView['body'],'Projectdocumenten (230)')
        &&str_contains($archiveView['body'],'Bijlagen (7)'),'Archive document/attachment projection failed.');
    $expect($request('9',$route.'?aanvraag=11&_case=details-on')['status']===403,'CRM-only actor accessed documents.');
    $fileView=$request('8',$route.'?aanvraag=11&_case=files-on');
    $expect($fileView['status']===200&&str_contains($fileView['body'],'PDF openen')
        &&str_contains($fileView['body'],'aanvraag=11&amp;bestand=1&amp;type=project'),'Verified document action missing.');
    $expect($request('8',$route.'?aanvraag=11&bestand=1&type=project&_case=details-on')['status']===503,'Disabled binary gate allowed a file.');
    $expect($request('9',$route.'?aanvraag=11&bestand=1&type=project&_case=files-on')['status']===403,'Unpermitted binary access accepted.');
    $expect($request('anonymous',$route.'?aanvraag=11&bestand=1&type=project&_case=files-on')['status']===302,'Anonymous binary access accepted.');
    $expect($request('8',$route.'?aanvraag=11&bestand=230&type=project&_case=files-on')['status']===404,'Cross-invitation binary access accepted.');
    $expect($request('8',$route.'?aanvraag=11&bestand=1&type=invalid&_case=files-on')['status']===400,'Unsafe file route accepted.');
    $fields=$inputs($page['body'])+['disciplines'=>['bouw'],'confirmed'=>'yes'];
    $expect(isset($fields['csrf'],$fields['fingerprint'],$fields['external_id']),'Review inputs absent.');
    $expect($request('7',$route,array_replace($fields,['csrf'=>'bad']))['status']===403,'Invalid CSRF accepted.');
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id=7 AND module='marketing' AND permission='review'");
    $expect($request('7',$route,$fields)['status']===403,'Revoked review grant accepted.');
    $db->exec("INSERT INTO office_module_permissions VALUES(7,'marketing','review')");
    $expect($request('7',$route,array_replace($fields,['external_id'=>'1']))['status']===409,'Archive transferred.');
    $recent=[$row(11,1760000001,'open')];
    $store->synchronize($api);
    $expect($request('7',$route,$fields)['status']===409,'Stale reviewed source transferred.');
    $failDetails=true;
    $expect($detailStore->synchronize($api)['failed']===1,'Failed source detail not reported.');
    $expect((int)$db->query("SELECT COUNT(*) FROM office_twelvebuild_details WHERE external_id='11' AND source_last_updated='1760000000'")->fetchColumn()===1,'Failed detail fetch erased previous snapshot.');
    $staleDetail=$request('8',$route.'?aanvraag=11&_case=details-on');
    $expect(str_contains($staleDetail['body'],'data-documents-state="stale"')&&!str_contains($staleDetail['body'],'Projectdocumenten (102)'),'Stale documents presented as current.');
    $failDetails=false;
    $expect($detailStore->synchronize($api)['synced']===1,'Detail retry failed.');
    $expect(str_contains($request('8',$route.'?aanvraag=11&_case=details-on')['body'],'Projectdocumenten (102)'),'Refreshed details not visible.');
    $fresh=$request('7',$route);
    $fields=$inputs($fresh['body'])+['disciplines'=>['bouw'],'confirmed'=>'yes'];
    $expect((int)$db->query("SELECT GET_LOCK('office_test_twelvebuild_sync',0)")->fetchColumn()===1,'Fixture sync lock unavailable.');
    try{$expect($request('7',$route,$fields)['status']===409,'Concurrent sync review was accepted.');}
    finally{$db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_sync')");}
    $expect($request('7',$route,array_replace($fields,['confirmed'=>'no']))['status']===400,'Missing confirmation accepted.');
    $transfer=$request('7',$route,$fields);
    $expect($transfer['status']===303&&is_string($transfer['location'])&&preg_match('~^/office-test/crm/aanvragen/intake-koppelen\?intake_id=[1-9][0-9]*$~D',$transfer['location'])===1,'Canonical review transfer failed.');
    $id=(int)$db->query("SELECT id FROM office_intake_requests WHERE source='twelvebuild'")->fetchColumn();
    $expect($id>0&&(int)$db->query('SELECT COUNT(*) FROM office_intake_requests')->fetchColumn()===1,'Canonical intake count mismatch.');
    $expect((int)$db->query('SELECT COUNT(*) FROM office_crm_leads')->fetchColumn()===1,'Review created a duplicate lead.');
    $fresh=$request('7',$route);
    $retry=$request('7',$route,$inputs($fresh['body'])+['disciplines'=>['bouw'],'confirmed'=>'yes']);
    $expect($retry['status']===303&&$retry['location']===$transfer['location'],'Canonical replay changed request id.');
    $expect((int)$db->query('SELECT COUNT(*) FROM office_intake_events')->fetchColumn()===1,'Canonical replay duplicated intake events.');
    $link=$request('7',$transfer['location']);
    $expect($link['status']===200,'Existing CRM verification form unavailable.');
    $linkFields=$inputs($link['body'])+['lead_id'=>'101','identity_verified'=>'yes'];
    $expect($request('7',$transfer['location'],array_replace($linkFields,['identity_verified'=>'no']))['status']===400,'Unverified CRM link accepted.');
    $linked=$request('7',$transfer['location'],$linkFields);
    $expect($linked['status']===303&&$linked['location']==='/office-test/crm/aanvragen/detail?id=101','Verified existing lead link failed.');
    $saved=$db->query('SELECT intake_id,lead_id,verified_by,verified_at FROM office_intake_lead_links')->fetch(PDO::FETCH_ASSOC);
    $expect(is_array($saved)&&(int)$saved['intake_id']===$id&&(int)$saved['lead_id']===101&&$saved['verified_by']==='7'&&$saved['verified_at']!==null,'CRM audit link missing.');
    $expect((int)$db->query('SELECT COUNT(*) FROM office_crm_leads')->fetchColumn()===1,'CRM verification duplicated lead.');
    // Internal automatic registration is separate from the provider sync and existing human link.
    $auto=new OfficeTwelveBuildAutoLead($leadDb);
    $makeRecent=static function(int $id,string $kvk)use($row):array{
        $data=$row($id,1760000002,'open');$data['contractor']['cocNumber']=$kvk;return $data;
    };
    $recent=[$row(11,1760000001,'open'),$makeRecent(12,'87654321'),$makeRecent(13,'12345678'),$makeRecent(14,'bad')];
    $store->synchronize($api);
    $expect($auto->registerCurrent()===['created'=>1,'already_registered'=>0,'review_required'=>3],'Automatic new lead/known relation gate failed.');
    $expect($auto->registerCurrent()===['created'=>0,'already_registered'=>1,'review_required'=>3],'Automatic lead replay duplicated records.');
    $lead=$db->query("SELECT l.id,l.title,l.stage,l.status,l.relation_id,l.external_reference FROM office_crm_leads l
        JOIN office_twelvebuild_auto_lead_links k ON k.lead_id=l.id WHERE k.external_id='12'")->fetch(PDO::FETCH_ASSOC);
    $expect(is_array($lead)&&$lead['stage']==='new'&&$lead['status']==='active'&&$lead['relation_id']===null
        &&$lead['external_reference']==='12build:12','New CRM lead or external identity wrong.');
    $leadId=(int)$lead['id'];
    // The existing lead page must expose its Documents tab and only the
    // documents of its durable source associations, with the same Marketing ACL.
    $leadRoute='/office-test/crm/aanvragen/detail?id='.$leadId;
    $leadDocs=$leadRoute.'&tab=documenten';
    $leadOverview=$request('8',$leadRoute.'&_case=lead-files');
    $expect($leadOverview['status']===200&&str_contains($leadOverview['body'],'&amp;tab=documenten">Documenten</a>')
        &&!str_contains($leadOverview['body'],'data-provider-document-id'),'Documents tab absent or source documents eagerly rendered.');
    $expect(str_contains($leadOverview['body'],'data-project-state="not_synced"')
        &&!str_contains($leadOverview['body'],'Fictieve opdrachtgever 12'),'Unsynced lead project context presented as available.');
    $pending=$request('8',$leadDocs.'&_case=lead-files');
    $expect($pending['status']===200&&str_contains($pending['body'],'data-documents-state="not_synced"')
        &&!str_contains($pending['body'],'bestand='),'Unsynced lead documents disclosed as available.');
    $expect($detailStore->synchronize($api)['synced']===3,'New lead source details not synchronized.');
    $beforeOverview=$db->query('SELECT * FROM office_crm_leads WHERE id='.$leadId)->fetch(PDO::FETCH_ASSOC);
    $activeOverview=$request('8',$leadRoute.'&_case=lead-files');
    $expect($activeOverview['status']===200
        &&str_contains($activeOverview['body'],'data-lead-source-project="available"')
        &&str_contains($activeOverview['body'],'data-project-state="available"')
        &&str_contains($activeOverview['body'],'<dt>Opdrachtgever</dt><dd>Fictieve opdrachtgever 12 &lt;script&gt;bron&lt;/script&gt;')
        &&str_contains($activeOverview['body'],'Fictieve projectmanager 12')
        &&str_contains($activeOverview['body'],'Fictieve architect 12')
        &&str_contains($activeOverview['body'],'Fictieve straat 12')
        &&str_contains($activeOverview['body'],'2027-01-15')
        &&str_contains($activeOverview['body'],'Aannemer (bron)')
        &&str_contains($activeOverview['body'],'Fictieve afzender 12')
        &&str_contains($activeOverview['body'],'fixture@example.invalid')
        &&!str_contains($activeOverview['body'],'<script>bron</script>')
        &&!str_contains($activeOverview['body'],'Fictieve opdrachtgever 11')
        &&!str_contains($activeOverview['body'],'data-provider-document-id')
        &&!str_contains($activeOverview['body'],'bestand='),'Overview missing or leaking exact source details.');
    $expect($db->query('SELECT * FROM office_crm_leads WHERE id='.$leadId)->fetch(PDO::FETCH_ASSOC)===$beforeOverview,
        'Reading source context mutated native CRM data.');
    $reviewedOverview=$request('8','/office-test/crm/aanvragen/detail?id=101&tab=overzicht&_case=lead-files');
    $expect($reviewedOverview['status']===200&&str_contains($reviewedOverview['body'],'Fictieve opdrachtgever 11')
        &&!str_contains($reviewedOverview['body'],'Fictieve opdrachtgever 12'),'Reviewed existing lead project context absent or cross-linked.');
    $restrictedOverview=$request('9',$leadRoute.'&_case=lead-files');
    $expect($restrictedOverview['status']===200&&str_contains($restrictedOverview['body'],'data-lead-source-project="restricted"')
        &&!str_contains($restrictedOverview['body'],'Fictieve opdrachtgever 12')
        &&!str_contains($restrictedOverview['body'],'fixture@example.invalid'),'CRM-only operator accessed protected source project/contact data.');
    $expect($request('anonymous',$leadRoute.'&_case=lead-files')['status']===302,'Anonymous project context access.');
    $db->exec("UPDATE office_twelvebuild_details SET source_last_updated='1760000001' WHERE external_id='12'");
    $staleOverview=$request('8',$leadRoute.'&_case=lead-files');
    $expect($staleOverview['status']===200&&str_contains($staleOverview['body'],'data-project-state="stale"')
        &&!str_contains($staleOverview['body'],'Fictieve opdrachtgever 12'),'Stale source project context was disclosed.');
    $db->exec("UPDATE office_twelvebuild_details SET source_last_updated='1760000002' WHERE external_id='12'");
    $leadFiles=$request('8',$leadDocs.'&_case=lead-files');
    $expect($leadFiles['status']===200&&str_contains($leadFiles['body'],'data-lead-source-documents="available"')
        &&str_contains($leadFiles['body'],'Projectdocumenten (230)')&&str_contains($leadFiles['body'],'Correspondentie (2)')
        &&str_contains($leadFiles['body'],'aanvraag=12&amp;bestand=1&amp;type=project')
        &&!str_contains($leadFiles['body'],'aanvraag=11&amp;bestand=')
        &&!str_contains($leadFiles['body'],'private-fixture-path-must-not-be-stored')
        &&!str_contains($leadFiles['body'],'Project- en aanvraaggegevens'),'Auto-linked lead documents not scoped or rendered correctly.');
    $manualLeadFiles=$request('8','/office-test/crm/aanvragen/detail?id=101&tab=documenten&_case=lead-files');
    $expect($manualLeadFiles['status']===200&&str_contains($manualLeadFiles['body'],'Projectdocumenten (102)')
        &&str_contains($manualLeadFiles['body'],'aanvraag=11&amp;bestand=1&amp;type=project')
        &&!str_contains($manualLeadFiles['body'],'aanvraag=12&amp;bestand='),'Reviewed lead documents missing or cross-linked.');
    $expect($request('anonymous',$leadDocs.'&_case=lead-files')['status']===302,'Anonymous lead document access.');
    $restricted=$request('9',$leadDocs.'&_case=lead-files');
    $expect($restricted['status']===200&&str_contains($restricted['body'],'data-lead-source-documents="restricted"')
        &&!str_contains($restricted['body'],'data-provider-document-id')&&!str_contains($restricted['body'],'bestand='),
        'CRM-only reader obtained private Marketing document metadata.');
    $metadata=$request('8',$leadDocs.'&_case=lead-metadata');
    $expect($metadata['status']===200&&str_contains($metadata['body'],'Projectdocumenten (230)')
        &&!str_contains($metadata['body'],'bestand='),'Lead bypassed binary feature gate.');
    $db->exec("UPDATE office_crm_leads SET external_reference='12build:13' WHERE id=101");
    $forged=$request('8','/office-test/crm/aanvragen/detail?id=101&tab=documenten&aanvraag=13&_case=lead-files');
    $expect($forged['status']===200&&str_contains($forged['body'],'aanvraag=11&amp;bestand=')
        &&!str_contains($forged['body'],'aanvraag=13&amp;bestand='),'Editable CRM reference or requested invitation bypassed verified link.');
    $forgedOverview=$request('8','/office-test/crm/aanvragen/detail?id=101&tab=overzicht&aanvraag=13&_case=lead-files');
    $expect($forgedOverview['status']===200&&str_contains($forgedOverview['body'],'Fictieve opdrachtgever 11')
        &&!str_contains($forgedOverview['body'],'Fictieve opdrachtgever 13'),'Forged source reference bypassed overview association.');
    $db->exec("UPDATE office_crm_leads SET external_reference=NULL WHERE id=101");
    $expect($request('8','/office-test/crm/aanvragen/detail?id=999999&tab=documenten&_case=lead-files')['status']===404,
        'Nonexistent lead document route did not fail closed.');
    echo "12Build automatic and reviewed lead document tabs, source membership and ACL PASS\n";

    $autoDetail=$request('8',$route.'?aanvraag=12&_case=auto-on');
    $expect($autoDetail['status']===200&&str_contains($autoDetail['body'],'/office-test/crm/aanvragen/detail?id='.$leadId)
        &&str_contains($autoDetail['body'],'Geregistreerde CRM-lead openen'),'Automatic lead detail link missing.');
    $autoOverview=$request('7',$route.'?_case=auto-on');
    $expect($autoOverview['status']===200&&!str_contains($autoOverview['body'],'name="fingerprint"'),'Manual handoff exposed during automatic mode.');
    $manualOverview=$request('7',$route.'?_case=auto-schema');
    $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>'.$manualOverview['body']);libxml_clear_errors();libxml_use_internal_errors($previous);
    $xp=new DOMXPath($doc);$manual=[];
    foreach($xp->query('//li[@data-provider-id="12"]//form//input[@type="hidden"]') as $node)$manual[$node->getAttribute('name')]=$node->getAttribute('value');
    $expect(isset($manual['csrf'],$manual['fingerprint'],$manual['external_id']),'Fixture existing reviewed invitation fields missing.');
    $expect($request('7',$route.'?_case=auto-schema',$manual+['disciplines'=>['bouw'],'confirmed'=>'yes'])['status']===409,
        'Manual registration of an already auto-linked invitation accepted.');
    $expect((int)$db->query("SELECT COUNT(*) FROM office_crm_lead_events WHERE lead_id=".$leadId." AND actor_operator_id IS NULL AND event_type='created'")->fetchColumn()===1,'Automatic audit missing or fabricated human.');
    $expect((int)$db->query('SELECT COUNT(*) FROM office_crm_leads')->fetchColumn()===2,'Archive or known customer created a lead.');
    $db->exec("UPDATE office_crm_leads SET title='Handmatig aangepast' WHERE id=".$leadId);
    $recent[1]['project']['name']='Gewijzigd bij bron';$recent[1]['lastUpdated']=1760000003;
    $store->synchronize($api);$auto->registerCurrent();
    $expect($db->query('SELECT title FROM office_crm_leads WHERE id='.$leadId)->fetchColumn()==='Handmatig aangepast','Automation overwrote CRM work.');
    $recent[]=$makeRecent(15,'87654320');$recent[]=$makeRecent(16,'87654319');
    $store->synchronize($api);
    $db->exec("CREATE TRIGGER reject_auto_fixture BEFORE INSERT ON office_twelvebuild_auto_lead_links FOR EACH ROW BEGIN IF NEW.external_id='16' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END");
    try{$auto->registerCurrent();throw new LogicException('Failed link insert accepted.');}catch(PDOException $expected){}
    $expect((int)$db->query('SELECT COUNT(*) FROM office_crm_leads')->fetchColumn()===2
        &&(int)$db->query('SELECT COUNT(*) FROM office_twelvebuild_auto_lead_links')->fetchColumn()===1,'Automatic lead/link/event rollback failed.');
    $db->exec('DROP TRIGGER reject_auto_fixture');
    $expect($auto->registerCurrent()['created']===2,'Automatic lead retry after rollback failed.');
    $expect((int)$db->query('SELECT GET_LOCK(\'office_test_twelvebuild_sync\',0)')->fetchColumn()===1,'Source lock unavailable.');
    $other=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    try {
        try{(new OfficeTwelveBuildAutoLead($other))->registerCurrent();throw new LogicException('Concurrent auto worker was accepted.');}
        catch(RuntimeException $e){$expect($e->getMessage()==='TWELVEBUILD_AUTO_SOURCE_BUSY','Unexpected auto lock result.');}
    } finally { $db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_sync')"); }
    $db->exec("UPDATE office_crm_lead_sources SET active=0 WHERE code='platform'");
    try{$auto->registerCurrent();throw new LogicException('Disabled lead source was accepted.');}
    catch(RuntimeException $e){$expect($e->getMessage()==='TWELVEBUILD_AUTO_SOURCE_UNAVAILABLE','Unexpected disabled source result.');}
    $db->exec("UPDATE office_crm_lead_sources SET active=1 WHERE code='platform'");
    echo "12Build native migration, two syncs, authenticated Marketing, reviewed canonical intake and verified CRM link PASS\n";
    echo "12Build automatic new lead identity, replay, review, audit and rollback PASS\n";
}finally{
    proc_terminate($process);proc_close($process);
    foreach(glob($dir.'/sessions/*')?:[] as $path)@unlink($path);
    @rmdir($dir.'/sessions');@unlink($dir.'/router.php');@unlink($dir.'/server.log');@rmdir($dir);
}
