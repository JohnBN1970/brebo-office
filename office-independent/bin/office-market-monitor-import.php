<?php
declare(strict_types=1);
use Brebo\Office\Documents\{OfficeMarketMonitor,OfficeMarketReview};
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='OFFICE-TEST'||count($argv)>3
    ||(count($argv)===3&&!in_array($argv[2],['--check','--check-worker'],true))||!function_exists('posix_geteuid')||posix_geteuid()===0){
    fwrite(STDERR,"MARKET_JOB_TEST_NONROOT_REQUIRED\n");exit(1);
}
require_once __DIR__.'/../src/Documents/OfficeMarketMonitor.php';
require_once __DIR__.'/../src/Documents/OfficeMarketReview.php';
if(!OfficeMarketMonitor::enabled()||getenv('OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED')!=='enabled'){
    fwrite(STDERR,"MARKET_JOB_DISABLED\n");exit(1);
}
try{
    // This is the VPS job boundary, not the general web PDO configuration.
    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');$user=getenv('OFFICE_INTAKE_DB_USER');$pass=getenv('OFFICE_INTAKE_DB_PASSWORD');
    if(!is_string($dsn)||!preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);(?:port=3306;)?dbname=brebo_office_test;charset=utf8mb4$/D',$dsn)
        ||$user!=='brebo_office_test'||!is_string($pass)||$pass==='')throw new RuntimeException('MARKET_TEST_CONFIG_REQUIRED');
    $db=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $monitor=new OfficeMarketMonitor($db);
    if(!$monitor->ready()||!OfficeMarketReview::registered($db))
        throw new RuntimeException('MARKET_SCHEMA_NOT_READY');
    if(($argv[2]??'')==='--check'){echo "MARKET_JOB_PREFLIGHT=PASS\n";exit(0);}
    if(($argv[2]??'')==='--check-worker'){
        require_once __DIR__.'/../src/Documents/OfficeAiProposalClient.php';
        $status=\Brebo\Office\Documents\OfficeAiProposalClient::checkMarketWeekRoute();
        echo 'MARKET_WORKER_ROUTE='.$status."\n";
        exit($status==='READY'?0:2);
    }
    $now=new DateTimeImmutable('now');
    $result=$monitor->runWeekly($now);
    $research=(new OfficeMarketReview($db))->runScheduledResearch($now);
    echo 'MARKET_WEEK_SNAPSHOT='.$research['snapshot_id']."\nMARKET_WEEK_ANALYSIS=".strtoupper($research['analysis_status'])."\n";
    foreach($result['sources'] as $code=>$source)echo $code.' '.json_encode($source,JSON_THROW_ON_ERROR)."\n";
    echo 'MARKET_WEEK='.$result['week_end']."\nMARKET_WEEK_STATUS=".strtoupper($result['status'])."\n";
    // Incomplete coverage remains visible in systemd and the source register.
    if($research['analysis_status']==='research_failed')exit(1);
    if($research['analysis_status']!=='sources_found'&&$result['status']==='ok')exit(2);
    exit(match($result['status']){'ok'=>0,'partial'=>2,default=>1});
}catch(Throwable){fwrite(STDERR,"MARKET_JOB_UNAVAILABLE\n");exit(1);}
