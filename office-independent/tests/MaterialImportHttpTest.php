<?php
declare(strict_types=1);
// Explicit disposable CI database. Never use application runtime credentials here.
if(getenv('MATERIAL_TEST_DATABASE')!=='office_material_import_test')throw new RuntimeException('Disposable test database required');
$dsn='mysql:host=127.0.0.1;dbname=office_material_import_test;charset=utf8mb4';
$db=new PDO($dsn,'root',getenv('MATERIAL_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach([
 'CREATE TABLE office_operator_accounts(id VARCHAR(128) PRIMARY KEY,username VARCHAR(190),can_edit_crm TINYINT,active TINYINT)',
 'CREATE TABLE office_operator_sessions(token_hash CHAR(64) PRIMARY KEY,operator_id VARCHAR(128),expires_at DATETIME,revoked_at DATETIME NULL)',
 'CREATE TABLE office_module_permissions(operator_id VARCHAR(128),module VARCHAR(32),permission VARCHAR(32))'

]as$sql)$db->exec($sql);
$db->exec('CREATE TABLE office_development_migrations(migration_id VARCHAR(191) PRIMARY KEY,checksum CHAR(64) NOT NULL) ENGINE=InnoDB');
require_once __DIR__.'/../deployment/vps/material-catalog-migrate.php';
if(materialCatalogMigrate($db,dirname(__DIR__),false)!=='PENDING_EMPTY_TARGET')throw new RuntimeException('Expected empty target plan');
if((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='brebo_supplier'")->fetchColumn()!==0)throw new RuntimeException('Plan wrote schema');
if(materialCatalogMigrate($db,dirname(__DIR__),true)!=='CREATED_REQUIRES_VERIFICATION_AND_ACTIVATION')throw new RuntimeException('Schema installation failed');
try {
 materialCatalogMigrate($db,dirname(__DIR__),true);
 throw new LogicException('Existing target was not rejected');
} catch(RuntimeException $e) {
 if($e->getMessage()!=='EXISTING_OR_PARTIAL_CATALOG_REQUIRES_RECONCILIATION')throw $e;
}
if((int)$db->query("SELECT COUNT(*) FROM office_development_migrations WHERE migration_id='canonical-material-catalog-20261212-v1'")->fetchColumn()!==1)throw new RuntimeException('Missing migration ledger');
echo "MATERIAL_CATALOG_MIGRATION=PASS\n";
require_once __DIR__.'/../src/Crm/OfficeCrmRelationsSchema.php';
foreach(\Brebo\Office\Crm\OfficeCrmRelationsSchema::statements()as$sql)$db->exec($sql);
$db->exec("CREATE TABLE office_test_site_administrators(operator_id VARCHAR(128) PRIMARY KEY)");
$db->exec("INSERT INTO office_test_site_administrators VALUES('alice')");
$db->exec("INSERT INTO office_crm_relations(id,relation_kind,display_name,status)VALUES(11,'company','Leverancier A','active'),(12,'company','Leverancier B','active'),(13,'company','Geen leverancier','active')");
$db->exec("INSERT INTO office_crm_relation_roles(relation_id,role_code)VALUES(11,'supplier'),(12,'supplier')");
require_once __DIR__.'/../deployment/vps/material-supplier-events-migrate.php';
if(materialSupplierEventsMigrate($db,dirname(__DIR__),false)!=='PENDING_SUPPLIER_EVENTS')throw new RuntimeException('Expected supplier migration plan');
if(materialSupplierEventsMigrate($db,dirname(__DIR__),true)!=='CREATED_REQUIRES_ACTIVATION')throw new RuntimeException('Supplier migration failed');
if(materialSupplierEventsMigrate($db,dirname(__DIR__),true)!=='ALREADY_REGISTERED')throw new RuntimeException('Supplier migration not idempotent');
$installer=file_get_contents(dirname(__DIR__).'/deployment/vps/material-catalog-install.sh');
$supplierHelper=file_get_contents(dirname(__DIR__).'/deployment/vps/material-supplier-events-migrate.php');
if(!is_string($installer)||!is_string($supplierHelper)||!str_contains($installer,sha1('blob '.strlen($supplierHelper)."\0".$supplierHelper))
    ||!str_contains($installer,'--plan-supplier-events|--apply-supplier-events')
    ||!str_contains($installer,'CONFIRM-OFFICE-TEST-MATERIAL-SUPPLIERS')
    ||!str_contains($installer,"'supplier-events'=>materialSupplierEventsMigrate")
    ||strpos($installer,'gzip -t "$backup"')>=strpos($installer,'php "$stage/run.php" --apply'))
    throw new RuntimeException('Supplier migration missing privileged backup-gated installer');
require_once __DIR__.'/../deployment/vps/material-supplier-profiles-migrate.php';
if(materialSupplierProfilesMigrate($db,dirname(__DIR__),false)!=='PENDING_SUPPLIER_PROFILES')throw new RuntimeException('Expected profile migration plan');
if((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_material_supplier_profile_revisions'")->fetchColumn()!==0)throw new RuntimeException('Profile plan wrote schema');
if(materialSupplierProfilesMigrate($db,dirname(__DIR__),true)!=='CREATED_REQUIRES_ACTIVATION')throw new RuntimeException('Profile migration failed');
if(materialSupplierProfilesMigrate($db,dirname(__DIR__),true)!=='ALREADY_REGISTERED')throw new RuntimeException('Profile migration not idempotent');
$profileHelper=file_get_contents(dirname(__DIR__).'/deployment/vps/material-supplier-profiles-migrate.php');
if(!is_string($profileHelper)||!str_contains($installer,sha1('blob '.strlen($profileHelper)."\0".$profileHelper))
    ||!str_contains($installer,'--plan-supplier-profiles|--apply-supplier-profiles')
    ||!str_contains($installer,'CONFIRM-OFFICE-TEST-MATERIAL-SUPPLIER-PROFILES')
    ||!str_contains($installer,"'supplier-profiles'=>materialSupplierProfilesMigrate"))throw new RuntimeException('Profile migration missing privileged backup-gated installer');
echo "MATERIAL_SUPPLIER_PROFILE_MIGRATION=PASS\n";
require_once __DIR__.'/../src/Documents/OfficeDocumentRegistry.php';
foreach(\Brebo\Office\Documents\OfficeDocumentRegistry::schema()as$sql)$db->exec($sql);
$db->exec("INSERT INTO office_operator_accounts VALUES('alice','alice-test',0,1),('bob','bob-test',0,1),('charlie','charlie-test',0,1); INSERT INTO office_module_permissions VALUES('alice','materials','read'),('alice','materials','import'),('bob','materials','read'),('charlie','materials','read'),('charlie','materials','import'); INSERT INTO brebo_supplier(code,name,active)VALUES('CI-A','Leverancier A',1)");
$alice=str_repeat('a',64);$bob=str_repeat('b',64);$charlie=str_repeat('c',64);$q=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
foreach(['alice'=>$alice,'bob'=>$bob,'charlie'=>$charlie]as$id=>$token)$q->execute([hash('sha256',$token),$id,gmdate('Y-m-d H:i:s',time()+3600)]);
$root=sys_get_temp_dir().'/office-material-http-'.bin2hex(random_bytes(8));mkdir($root,0700);mkdir($root.'/public',0700);mkdir($root.'/storage',0700);
require_once __DIR__.'/MaterialMailCatalogueFixture.php';
$mailCatalogueTokens=mailCatalogueFixture($db,$root);
$page=realpath(__DIR__.'/../public/office-materials.php');
$nav=realpath(__DIR__.'/../src/Intake/OfficeNavigation.php');
file_put_contents($root.'/public/router.php',"<?php \$_SERVER['HTTPS']='on'; if((\$_SERVER['HTTP_X_CI_SOURCE_UNRECONCILED']??'')==='1')putenv('OFFICE_TEST_MATERIAL_SOURCE_RECONCILED=disabled'); if((\$_SERVER['HTTP_X_CI_SALES_DISABLED']??'')==='1')putenv('OFFICE_TEST_MATERIAL_SALES_PUBLICATION_ENABLED=disabled'); if((\$_SERVER['HTTP_X_CI_GENERIC_PUBLICATION_DISABLED']??'')==='1')putenv('OFFICE_TEST_MATERIAL_GENERIC_MAIL_PUBLICATION_ENABLED=disabled'); require ".var_export($nav,true)."; \\Brebo\\Office\\Intake\\OfficeNavigation::register(); require ".var_export($page,true).";");
$env=getenv();unset($env['BREBO_DOCUMENT_EXTRACTION_ENDPOINT'],$env['DOCUMENT_EXTRACTION_TOKEN']);foreach(['OFFICE_BASE_PATH'=>'/office-test','OFFICE_MATERIALS_ENABLED'=>'enabled','OFFICE_TEST_MATERIAL_SOURCE_RECONCILED'=>'enabled','OFFICE_TEST_MATERIAL_SUPPLIER_MANAGEMENT_ENABLED'=>'enabled','OFFICE_TEST_NAV_V2_ENABLED'=>'enabled','OFFICE_PUBLIC_HOST'=>'office-materials.test','OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>'root','OFFICE_INTAKE_DB_PASSWORD'=>getenv('MATERIAL_TEST_PASSWORD')?:'','OFFICE_MATERIALS_CANONICAL_SCHEMA_VERIFIED'=>'enabled','OFFICE_MATERIALS_CANONICAL_PDO_DSN'=>$dsn,'OFFICE_MATERIALS_CANONICAL_DB_USER'=>'root','OFFICE_MATERIALS_CANONICAL_DB_PASSWORD'=>getenv('MATERIAL_TEST_PASSWORD')?:'','OFFICE_DOCUMENT_STORAGE_ROOT'=>$root.'/storage','OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED'=>'enabled','OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT'=>$root.'/mail-storage','OFFICE_TEST_MATERIAL_SALES_PUBLICATION_ENABLED'=>'enabled','OFFICE_TEST_MATERIAL_SUPPLIER_PROFILES_ENABLED'=>'enabled','OFFICE_TEST_MATERIAL_GENERIC_MAIL_PUBLICATION_ENABLED'=>'enabled','OFFICE_TEST_CRM_ENABLED'=>'enabled','OFFICE_CRM_AUTH_MODE'=>'session_only','OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_RELATIONS_WRITE_ENABLED'=>'enabled']as$key=>$value)$env[$key]=$value;
putenv('OFFICE_BASE_PATH=/office-test');require_once __DIR__.'/../src/Intake/OfficeMount.php';$sessionName=\Brebo\Office\Intake\OfficeMount::cookieName('session');
$port=random_int(18000,22000);$pipes=[];$process=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$root.'/public',$root.'/public/router.php'],[['pipe','r'],['file',$root.'/server.log','a'],['file',$root.'/server.log','a']],$pipes,null,$env);
if(!is_resource($process))throw new RuntimeException('PHP test server could not start');
$cookies=[];
$request=static function(?string $token,array $post=[],string $query='',string $origin='https://office-materials.test',bool $unreconciled=false,bool $salesDisabled=false,bool $genericPublicationDisabled=false)use($port,$sessionName,&$cookies):array{
 $headers=['Host: office-materials.test','Origin: '.$origin];if($unreconciled)$headers[]='X-CI-Source-Unreconciled: 1';if($salesDisabled)$headers[]='X-CI-Sales-Disabled: 1';if($genericPublicationDisabled)$headers[]='X-CI-Generic-Publication-Disabled: 1';$jar=$cookies;if($token!==null)$jar[$sessionName]=$token;
 if($jar!==[])$headers[]='Cookie: '.implode('; ',array_map(static fn(string $k,string $v):string=>$k.'='.$v,array_keys($jar),array_values($jar)));
 $curl=curl_init('http://127.0.0.1:'.$port.'/office-test/materialen'.$query);
 curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$cookies):int{if(preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i',$line,$m))$cookies[$m[1]]=$m[2];return strlen($line);}]);
 if($post!==[])curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($post)]);
 $body=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
 $errno=curl_errno($curl);$elapsed=(float)curl_getinfo($curl,CURLINFO_TOTAL_TIME);
 curl_close($curl);
 // Connection startup is polled below; after startup, report transport failures
 // without treating them as successful application-level rejections.
 if($token!==null&&($body===false||$status===0))throw new RuntimeException(sprintf('Material HTTP transport failed: cURL %d after %.3f seconds (%s)',$errno,$elapsed,$query));
 return ['status'=>$status,'body'=>(string)$body];
};
$expect=static function(bool $yes,string $message):void{if(!$yes)throw new RuntimeException($message);};
$hidden=static function(string $body,string $name):string{if(!preg_match('/name="'.preg_quote($name,'/').'" value="([^"]+)"/',$body,$m))throw new RuntimeException('Hidden field not found: '.$name);return html_entity_decode($m[1],ENT_QUOTES,'UTF-8');};
try{
 for($i=0;$i<100;$i++){if($request(null)['status']>0)break;usleep(100000);}
 $expect($request(null)['status']===302,'anonymous request must redirect to Office login');
 $first=$request($alice);$expect($first['status']===200,'authorized import screen');$supplierForm=$request($alice,[],'?view=suppliers');$csrf=$hidden($supplierForm['body'],'csrf');
 $expect(str_contains($first['body'],'data-office-theme="brebo-2026"')&&str_contains($first['body'],'office-global-nav-v2')&&str_contains($first['body'],'Resources / Materialen en prijzen'),'materials uses the registered shared Office shell');
 $expect(!str_contains($first['body'],'<style>'),'no private inline stylesheet');
 $supplierPage=$request($alice,[],'?view=suppliers');$expect($supplierPage['status']===200&&str_contains($supplierPage['body'],'CI-A')&&str_contains($supplierPage['body'],'Leverancier A'),'canonical supplier directory');
 $supplierEmpty=$request($alice,[],'?view=suppliers&supplier_q=not-found');$expect($supplierEmpty['status']===200&&str_contains($supplierEmpty['body'],'Geen leveranciers gevonden.'),'supplier search before pagination');
 $bind=['action'=>'supplier_bind','csrf'=>$csrf,'relation_id'=>'11','mode'=>'link','supplier_code'=>'CI-A','reason'=>'CI verified existing supplier','confirm'=>'1'];
 $expect($request($bob,$bind,'?view=suppliers')['status']===403,'read-only cannot bind');
 $expect($request($charlie,$bind,'?view=suppliers')['status']===403,'import right alone cannot bind');
 $expect($request($alice,$bind,'?view=suppliers','https://office-materials.test',true)['status']===403,'unreconciled source blocks supplier mutation');
 $expect($request($alice,['action'=>'preview','csrf'=>$csrf], '', 'https://office-materials.test',true)['status']===403,'unreconciled source blocks native import');
 $expect((int)$db->query('SELECT COUNT(*) FROM office_material_supplier_events')->fetchColumn()===0,'rejected actions leave no audit or binding');
 $expect($request($alice,$bind,'?view=suppliers','https://other.test')['status']===403,'supplier origin check');
 $expect($request($alice,array_replace($bind,['csrf'=>'bad']),'?view=suppliers')['status']===403,'supplier CSRF check');
 $new=array_replace($bind,['relation_id'=>'12','mode'=>'create','supplier_code'=>'','reason'=>'CI new CRM supplier']);
 $expect($request($alice,$new,'?view=suppliers')['status']===422,'existing active supplier must be reconciled first');
 $expect($request($alice,array_replace($bind,['relation_id'=>'13']),'?view=suppliers')['status']===422,'CRM supplier role required');
 $expect($request($alice,$bind,'?view=suppliers')['status']===303,'existing canonical supplier bound');
 $expect((int)$db->query("SELECT relation_id FROM office_crm_external_identities WHERE provider_code='material_catalog' AND external_id='1'")->fetchColumn()===11,'CRM identity reused');
 $expect($request($alice,$bind,'?view=suppliers')['status']===422,'duplicate binding rejected');
 $expect($request($alice,$new,'?view=suppliers')['status']===303,'new canonical supplier from CRM');
 $expect((int)$db->query('SELECT COUNT(*) FROM brebo_supplier')->fetchColumn()===2,'no duplicate supplier');
 $expect((int)$db->query("SELECT COUNT(*) FROM office_material_supplier_events WHERE actor_operator_id='alice'")->fetchColumn()===2,'both bindings audited');
 $expect($request($alice,$new,'?view=suppliers')['status']===422,'new supplier retry rejected');
 $expect($request($alice,['action'=>'preview','csrf'=>'wrong'])['status']===403,'invalid CSRF rejected');
 $preview=$request($alice,['action'=>'preview','csrf'=>$csrf,'source_mode'=>'text','source_text'=>"Leverancier;Artikelcode;Omschrijving;Prijs;Eenheid\nLeverancier A;000123;Schroeven;45,00;st"]);
 $expect($preview['status']===200&&str_contains($preview['body'],'000123'),'text becomes editable review');$review=$hidden($preview['body'],'review_token');
 $publish=['action'=>'publish','csrf'=>$csrf,'review_token'=>$review,'visible_rows'=>'0','supplier_id'=>'1','currency'=>'EUR','price_date'=>'2026-11-13','number_format'=>'nl','price_is_ex_vat'=>'1','rows'=>[['selected'=>'1','supplier'=>'Leverancier A','article_code'=>'000123','description'=>'Schroeven','price'=>'45,00','price_quantity'=>'100','unit'=>'st','discount_percentage'=>'10']]];
 $saved=$request($alice,$publish);$expect($saved['status']===200&&str_contains($saved['body'],'Materialen en prijsversies opgeslagen'),'review published');
 $expect((string)$db->query('SELECT net_price FROM brebo_article_price')->fetchColumn()==='0.4050','normalized price persisted through real HTTP route');
 $expect(str_contains($saved['body'],'0,4050')&&str_contains($saved['body'],'alice-test'),'saved price and approving person visible in shared catalogue');
 $expect((string)$db->query('SELECT actor_id FROM brebo_material_import_reviews')->fetchColumn()==='alice','authenticated author persisted');
 $expect((int)$db->query('SELECT COUNT(*) FROM office_document_originals')->fetchColumn()===1,'one immutable original');
 $repeated=$request($alice,$publish);$expect($repeated['status']===422,'consumed review cannot be resubmitted');$expect((int)$db->query('SELECT COUNT(*) FROM brebo_article_price')->fetchColumn()===1,'HTTP retry cannot duplicate prices');
 $variant=$request($alice,['action'=>'preview','csrf'=>$csrf,'source_mode'=>'text','source_text'=>"Leverancier;Artikelcode;Omschrijving;Prijs;Eenheid;Bronprijseenheid;Gebruikseenheden per prijseenheid\nLeverancier A;H4000;Fictief profiel;18,00;m;handelslengte;4"]);
 $expect($variant['status']===200&&str_contains($variant['body'],'value="handelslengte"'),'supplier price basis available for review');
 $variantPost=$publish;
 $variantPost['review_token']=$hidden($variant['body'],'review_token');
 $variantPost['rows'][0]=array_replace($publish['rows'][0],['article_code'=>'H4000','description'=>'Fictief profiel','price'=>'18,00','price_quantity'=>'1','unit'=>'m','discount_percentage'=>'0','source_price_unit'=>'handelslengte','use_per_price_unit'=>'4','stock_profile_key'=>'wood-44x69','stock_length_mm'=>'4000','stock_pack_size'=>'1','stock_price_basis'=>'handelslengte']);
 $result=$request($alice,$variantPost);
 $expect($result['status']===200&&str_contains($result['body'],'Materialen en prijsversies opgeslagen'),'reviewed trade length published via HTTP');
 $expect((string)$db->query('SELECT net_price FROM brebo_article_price ORDER BY id DESC LIMIT 1')->fetchColumn()==='4.5000','source price per length converted per metre');
 $ids=$db->query("SELECT sa.id,p.id AS price_id FROM brebo_supplier_article sa JOIN brebo_article_price p ON p.supplier_article_id=sa.id WHERE sa.supplier_article_no='H4000'")->fetch(PDO::FETCH_ASSOC);
 require_once __DIR__.'/../src/Materials/MaterialCatalogReadModel.php';
 $reviewReader=new \\Brebo\\Office\\Materials\\MaterialCatalogReadModel($db);
 $reviewedImport=(int)$db->query("SELECT catalog_import_id FROM brebo_article_price WHERE id=".(int)$ids['price_id'])->fetchColumn();
 $reviewedPrice=$reviewReader->reviewedPriceById((int)$ids['id'],(int)$ids['price_id'],$reviewedImport);
 $expect(is_array($reviewedPrice)&&$reviewedPrice['net_price']==='4.5000'
     &&$reviewedPrice['currency']==='EUR'&&$reviewedPrice['unit']==='m'
     &&preg_match('/^[a-f0-9]{64}$/D',$reviewedPrice['source_sha256'])===1,
     'exact reviewed material row and import hash resolve on canonical MariaDB');
 $details=$request($alice,[],'?'.http_build_query(['stock_article'=>$ids['id'],'stock_price'=>$ids['price_id']]));
 $expect($details['status']===200&&str_contains($details['body'],'4000 mm')&&str_contains($details['body'],'18.0000')&&str_contains($details['body'],'wood-44x69'),'reviewed stock variant can be read after persistence');
 $readOnly=$request($bob,[],'?'.http_build_query(['stock_article'=>$ids['id'],'stock_price'=>$ids['price_id']]));
 $expect($readOnly['status']===200&&str_contains($readOnly['body'],'4000 mm'),'existing material read ACL permits technical variant');
 $bad=$request($bob,[],'?'.http_build_query(['stock_article'=>$ids['id'],'stock_price'=>1]));
 $expect($bad['status']===200&&str_contains($bad['body'],'Geen actuele beoordeelde handelslengte'),'mismatched price fails closed');
 $bobPage=$request($bob);$expect($bobPage['status']===200,'read-only user can open screen');$expect($request($bob,[],'?view=suppliers')['status']===200,'read-only user can view existing suppliers');$expect($request($bob,['action'=>'preview','csrf'=>$csrf,'source_mode'=>'text','source_text'=>'x'])['status']===403,'read-only user cannot import');
 mailCatalogueHttpFixture($db,$mailCatalogueTokens,$request,$expect);
 genericMailCatalogueHttpFixture($db,$mailCatalogueTokens,$request,$expect,$hidden);
 supplierProfilesHttpFixture($db,$mailCatalogueTokens,$request,$expect,$hidden);
 genericMailPublicationHttpFixture($db,$mailCatalogueTokens,$request,$expect,$hidden);
 salesPublishHttpFixture($db,$mailCatalogueTokens,$request,$expect,$hidden);
 allBusinessMailCrmRecognitionFixture($db,$mailCatalogueTokens,$request,$expect);
 salesSupplierOnboardingHttpFixture($db,$mailCatalogueTokens,$request,$expect,$hidden);
 require_once __DIR__.'/MailCrmReceiptFixture.php';
 mailCrmReceiptFixture($db,$root,$expect);
 echo "MATERIAL_HTTP_MYSQL=PASS\n";
}catch(Throwable $e){
 // This server is disposable, uses only synthetic fixtures, and its log
 // is otherwise deleted at teardown. Keep the final diagnostics on failure.
 $log=@file($root.'/server.log',FILE_IGNORE_NEW_LINES);
 if(is_array($log))fwrite(STDERR,"Material fixture server tail:\n".implode("\n",array_slice($log,-30))."\n");
 throw $e;
}finally{
 proc_terminate($process);proc_close($process);
 $remove=static function(string $path)use(&$remove):void{foreach(scandir($path)?:[]as$name){if($name==='.'||$name==='..')continue;$child=$path.'/'.$name;if(is_dir($child))$remove($child);else unlink($child);}rmdir($path);};$remove($root);
}
