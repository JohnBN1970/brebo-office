<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$timer=file_get_contents($root.'/deployment/vps/brebo-office-test-market-monitor.timer');
$service=file_get_contents($root.'/deployment/vps/brebo-office-test-market-monitor.service');
$cli=file_get_contents($root.'/bin/office-market-monitor-import.php');
foreach([
    [$timer,'OnCalendar=Mon *-*-* 08:00:00 Europe/Amsterdam'],
    [$timer,'Persistent=true'],
    [$service,'User=brebo-deploy'],
    [$service,'EnvironmentFile=/etc/brebo/office-test-market-monitor.env'],
    [$service,'NoNewPrivileges=yes'],
    [$service,'ProtectSystem=strict'],
    [$service,'OFFICE-TEST --check'],
    [$cli,'posix_geteuid()===0'],
    [$cli,'dbname=brebo_office_test'],
    [$cli,'MARKET_JOB_PREFLIGHT=PASS'],
    [$cli,'--check-worker'],
    [$cli,'::checkMarketWeekRoute()'],
    [$cli,'MARKET_WORKER_ROUTE='],
    [$cli,'->runScheduledResearch($now)'],
    [$cli,'MARKET_WEEK_ANALYSIS='],
    [$cli,"'partial'=>2"],
] as [$source,$needle]){
    if(!str_contains($source,$needle))throw new RuntimeException('Missing market job boundary: '.$needle);
}
if(str_contains($service,'User=root')||str_contains($service,'SuccessExitStatus=2')||preg_match('/^Group=/m',$service))throw new RuntimeException('Unsafe job identity, hard-coded group or hidden partial coverage');
$legacyService=str_replace("User=brebo-deploy\n","User=brebo-deploy\nGroup=brebo-deploy\n",$service);
if(sha1('blob '.strlen($legacyService)."\0".$legacyService)!=='03a6c5edb92838dffd94161b89d71a76fe5b1e4b')throw new RuntimeException('Repair must change only the legacy hard-coded group');
require_once $root.'/src/Documents/OfficeAiProposalClient.php';
if(\Brebo\Office\Documents\OfficeAiProposalClient::checkMarketWeekRoute()!=='LOCAL_DISABLED')
    throw new RuntimeException('Market readiness must fail closed with no local activation');
$ai=file_get_contents($root.'/src/Documents/OfficeAiProposalClient.php');
foreach(["self::send(['kind'=>'market_week_research'],true)","Invalid weekly market research request.","DISABLED_OR_MISSING","AUTH_REJECTED"] as $guard)
    if(!str_contains($ai,$guard))throw new RuntimeException('Missing signed market readiness boundary: '.$guard);
$route=file_get_contents($root.'/public/office-market-monitor.php');
foreach(['impact_finance_apply','impact_maintenance_apply','impact_calc_apply','impact_dmjop_apply','impact_finance_create','index_create'] as $retired)
    if(str_contains($route,$retired))throw new RuntimeException('Retired market action exposed: '.$retired);
$installer=file_get_contents($root.'/deployment/vps/market-monitor-install.sh');
foreach(['ROOT_REQUIRED','PRIVATE_ROOT_COPY_REQUIRED','ACTIVE_RELEASE_MISMATCH','flock -n 9','REVIEWED_BLOB_MISMATCH','MARKET_BACKUP=PASS','gzip -t','--install-units','MARKET_UNITS=INSTALLED_NOT_STARTED'] as $guard)
    if(!str_contains($installer,$guard))throw new RuntimeException('Missing install guard: '.$guard);
if(str_contains($installer,'systemctl enable')||str_contains($installer,'systemctl start'))throw new RuntimeException('Unit installer must not activate runtime');
foreach(['NONROOT_DEPLOY_ID_REQUIRED','DEPLOY_PRIMARY_GROUP_REQUIRED','03a6c5edb92838dffd94161b89d71a76fe5b1e4b','SERVICE_NOT_INACTIVE','TIMER_NOT_INACTIVE','TIMER_NOT_DISABLED','UNIT_RELOAD_FAILED','MARKET_SERVICE_GROUP=PRIMARY_GROUP'] as $guard)
    if(!str_contains($installer,$guard))throw new RuntimeException('Missing narrowly scoped service upgrade guard: '.$guard);
$chain=file_get_contents($root.'/src/Documents/OfficeMarketSchemaChain.php');
foreach(['OfficeMarketImpactFinance','OfficeMarketIndex'] as $retired)
    if(str_contains($installer,$retired)||str_contains($chain,$retired)||str_contains($cli,$retired))
        throw new RuntimeException('Retired financial schema remains in active installer: '.$retired);
foreach([
    ['src/Documents/OfficeMarketImpact.php','16b96925c888a5647caddb3505039ad0a9242de8'],
    ['src/Documents/OfficeMarketImpactContext.php','9fca94a9a1cf5a2cbc2586c8fdc1440edccfa647'],
    ['src/Documents/OfficeMarketMonitor.php','9d3bab6528232cbc0ee2faf1d7e69e92c2313423'],
    ['src/Documents/OfficeMarketMonitorSchema.php','74885d11aacc120e75069b4e45dce01a01850a63'],
    ['src/Documents/OfficeMarketReview.php','d02591593256ca0f1ebbb1d9a0c45dc3f8d440d9'],
    ['src/Documents/OfficeMarketSchemaChain.php','db5e7c149b05313264916a0684824b3ac0656c31'],
    ['deployment/vps/brebo-office-test-market-monitor.service','f4c2fffe33dbe4004b69755cd668ef49455a009f'],
    ['deployment/vps/brebo-office-test-market-monitor.timer','f274bf5b5f969cebf1b35fbf9c4f30f2de84ad8b'],
] as [$relative,$hash]){
    $bytes=file_get_contents($root.'/'.$relative);
    if(!hash_equals($hash,sha1('blob '.strlen($bytes)."\0".$bytes))||!str_contains($installer,$hash))
        throw new RuntimeException('Reviewed install pin mismatch: '.$relative);
}
echo "MARKET_JOB_CONTRACT_PASS\n";
