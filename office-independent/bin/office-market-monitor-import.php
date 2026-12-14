<?php
declare(strict_types=1);
use Brebo\Office\Documents\OfficeMarketMonitor;
if (PHP_SAPI!=='cli' || ($argv[1]??'')!=='OFFICE-TEST' || count($argv)!==2) {
    http_response_code(403); exit(1);
}
require_once __DIR__.'/../src/Documents/OfficeMarketMonitor.php';
if (!OfficeMarketMonitor::enabled() || getenv('OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED')!=='enabled') exit(1);
try {
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $monitor=new OfficeMarketMonitor($db);
    if (!$monitor->ready()) throw new RuntimeException('MARKET_SCHEMA_NOT_READY');
    $failed=false;
    foreach (OfficeMarketMonitor::SOURCES as $code=>$source) {
        if ($source[2]===null) {echo $code." NOT_CONFIGURED\n";continue;}
        try {
            $result=$monitor->scheduledImport($code,new DateTimeImmutable('now'));
            echo $code.' '.json_encode($result,JSON_THROW_ON_ERROR)."\n";
            if ($result['status']!=='ok') $failed=true;
        } catch (Throwable) {echo $code." IMPORT_FAILED\n";$failed=true;}
    }
    exit($failed?1:0);
} catch (Throwable $e) {fwrite(STDERR,"MARKET_JOB_UNAVAILABLE\n");exit(1);}
