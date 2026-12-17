<?php
declare(strict_types=1);

use Brebo\Office\Integrations\TwelveBuild\TwelveBuildFactory;
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildDetailStore;

if(PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()===0||count($argv)!==3
    ||$argv[1]!=='OFFICE-TEST'||!in_array($argv[2],['--check','--sync'],true)){
    if(PHP_SAPI==='cli')fwrite(STDERR,"TWELVEBUILD_DETAILS_TEST_NONROOT_REQUIRED\n");exit(1);
}
ini_set('display_errors','0');ini_set('log_errors','0');ini_set('zend.exception_ignore_args','1');
foreach(['OFFICE_TEST_TWELVEBUILD_SYNC_ENABLED','OFFICE_TEST_TWELVEBUILD_DETAILS_ENABLED','OFFICE_TWELVEBUILD_DETAILS_SCHEMA_VERIFIED'] as $flag){
    if(getenv($flag,true)!=='enabled'){fwrite(STDERR,"TWELVEBUILD_DETAILS_DISABLED_OR_UNVERIFIED\n");exit(1);}
}
try{
    foreach(['Client','Authentication','HttpTransport','PrivateConfig','Invitations','Factory','InvitationMapping','DetailMapping','DetailStore'] as $name)
        require_once __DIR__.'/../src/Integrations/TwelveBuild/TwelveBuild'.$name.'.php';
    $dsn=getenv('TWELVEBUILD_SYNC_DB_DSN',true);$user=getenv('TWELVEBUILD_SYNC_DB_USER',true);$password=getenv('TWELVEBUILD_SYNC_DB_PASSWORD',true);
    if($dsn!=='mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4'||$user!=='brebo_12build_sync'||!is_string($password)||$password==='')
        throw new RuntimeException('Invalid details configuration.');
    $db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $store=new TwelveBuildDetailStore($db);$store->check();
    $api=TwelveBuildFactory::invitationsFromProcessEnvironment();
    if($argv[2]==='--check'){echo "TWELVEBUILD_DETAILS_PREFLIGHT=PASS\n";exit(0);}
    $stats=$store->synchronize($api);
    foreach($stats as $key=>$count)echo 'TWELVEBUILD_DETAILS_'.strtoupper($key).'='.$count.PHP_EOL;
    echo 'TWELVEBUILD_DETAILS='.($stats['failed']>0?'DEGRADED':'PASS').PHP_EOL;
    exit($stats['failed']>0?1:0);
}catch(Throwable){
    fwrite(STDERR,"TWELVEBUILD_DETAILS_UNAVAILABLE\n");exit(1);
}
