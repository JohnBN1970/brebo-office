<?php
declare(strict_types=1);

use Brebo\Office\Integrations\TwelveBuild\OfficeTwelveBuildAutoLead;

if(PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()===0||count($argv)!==3
    ||$argv[1]!=='OFFICE-TEST'||!in_array($argv[2],['--check','--sync'],true)){
    if(PHP_SAPI==='cli')fwrite(STDERR,"TWELVEBUILD_AUTO_TEST_NONROOT_REQUIRED\n");
    exit(1);
}
ini_set('display_errors','0');ini_set('log_errors','0');ini_set('zend.exception_ignore_args','1');
foreach(['OFFICE_TEST_TWELVEBUILD_AUTO_LEADS_ENABLED','OFFICE_TWELVEBUILD_AUTO_LEADS_SCHEMA_VERIFIED',
    'OFFICE_CRM_LEADS_SCHEMA_VERIFIED','OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED','OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED'] as $flag){
    if(getenv($flag,true)!=='enabled'){fwrite(STDERR,"TWELVEBUILD_AUTO_DISABLED_OR_UNVERIFIED\n");exit(1);}
}
try {
    require_once __DIR__.'/../src/Integrations/TwelveBuild/OfficeTwelveBuildAutoLead.php';
    $dsn=getenv('TWELVEBUILD_AUTO_DB_DSN',true);$user=getenv('TWELVEBUILD_AUTO_DB_USER',true);$password=getenv('TWELVEBUILD_AUTO_DB_PASSWORD',true);
    if(!is_string($dsn)||!preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);(?:port=3306;)?dbname=brebo_office_test;charset=utf8mb4$/D',$dsn)
        ||$user!=='brebo_12build_leads'||!is_string($password)||$password==='')throw new RuntimeException('Invalid dedicated CRM worker configuration.');
    $db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $service=new OfficeTwelveBuildAutoLead($db);
    if($argv[2]==='--check'){$service->check();echo "TWELVEBUILD_AUTO_PREFLIGHT=PASS\n";exit(0);}
    $result=$service->registerCurrent();
    foreach($result as $key=>$count)echo 'TWELVEBUILD_AUTO_'.strtoupper($key).'='.$count.PHP_EOL;
    echo "TWELVEBUILD_AUTO_LEADS=PASS\n";
}catch(Throwable){
    fwrite(STDERR,"TWELVEBUILD_AUTO_LEADS_UNAVAILABLE\n");exit(1);
}
