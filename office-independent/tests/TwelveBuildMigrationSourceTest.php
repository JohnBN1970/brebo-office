<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/deployment/vps/OfficeTwelveBuildSyncSchema.php';
require_once dirname(__DIR__).'/deployment/vps/OfficeTwelveBuildAutoLeadSchema.php';
require_once dirname(__DIR__).'/deployment/vps/OfficeTwelveBuildDetailSchema.php';

$root=realpath(dirname(__DIR__));
$source=OfficeTwelveBuildSyncSchema::source($root);
if(count($source['statements'])!==3||!preg_match('/^[a-f0-9]{64}$/D',$source['checksum'])) throw new RuntimeException('Migration source contract failed.');
$dir=sys_get_temp_dir().'/twelvebuild-schema-'.bin2hex(random_bytes(8));
mkdir($dir.'/schema',0700,true);
try{
    $path=$dir.'/'.OfficeTwelveBuildSyncSchema::SOURCE;
    file_put_contents($path,'DROP TABLE office_crm_leads;');
    $rejected=false;
    try{OfficeTwelveBuildSyncSchema::source($dir);}catch(RuntimeException $e){$rejected=$e->getMessage()==='TWELVEBUILD_SOURCE_CHANGED';}
    if(!$rejected) throw new RuntimeException('Altered source not rejected.');
    unlink($path);
    symlink($root.'/'.OfficeTwelveBuildSyncSchema::SOURCE,$path);
    $rejected=false;
    try{OfficeTwelveBuildSyncSchema::source($dir);}catch(RuntimeException $e){$rejected=$e->getMessage()==='TWELVEBUILD_SOURCE_UNSAFE';}
    if(!$rejected) throw new RuntimeException('Symlink source not rejected.');
}finally{
    @unlink($dir.'/'.OfficeTwelveBuildSyncSchema::SOURCE);
    @rmdir($dir.'/schema');
    @rmdir($dir);
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
try{
    OfficeTwelveBuildSyncSchema::plan($db,$root);
    throw new LogicException('Non-MySQL database accepted.');
}catch(RuntimeException $e){
    if($e->getMessage()!=='TWELVEBUILD_TEST_DB_REQUIRED')throw $e;
}
try{
    OfficeTwelveBuildAutoLeadSchema::plan($db);
    throw new LogicException('Auto-lead migration accepted non-MySQL database.');
}catch(RuntimeException $e){
    if($e->getMessage()!=='TWELVEBUILD_AUTO_TEST_DB_REQUIRED')throw $e;
}
$installer=file_get_contents($root.'/deployment/vps/twelvebuild-auto-leads-install.sh');
foreach(['OfficeTwelveBuildAutoLeadSchema.php','brebo-office-test-twelvebuild-auto-leads.service','twelvebuild-auto-leads-on-success.conf'] as $name){
    $contents=file_get_contents($root.'/deployment/vps/'.$name);
    $hash=sha1('blob '.strlen($contents)."\0".$contents);
    if(!str_contains($installer,$hash))throw new RuntimeException('Auto-lead installer reviewed blob mismatch.');
}
if(preg_match('/systemctl\s+(start|enable|restart)\b/',$installer))throw new RuntimeException('Auto-lead installer starts or enables services.');
try{
    OfficeTwelveBuildDetailSchema::plan($db);
    throw new LogicException('Details migration accepted non-MySQL database.');
}catch(RuntimeException $e){
    if($e->getMessage()!=='TWELVEBUILD_DETAILS_TEST_DB_REQUIRED')throw $e;
}
$detailInstaller=file_get_contents($root.'/deployment/vps/twelvebuild-details-install.sh');
foreach(['OfficeTwelveBuildDetailSchema.php','brebo-office-test-twelvebuild-details.service','twelvebuild-details-on-success.conf',
    'brebo-office-test-twelvebuild-files.socket','brebo-office-test-twelvebuild-files@.service'] as $name){
    $contents=file_get_contents($root.'/deployment/vps/'.$name);
    $hash=sha1('blob '.strlen($contents)."\0".$contents);
    if(!str_contains($detailInstaller,$hash))throw new RuntimeException('Details installer reviewed blob mismatch.');
}
if(preg_match('/systemctl\s+(start|enable|restart)\b/',$detailInstaller))throw new RuntimeException('Details installer starts or enables services.');
$socketSource=file_get_contents($root.'/deployment/vps/brebo-office-test-twelvebuild-files.socket');
$fileUnitSource=file_get_contents($root.'/deployment/vps/brebo-office-test-twelvebuild-files@.service');
foreach(['SocketUser=brebo-deploy','SocketMode=0600','Accept=yes','MaxConnections=8'] as $guard)
    if(!str_contains($socketSource,$guard))throw new RuntimeException('File socket boundary missing.');
foreach(['User=brebo-12build','StandardInput=socket','StandardOutput=socket','StandardError=journal','NoNewPrivileges=yes','ProtectSystem=strict'] as $guard)
    if(!str_contains($fileUnitSource,$guard))throw new RuntimeException('File service boundary missing.');
echo "12Build migration source and isolated database guards passed\n";
