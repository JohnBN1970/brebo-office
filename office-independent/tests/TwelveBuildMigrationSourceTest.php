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
foreach(['OfficeTwelveBuildAutoLeadSchema.php','brebo-office-test-twelvebuild-auto-leads.service','twelvebuild-auto-leads-on-success.conf','twelvebuild-service-acceptance.py'] as $name){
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
    'brebo-office-test-twelvebuild-files.socket','brebo-office-test-twelvebuild-files@.service','twelvebuild-service-acceptance.py'] as $name){
    $contents=file_get_contents($root.'/deployment/vps/'.$name);
    $hash=sha1('blob '.strlen($contents)."\0".$contents);
    if(!str_contains($detailInstaller,$hash))throw new RuntimeException('Details installer reviewed blob mismatch.');
}
if(preg_match('/systemctl\s+(start|enable|restart)\b/',$detailInstaller))throw new RuntimeException('Details installer starts or enables services.');
$socketSource=file_get_contents($root.'/deployment/vps/brebo-office-test-twelvebuild-files.socket');
$fileUnitSource=file_get_contents($root.'/deployment/vps/brebo-office-test-twelvebuild-files@.service');
foreach(['SocketUser=brebo-office-test','SocketGroup=brebo','SocketMode=0600','Accept=yes','MaxConnections=8','RemoveOnStop=yes'] as $guard)
    if(!str_contains($socketSource,$guard))throw new RuntimeException('File socket boundary missing.');
if(str_contains($socketSource,'SocketUser=brebo-deploy')||preg_match('/^SocketMode=(?!0600$)/m',$socketSource))
    throw new RuntimeException('File socket grants access outside the dedicated HTTP identity.');
foreach(['TEST_FPM_POOL_UNTRUSTED','TEST_FPM_IDENTITY_MISMATCH','/etc/php/8.3/fpm/pool.d/brebo-office-test.conf',
    'id -u brebo-office-test','id -u brebo-deploy','FILE_SOCKET_NOT_INACTIVE','FILE_REQUESTS_STILL_RUNNING',
    'previous_socket_blob=bb8f52b2321a2c9c7d4eb432f7ad69af2d93dc99','FILE_SOCKET_BACKUP_FAILED',
    'TWELVEBUILD_FILE_SOCKET_OWNER_UPDATED=YES'] as $guard)
    if(!str_contains($detailInstaller,$guard))throw new RuntimeException('Dedicated socket identity or controlled upgrade guard missing.');
$identityAnchor="    awk '";
$identityStart=strpos($detailInstaller,$identityAnchor);
$identityEnd=$identityStart===false?false:strpos($detailInstaller,"' \"\$pool\" || deny TEST_FPM_IDENTITY_MISMATCH",$identityStart);
if($identityStart===false||$identityEnd===false)throw new RuntimeException('FPM identity guard unavailable for fixture.');
$identityProgram=substr($detailInstaller,$identityStart+strlen($identityAnchor),$identityEnd-$identityStart-strlen($identityAnchor));
foreach([
    ["[brebo-office-test]\nuser = brebo-office-test\ngroup = brebo\n",true],
    ["[brebo-office-test]\nuser = brebo-deploy\ngroup = brebo\n",false],
    ["[brebo-office-test]\nuser = root\ngroup = brebo\n",false],
    ["[other]\nuser = brebo-office-test\ngroup = brebo\n",false],
    ["[brebo-office-test]\nuser = brebo-office-test\ngroup = www-data\n",false],
    ["[brebo-office-test]\nuser = brebo-office-test\nuser = brebo-office-test\ngroup = brebo\n",false],
    ["[brebo-office-test]\nuser = brebo-office-test\ngroup = brebo\n[brebo-office-test]\n",false],
] as [$poolFixture,$valid]){
    $process=proc_open(['awk',$identityProgram],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot run isolated FPM identity fixture.');
    fwrite($pipes[0],$poolFixture);fclose($pipes[0]);
    $stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);
    $stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
    $status=proc_close($process);
    if(($status===0)!==$valid||$stdout!==''||$stderr!=='')throw new RuntimeException('FPM identity guard accepted or rejected the wrong fixture.');
}
foreach(['User=brebo-12build','StandardInput=socket','StandardOutput=socket','StandardError=journal','NoNewPrivileges=yes','ProtectSystem=strict'] as $guard)
    if(!str_contains($fileUnitSource,$guard))throw new RuntimeException('File service boundary missing.');
foreach(['auto'=>$installer,'details'=>$detailInstaller] as $kind=>$source){
    if(str_contains($source,'ExecMainExitTimestampMonotonic'))throw new RuntimeException('Transient systemd timestamp is still required.');
    $tag=$kind==='auto'?'AUTO':'DETAILS';
    foreach(['--accept-service','CONFIRM-OFFICE-TEST-TWELVEBUILD-'.$tag.'-ACCEPTANCE',
        'copy_reviewed "$release/deployment/vps/twelvebuild-service-acceptance.py" "$stage/acceptance.py"',
        '/usr/bin/python3 -I "$stage/acceptance.py" record '.$kind.' "$sha"',
        '/usr/bin/python3 -I "$stage/acceptance.py" verify '.$kind.' "$sha"'] as $guard)
        if(!str_contains($source,$guard))throw new RuntimeException('Explicit acceptance boundary missing.');
    if(substr_count($source,'"$stage/acceptance.py" record ')!==1)throw new RuntimeException('Unexpected acceptance execution route.');
    $record=strpos($source,'"$stage/acceptance.py" record ');
    $mode=strpos($source,'if [[ "$mode" = --accept-service ]]; then');
    $verify=strpos($source,'"$stage/acceptance.py" verify ');
    if(!($mode!==false&&$mode<$record&&$record<$verify&&str_contains(substr($source,$record,$verify-$record),'exit 0')))
        throw new RuntimeException('Acceptance execution is not isolated.');
}
echo "12Build migration source and isolated database guards passed\n";
