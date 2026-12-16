<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/deployment/vps/OfficeTwelveBuildSyncSchema.php';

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
echo "12Build migration source and isolated database guards passed\n";
