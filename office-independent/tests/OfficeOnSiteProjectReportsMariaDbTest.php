<?php
declare(strict_types=1);

$root=dirname(__DIR__);
foreach(['Inzet/OfficeInzetSchema','Inzet/OnSiteDeviceTokenSchema','Inzet/OnSiteDeviceTokenRepository',
    'Inzet/OnSiteWorkPackageRepository','Inzet/OnSiteProjectReports','Inzet/OnSiteProjectReportRuntime',
    'Inzet/OnSiteBootstrapRepository','Inzet/OnSiteBootstrapService','Inzet/OfficePersonnelDetailsSchema',
    'Documents/OfficeDocumentRegistry','Documents/OfficePrivateFileStorage','Documents/OfficeProjectDocumentService',
    'Project/OfficeNativeProjectAccess'] as $name)require_once $root.'/src/'.$name.'.php';
use Brebo\Office\Inzet\OfficeInzetSchema;
use Brebo\Office\Inzet\OnSiteDeviceTokenSchema;
use Brebo\Office\Inzet\OnSiteWorkPackageRepository;
use Brebo\Office\Inzet\OnSiteProjectReports;
use Brebo\Office\Inzet\OnSiteProjectReportRuntime;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Documents\OfficePrivateFileStorage;

$dsn=getenv('OFFICE_ONSITE_REPORT_TEST_DSN');
if($dsn!=='mysql:host=127.0.0.1;port=3306;dbname=onsite_project_reports_ci;charset=utf8mb4')throw new RuntimeException('fixture_database_required');
$db=new PDO($dsn,(string)getenv('OFFICE_ONSITE_REPORT_TEST_USER'),(string)getenv('OFFICE_ONSITE_REPORT_TEST_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='onsite_project_reports_ci'
    ||(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)
    throw new RuntimeException('fresh_fixture_database_required');
$db->exec("SET time_zone='+00:00'");
$db->exec('CREATE TABLE office_projects(id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(200) NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_risks(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_project_memberships(project_id BIGINT UNSIGNED NOT NULL,operator_id BIGINT UNSIGNED NOT NULL,
    permission VARCHAR(16) NOT NULL,PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB');
foreach(OfficeInzetSchema::statements() as $sql)$db->exec($sql);
foreach(OnSiteDeviceTokenSchema::statements() as $sql)$db->exec($sql);
foreach(\Brebo\Office\Inzet\OfficePersonnelDetailsSchema::statements() as $sql)$db->exec($sql);
foreach(OfficeDocumentRegistry::schema() as $sql)$db->exec($sql);
foreach(['deployment/hostinger/sql/office-project-wbs-rbs.sql'] as $file){
    $sql=file_get_contents($root.'/'.$file);
    if(!is_string($sql))throw new RuntimeException('missing_fixture_schema');
    foreach(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))) as $statement)$db->exec($statement);
}
require_once $root.'/deployment/vps/OfficeOnSiteWorkPackageSchema.php';
require_once $root.'/deployment/vps/OfficeOnSiteProjectReportsSchema.php';
$db->exec('CREATE TABLE office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL,applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$blocked=false;
try{OfficeOnSiteProjectReportsSchema::plan($db,$root);}catch(RuntimeException $e){$blocked=$e->getMessage()==='REPORT_PACKAGE_MIGRATION_REQUIRED';}
if(!$blocked)throw new RuntimeException('missing_package_migration_not_blocked');
OfficeOnSiteWorkPackageSchema::install($db,$root);
if(OfficeOnSiteProjectReportsSchema::plan($db,$root)['status']!=='PENDING')throw new RuntimeException('report_plan_not_pending');
if((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_onsite_project_reports'")->fetchColumn()!==0)throw new RuntimeException('plan_must_not_write');
OfficeOnSiteProjectReportsSchema::install($db,$root);
OfficeOnSiteProjectReportsSchema::install($db,$root);
if(OfficeOnSiteProjectReportsSchema::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('report_plan_not_verified');
if((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()!==2)throw new RuntimeException('report_migration_not_idempotent');
echo "ONSITE_PROJECT_REPORTS_MIGRATION_PASS\n";
$db->exec("INSERT INTO office_projects VALUES(10,'Fixture A'),(20,'Fixture B')");
$db->exec("INSERT INTO office_operator_accounts VALUES(1,1),(2,1),(3,1),(4,0)");
$db->exec("INSERT INTO office_project_memberships VALUES(10,1,'manage'),(10,2,'read'),(20,3,'manage'),(10,4,'manage')");
$db->exec("INSERT INTO office_inzet_people(id,display_name,active) VALUES(101,'Fixture A',1),(102,'Fixture B',1),(103,'Fixture C',1),(104,'Inactive',0)");
$db->exec("INSERT INTO office_inzet_project_team(project_id,person_id) VALUES(10,101),(10,102),(20,103),(10,104)");
$db->exec("INSERT INTO office_project_wbs_nodes(id,project_id,code,title,description) VALUES(11,10,'WP-1','Kozijnen','Fixture')");
$tokens=[101=>str_repeat('A',43),102=>str_repeat('B',43),103=>str_repeat('C',43),104=>str_repeat('D',43)];
foreach($tokens as $person=>$token){
    $stmt=$db->prepare('INSERT INTO office_onsite_device_tokens(token_hash,person_id) VALUES(?,?)');
    $stmt->execute([hash('sha256',$token),$person]);
}
$db->exec("INSERT INTO office_inzet_personnel_details(person_id,preferred_language) VALUES(101,'uk')");
$bootstrapRepo=new \Brebo\Office\Inzet\OnSiteBootstrapRepository($db);
$bootstrapService=new \Brebo\Office\Inzet\OnSiteBootstrapService(new \Brebo\Office\Inzet\OnSiteDeviceTokenRepository($db));
$snapshot=$bootstrapService->bootstrap($tokens[101],static fn($id)=>[],static fn($id)=>$bootstrapRepo->workspace($id,true));
if($snapshot['status']!==200||$snapshot['body']['employee']!==['id'=>'101','display_name'=>'Fixture A','language'=>'uk']
  ||$snapshot['body']['projects']!==[['id'=>'10','name'=>'Fixture A','zones'=>[]]])throw new RuntimeException('canonical_workspace_fixture_failed');
$other=$bootstrapService->bootstrap($tokens[103],static fn($id)=>[],static fn($id)=>$bootstrapRepo->workspace($id,true));
if($other['body']['projects']!==[['id'=>'20','name'=>'Fixture B','zones'=>[]]])throw new RuntimeException('workspace_project_isolation_failed');
echo "ONSITE_CANONICAL_WORKSPACE_PASS\n";

 // Native zones use existing Office building/project/team assignments, not a Drupal projection.
$db->exec('CREATE TEMPORARY TABLE office_buildings(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL)');
$db->exec('CREATE TEMPORARY TABLE office_project_buildings(project_id BIGINT UNSIGNED NOT NULL,building_id BIGINT UNSIGNED NOT NULL)');
$db->exec('CREATE TEMPORARY TABLE office_building_zones(id BIGINT UNSIGNED PRIMARY KEY,building_id BIGINT UNSIGNED NOT NULL,zone_name VARCHAR(160),latitude DECIMAL(10,7),longitude DECIMAL(10,7),radius_metres DECIMAL(9,2),active TINYINT NOT NULL)');
$db->exec('INSERT INTO office_buildings VALUES(1,1),(2,1),(3,0)');
$db->exec('INSERT INTO office_project_buildings VALUES(10,1),(20,2),(10,3)');
$db->exec("INSERT INTO office_building_zones VALUES(11,1,'Entry',51.5,4.3,100,1),(12,1,'Inactive zone',51.5,4.3,100,0),(13,2,'Other team',51.5,4.3,100,1),(14,3,'Inactive building',51.5,4.3,100,1),(15,1,'Oversized',51.5,4.3,1500,1),(16,1,'Invalid latitude',91,4.3,100,1)");
$nativeLoad=static fn($id)=>$bootstrapRepo->forEmployee($id,true);
$workspaceLoad=static fn($id)=>$bootstrapRepo->workspace($id,true);
$native=$bootstrapService->bootstrap($tokens[101],$nativeLoad,$workspaceLoad);
if($native['status']!==200 || $native['body']['employee']['display_name']!=='Fixture A'
    ||count($native['body']['projects'])!==1 ||$native['body']['projects'][0]['id']!=='10'
    ||array_column($native['body']['projects'][0]['zones'],'id')!==['11'])throw new RuntimeException('native_bootstrap_scope_failed');
$nativeOther=$bootstrapService->bootstrap($tokens[103],$nativeLoad,$workspaceLoad);
if($nativeOther['status']!==200||array_column($nativeOther['body']['projects'][0]['zones'],'id')!==['13'])throw new RuntimeException('native_other_team_failed');
if($bootstrapService->bootstrap($tokens[104],$nativeLoad,$workspaceLoad)['status']!==401
  ||$bootstrapService->bootstrap(str_repeat('Z',43),$nativeLoad,$workspaceLoad)['status']!==401)throw new RuntimeException('native_device_guard_failed');
$db->exec('UPDATE office_onsite_device_tokens SET revoked_at=UTC_TIMESTAMP() WHERE person_id=102');
if($bootstrapService->bootstrap($tokens[102],$nativeLoad,$workspaceLoad)['status']!==401)throw new RuntimeException('native_revocation_guard_failed');
$db->exec('UPDATE office_onsite_device_tokens SET revoked_at=NULL WHERE person_id=102');
$db->exec('DELETE FROM office_project_buildings WHERE project_id=20');
$withoutZone=$bootstrapService->bootstrap($tokens[103],$nativeLoad,$workspaceLoad);
if($withoutZone['status']!==200||$withoutZone['body']['projects']!==[['id'=>'20','name'=>'Fixture B','zones'=>[]]])throw new RuntimeException('native_project_without_zones_failed');
foreach(['office_building_zones','office_project_buildings','office_buildings'] as $table)$db->exec('DROP TEMPORARY TABLE '.$table);
$endpoint=file_get_contents($root.'/public/onsite-bootstrap.php');
if(!str_contains($endpoint,'$repository->forEmployee($employeeId, $nativeBuildingZones)')
  ||!str_contains($endpoint,'OFFICE_ONSITE_NATIVE_BUILDING_ZONES_VERIFIED')
  ||!str_contains($endpoint,'OFFICE_NATIVE_BUILDING_ZONES_SCHEMA_VERIFIED')
  ||!str_contains($endpoint,'OFFICE_ONSITE_ZONE_SYNC_VERIFIED'))throw new RuntimeException('native_bootstrap_route_contract_failed');
echo "ONSITE_NATIVE_BOOTSTRAP_SCOPE_PASS\n";

$packages=new OnSiteWorkPackageRepository($db);
$packages->release(1,10,11,1,0,'Fixture',[101],[]);
$folder=sys_get_temp_dir().'/onsite-report-fixture-'.bin2hex(random_bytes(12));
if(!mkdir($folder,0700))throw new RuntimeException('private_fixture_storage_failed');
$cleanup=static function(string $dir)use(&$cleanup):void{
    foreach(scandir($dir)?:[] as $name){
        if($name==='.'||$name==='..')continue;$path=$dir.'/'.$name;
        if(is_dir($path)&&!is_link($path))$cleanup($path);else unlink($path);
    }rmdir($dir);
};
$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('FAIL '.$label);$checks++;};
$reject=static function(callable $fn,string $label)use($check):void{
    try{$fn();}catch(DomainException|InvalidArgumentException $e){$check(true,$label);return;}$check(false,$label);
};
$event=static fn(int $i):string=>sprintf('00000000-0000-4000-8000-%012d',$i);
$request=static fn(int $i,array $overrides=[]):array=>array_replace([
    'contract'=>'onsite-project-report-v1','event_id'=>$event($i),'project_id'=>'10',
    'wbs_node_id'=>'11','release_revision'=>1,'kind'=>'progress','source_language'=>'pl',
    'original_text'=>'Wymiar 1200 mm','material_request'=>null,'photos'=>[]],$overrides);
try{
    $storage=new OfficePrivateFileStorage($folder);$repo=new OnSiteProjectReports($db,$storage);
    $img=imagecreatetruecolor(20,10);imagefill($img,0,0,imagecolorallocate($img,80,120,160));
    ob_start();imagejpeg($img,null,90);$jpeg=ob_get_clean();imagedestroy($img);
    // A JPEG APP1 segment carrying a fictitious metadata marker must not be stored.
    $marker="Exif\0\0SYNTHETIC_GPS_MARKER";
    $withMetadata=substr($jpeg,0,2)."\xff\xe1".pack('n',strlen($marker)+2).$marker.substr($jpeg,2);
    $photo=base64_encode($withMetadata);
    $reject(fn()=>$repo->submit(str_repeat('Z',43),$request(1)),'invalid device');
    $reject(fn()=>$repo->submit($tokens[104],$request(1)),'inactive employee');
    $reject(fn()=>$repo->submit($tokens[103],$request(1)),'cross project');
    $reject(fn()=>$repo->submit($tokens[102],$request(1)),'unassigned work package');
    $reject(fn()=>$repo->submit($tokens[101],$request(1,['person_id'=>102])),'client identity rejected');
    $reject(fn()=>$repo->submit($tokens[101],$request(1,['photos'=>['!bad']])),'invalid base64');
    $reject(fn()=>$repo->submit($tokens[101],$request(1,['photos'=>[$photo,$photo,$photo]])),'photo count bound');
    $reject(fn()=>$repo->submit($tokens[101],$request(1,['original_text'=>' '])),'empty report');
    $reject(fn()=>$repo->submit($tokens[101],$request(1,['kind'=>'material_request','material_request'=>['material'=>'Fixture','quantity'=>'0','unit'=>'stuk','needed_on'=>'2026-12-10','delivery_location'=>'Fixture']])),'invalid quantity');
    $payload=$request(1,['photos'=>[$photo,$photo]]);
    $receipt=$repo->submit($tokens[101],$payload);
    $check($receipt['event_id']===$event(1)&&$receipt['duplicate']===false,'report received');
    $check($repo->submit($tokens[101],$payload)['duplicate']===true,'idempotent exact retry');
    $check((int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn()===2,'two document identities no duplicate upload');
    $check((int)$db->query('SELECT COUNT(*) FROM office_document_originals')->fetchColumn()===1,'reuse immutable binary');
    $reject(fn()=>$repo->submit($tokens[101],$request(1,['original_text'=>'changed'])),'changed retry denied');
    $reject(fn()=>$repo->submit($tokens[102],$payload),'other employee cannot replay receipt');
    $reject(fn()=>$repo->forManager(2,10),'read-only operator cannot review inbox');
    $reject(fn()=>$repo->forManager(3,10),'cross-project manager denied');
    $reject(fn()=>$repo->forManager(4,10),'inactive manager denied');
    $reject(fn()=>$repo->overviewForManager(2,10),'overview reader denied');
    $reject(fn()=>$repo->overviewForManager(3,10),'overview cross-project denied');
    $reject(fn()=>$repo->overviewForManager(4,10),'overview inactive manager denied');
    $overview=$repo->overviewForManager(1,10);
    $check(count($overview)===1&&$overview[0]['event_id']===$event(1)&&!isset($overview[0]['original_text']),'overview pending metadata only');
    $rows=$repo->forManager(1,10);
    $check(count($rows)===1&&$rows[0]['original_text']==='Wymiar 1200 mm'&&$rows[0]['source_language']==='pl'
        &&$rows[0]['display_name']==='Fixture A'&&$rows[0]['package_code']==='WP-1','source and package provenance preserved');
    $doc=(int)$rows[0]['photos'][0]['document_id'];
    $file=$repo->managerPhoto(1,10,$event(1),$doc);$bytes=file_get_contents($file['path']);
    $check($file['mime_type']==='image/jpeg'&&!str_contains($bytes,'SYNTHETIC_GPS_MARKER'),'metadata removed from stored raster');
    $reject(fn()=>$repo->managerPhoto(3,10,$event(1),$doc),'cross-project photo access denied');
    $reject(fn()=>$repo->managerPhoto(1,10,$event(2),$doc),'photo not assigned to report');
    $check(count($repo->forDevice($tokens[101]))===1&&$repo->forDevice($tokens[102])===[],'receipts isolated per employee');
    $repo->review(1,10,$event(1),'Fixture vervolgactie');
    $check($repo->overviewForManager(1,10)===[],'reviewed report disappears from pending overview');
    $check($repo->forDevice($tokens[101])[0]['reviewed_at']!==null,'personal review status');
    $reject(fn()=>$repo->review(1,10,$event(1),'overwrite'),'immutable review');
    $reject(fn()=>$repo->review(2,10,$event(1),'wrong role'),'review role denied');
    $material=['material'=>'Glas','quantity'=>'2.5','unit'=>'m2','needed_on'=>'2026-12-12','delivery_location'=>'Blok A'];
    $repo->submit($tokens[102],$request(2,['wbs_node_id'=>null,'release_revision'=>null,'kind'=>'material_request','original_text'=>'','material_request'=>$material]));
    $check($repo->forManager(1,10)[0]['material_request']===$material,'structured material request no order');
    $reject(fn()=>$repo->submit($tokens[101],$request(3,['photos'=>[$photo,base64_encode('not an image')]])),'invalid second photo rejected');
    $check((int)$db->query('SELECT COUNT(*) FROM office_onsite_project_reports')->fetchColumn()===2
        &&(int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn()===2,'failed report rolls back document rows');
    $packages->release(1,10,11,1,1,'New',[102],[]);
    $check($repo->submit($tokens[101],$payload)['duplicate']===true,'previously accepted retry survives revision change');
    $reject(fn()=>$repo->submit($tokens[101],$request(4)),'stale work package denied');
    $repo->submit($tokens[102],$request(4,['release_revision'=>2]));
    $db->exec('DELETE FROM office_inzet_project_team WHERE project_id=10 AND person_id=102');
    $check($repo->forDevice($tokens[102])===[],'removed assignment removes receipt visibility');
    $reject(fn()=>$repo->submit($tokens[102],$request(5,['release_revision'=>2])),'removed team denied');
    $db->exec('UPDATE office_onsite_device_tokens SET revoked_at=UTC_TIMESTAMP() WHERE person_id=101');
    $reject(fn()=>$repo->forDevice($tokens[101]),'revoked device denied');
    $reject(fn()=>$repo->submit($tokens[101],$payload),'revoked device cannot replay');
    // PDF-only report uses the same private registry, authorization and receipt ledger.
    $pdf="%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    $document=['filename'=>'Fictieve tekening.pdf','base64'=>base64_encode($pdf)];
    $docReport=$request(6,['project_id'=>'20','wbs_node_id'=>null,'release_revision'=>null,
        'original_text'=>'','documents'=>[$document]]);
    $reject(fn()=>$repo->submit($tokens[101],$docReport),'revoked device cannot submit PDF');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($docReport,['project_id'=>'10'])),'PDF cross-project denied');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($docReport,['documents'=>[
        ['filename'=>'../bad.pdf','base64'=>base64_encode($pdf)]]])),'unsafe filename denied');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($docReport,['documents'=>[
        ['filename'=>'bad.pdf','base64'=>base64_encode('not a PDF')]]])),'wrong document content denied');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($docReport,['photos'=>[$photo,$photo]])),'total attachment bound');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($docReport,['documents'=>[$document,$document]])),'PDF count bound');
    $docReceipt=$repo->submit($tokens[103],$docReport);
    $check($docReceipt['event_id']===$event(6)&&!$docReceipt['duplicate'],'PDF-only report receipt');
    $check($repo->submit($tokens[103],$docReport)['duplicate']===true,'PDF retry idempotent');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($docReport,['documents'=>[
        ['filename'=>'changed.pdf','base64'=>base64_encode($pdf)]]])),'PDF changed retry denied');
    $docRows=$repo->forManager(3,20);
    $check(count($docRows)===1&&$docRows[0]['photos']===[]&&count($docRows[0]['documents'])===1
      &&$docRows[0]['documents'][0]['original_filename']===$document['filename'],'PDF separate from photos');
    $pdfId=(int)$docRows[0]['documents'][0]['document_id'];
    $pdfFile=$repo->managerAttachment(3,20,$event(6),$pdfId);
    $check($pdfFile['mime_type']==='application/pdf'&&file_get_contents($pdfFile['path'])===$pdf,'exact private PDF download');
    $reject(fn()=>$repo->managerAttachment(1,20,$event(6),$pdfId),'cross-project document read denied');
    $reject(fn()=>$repo->managerPhoto(3,20,$event(6),$pdfId),'PDF cannot be served as photo');
    $check(count($repo->forDevice($tokens[103]))===1,'personal PDF receipt');
    // A deliberately attached voice note needs no AI/provider/translation flags.
    $samples=str_repeat(chr(0),6400);
    $wave='RIFF'.pack('V',strlen($samples)+36).'WAVEfmt '.pack('VvvVVvv',16,1,1,16000,32000,2,16)
        .'data'.pack('V',strlen($samples)).$samples;
    $voiceReport=$request(7,['project_id'=>'20','wbs_node_id'=>null,'release_revision'=>null,
        'original_text'=>'','voice'=>base64_encode($wave)]);
    $reject(fn()=>$repo->submit($tokens[103],array_replace($voiceReport,['voice'=>base64_encode('not audio')])),'invalid voice rejected');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($voiceReport,['photos'=>[$photo,$photo]])),'voice attachment bound');
    $reject(fn()=>$repo->submit($tokens[103],array_replace($voiceReport,['project_id'=>'10'])),'voice cross-project denied');
    $voiceReceipt=$repo->submit($tokens[103],$voiceReport);
    $check($voiceReceipt['event_id']===$event(7)&&!$voiceReceipt['duplicate'],'voice-only report receipt');
    $check($repo->submit($tokens[103],$voiceReport)['duplicate']===true,'voice retry idempotent');
    $voiceRows=array_column($repo->forManager(3,20),null,'event_id');
    $voiceRow=$voiceRows[$event(7)];
    $check($voiceRow['photos']===[]&&$voiceRow['documents']===[]&&count($voiceRow['voice'])===1,'voice separate from photos and documents');
    $voiceId=(int)$voiceRow['voice'][0]['document_id'];
    $voiceFile=$repo->managerAttachment(3,20,$event(7),$voiceId);
    $check($voiceFile['mime_type']==='audio/wav'&&file_get_contents($voiceFile['path'])===$wave,'exact private voice download');
    $reject(fn()=>$repo->managerAttachment(1,20,$event(7),$voiceId),'cross-project voice read denied');
    $size=strlen($wave);
    $check(OnSiteProjectReports::voiceByteRange('bytes=0-1',$size)===[0,1],'audio probe range');
    $check(OnSiteProjectReports::voiceByteRange('bytes=44-',$size)===[44,$size-1],'audio open end range');
    $check(OnSiteProjectReports::voiceByteRange('bytes=-16',$size)===[$size-16,$size-1],'audio suffix range');
    $check(OnSiteProjectReports::voiceByteRange('bytes=0-999999',$size)===[0,$size-1],'audio clamp end range');
    foreach(['bytes=0-1,4-5','bytes='.$size.'-','bytes=9-3','bytes=-0','bytes=-','items=0-1'] as $invalid)
        $check(OnSiteProjectReports::voiceByteRange($invalid,$size)===null,'invalid audio range denied');
    $reject(fn()=>$repo->managerAttachment(3,20,$event(6),$voiceId),'voice cannot be played via unrelated event');
    $check(count($repo->forDevice($tokens[103]))===2,'personal voice receipt');
    require_once $root.'/src/Dashboard/OfficeProjectActivity.php';
    $activity=\Brebo\Office\Dashboard\OfficeProjectActivity::class;
    $a=$activity::rows($db,'1');$b=$activity::rows($db,'3');
    $check(count($a)===3&&count($b)===2,'activity list uses existing manager project scope');
    $check($activity::rows($db,'2')===[]&&$activity::rows($db,'4')===[]&&$activity::rows($db,'01')===[],
        'activity denies read-only, inactive and noncanonical identity');
    $aById=array_column($a,null,'event_id');$bById=array_column($b,null,'event_id');
    $check((int)$aById[$event(1)]['photos']===2&&$aById[$event(1)]['reviewed_at']!==null
        &&$a[0]['reviewed_at']===null,'photos bundled per report and pending before reviewed');
    $check((int)$bById[$event(6)]['documents']===1&&(int)$bById[$event(7)]['voice']===1,
        'PDF and voice counted independently');
    $html=$activity::render($a);
    $check(str_contains($html,'#melding-'.$event(1))&&str_contains($html,'2 foto')
        &&str_contains($html,'Actie vereist')&&str_contains($html,'Beoordeeld')
        &&!str_contains($html,'Wymiar 1200 mm')&&!str_contains($html,'Fixture B'),
        'activity renders exact links and no report text or unrelated project');
    $feed=$activity::notificationFeed($db,'1');$feedB=$activity::notificationFeed($db,'3');
    $check($feed['available']===true&&$feed['operator']==='1'
        &&$feed['pending']===2&&count($feed['items'])===2,'notification exact pending count and operator scope');
    $check($feedB['pending']===2&&count($feedB['items'])===2,'notification second manager sees only own project');
    foreach(['2','4','01'] as $denied)$check($activity::notificationFeed($db,$denied)['items']===[],'notification denies unprivileged operator');
    $encoded=json_encode($feed,JSON_THROW_ON_ERROR);
    $check(!str_contains($encoded,'Fixture B')&&!str_contains($encoded,'Wymiar 1200 mm')
        &&!str_contains($encoded,$event(1))&&!str_contains($encoded,'original_text'),'notification excludes reviewed and private payload');
    $check($activity::panel($db,'1')==='','activity panel disabled without test gates');
    $check(!OnSiteProjectReportRuntime::enabled(),'new feature disabled without all test gates');
    $sample=['kind'=>'progress','original_text'=>'Acht kozijnen geplaatst, maar bij B12 is het glas gebarsten.'];
    $check(OnSiteProjectReports::categories($sample)===['progress','defect'],'one report has two categories');
    $sample['original_text']='';
    $check(OnSiteProjectReports::categories($sample)===['review'],'photo without text requires review');
    $sample['automatic_language']=[['status'=>'translated','translated_text'=>'Twee glaslatten nodig.']];
    $check(OnSiteProjectReports::categories($sample)===['material_request'],'translated speech yields a category');
    echo "ONSITE_PROJECT_REPORTS_MARIADB_PASS checks=".$checks."\n";
    require_once __DIR__.'/OfficeOnSiteOfficeMessagesFixture.php';
    verifyOnSiteOfficeMessages($db,$root,$storage,$tokens,$doc,$event(1));
}finally{$cleanup($folder);}
