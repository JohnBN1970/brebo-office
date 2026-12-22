<?php
declare(strict_types=1);

use Brebo\Office\Finance\{OfficeFinanceAccess,OfficeFinanceDraftExtraction,OfficeFinanceExtractionQueue,OfficeFinanceAutomaticMailIntake,OfficeFinanceMoneybirdRoundTrip};
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='OFFICE-TEST'||count($argv)>3
    ||(count($argv)===3&&!in_array($argv[2],['--check','--moneybird-source'],true))||!function_exists('posix_geteuid')||posix_geteuid()===0){
    fwrite(STDERR,"FINANCE_WORKER_TEST_NONROOT_REQUIRED\n");exit(1);
}
require_once __DIR__.'/../src/Finance/OfficeFinanceAccess.php';
require_once __DIR__.'/../src/Finance/OfficeFinanceExtractionQueue.php';
require_once __DIR__.'/../src/Finance/OfficeFinanceAutomaticMailIntake.php';
require_once __DIR__.'/../src/Finance/OfficeFinanceMoneybirdRoundTrip.php';
if(!OfficeFinanceExtractionQueue::enabled()){fwrite(STDERR,"FINANCE_WORKER_DISABLED\n");exit(1);}
try{
    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');$user=getenv('OFFICE_INTAKE_DB_USER');$pass=getenv('OFFICE_INTAKE_DB_PASSWORD');
    if(!is_string($dsn)||!preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);(?:port=3306;)?dbname=brebo_office_test;charset=utf8mb4$/D',$dsn)
        ||$user!=='brebo_office_test'||!is_string($pass)||$pass==='')throw new RuntimeException('TEST_CONFIG_REQUIRED');
    $root=OfficeFinanceExtractionQueue::root();
    // In CLI DOCUMENT_ROOT is usually empty; explicitly reject the release tree.
    $release=realpath(dirname(__DIR__));
    if($release===false||$root===$release||str_starts_with($root,$release.'/'))throw new RuntimeException('PRIVATE_ROOT_REQUIRED');
    if(getenv('OFFICE_FINANCE_EXTRACTION_ENDPOINT')!=='https://brebo-integration-api.john-boon.workers.dev/v1/internal/document-extraction'
        ||trim((string)getenv('OFFICE_FINANCE_EXTRACTION_TOKEN'))===''||!function_exists('curl_init'))throw new RuntimeException('EXTRACTION_CONFIG_REQUIRED');
    $db=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')throw new RuntimeException('TEST_DATABASE_REQUIRED');
    $auto=OfficeFinanceAutomaticMailIntake::enabled()?OfficeFinanceAutomaticMailIntake::configured($db):null;
    $moneybird=OfficeFinanceMoneybirdRoundTrip::enabled()?OfficeFinanceMoneybirdRoundTrip::configuration():null;
    if($moneybird!==null&&$auto===null)throw new RuntimeException('Automatic mail intake required');
    if(($argv[2]??'')==='--check'){echo 'FINANCE_MONEYBIRD='.($moneybird===null?'DISABLED':'PREFLIGHT_PASS').PHP_EOL;echo "FINANCE_WORKER_PREFLIGHT=PASS\n";echo 'FINANCE_AUTO_MAIL='.($auto===null?'DISABLED':'PREFLIGHT_PASS').PHP_EOL;exit(0);}
    $singleSource = ($argv[2] ?? '') === '--moneybird-source';
    if ($singleSource && ($auto === null || $moneybird === null)) throw new RuntimeException('Moneybird-configuratie ontbreekt.');
    $autoErrors=0;
    if($auto!==null){$intakeCounts=$auto->run($root,$singleSource ? $moneybird[3] : null);foreach($intakeCounts as $key=>$count)echo 'FINANCE_AUTO_MAIL_'.strtoupper($key).'='.$count.PHP_EOL;$autoErrors=$intakeCounts['failed'];}
    $authorize=static function(string $actor,array $record)use($db,$auto):bool{
        $access=new OfficeFinanceAccess($db,$actor);
        if(!$access->allows('read')||!$access->allows('draft_edit'))return false;
        $source=$record['source']??null;
        if(!is_array($source)||($source['kind']??'')!=='functional_mail_attachment')return true;
        if(getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')!=='enabled')return false;
        if(($source['automatic_intake']??false)===true&&($auto===null||!$auto->eligibleForWorker($actor,$record)))return false;
        $q=$db->prepare("SELECT a.sha256 FROM office_mail_attachments a JOIN office_mail_messages m ON m.id=a.message_id JOIN office_mail_mailboxes b ON b.id=m.mailbox_id WHERE a.id=? AND m.id=? AND b.active=1 AND b.mailbox_type='functional' AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)");
        $q->execute([$source['attachment_id']??0,$source['message_id']??0,$actor]);
        $hash=$q->fetchColumn();
        return is_string($hash)&&hash_equals($hash,(string)($source['sha256']??''))&&hash_equals($hash,(string)($record['sha256']??''));
    };
    $counts=$singleSource ? ['failed'=>0,'denied'=>0,'interrupted'=>0] : OfficeFinanceExtractionQueue::work($root,$authorize,OfficeFinanceDraftExtraction::transport(...));
    foreach($counts as $key=>$count)echo 'FINANCE_QUEUE_'.strtoupper($key).'='.$count.PHP_EOL;
    $providerErrors=0;
    if($moneybird!==null){
        [$admin,$from,$secret,$allowedSource]=$moneybird;
        $results=OfficeFinanceMoneybirdRoundTrip::work($root,$admin,$from,$authorize,
            static fn(string $method,string $path,?array $body):array=>OfficeFinanceMoneybirdRoundTrip::request($method,$path,$body,$secret),$allowedSource);
        foreach($results as $key=>$count)echo 'FINANCE_MONEYBIRD_'.strtoupper($key).'='.$count.PHP_EOL;
        $providerErrors=$results['failed']+$results['reconciliation']+$results['denied'];
    }
    exit(($providerErrors+$autoErrors+$counts['failed']+$counts['denied']+$counts['interrupted'])>0?2:0);
}catch(Throwable){fwrite(STDERR,"FINANCE_WORKER_UNAVAILABLE\n");exit(1);}
