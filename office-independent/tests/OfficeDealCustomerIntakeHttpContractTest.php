<?php
declare(strict_types=1);

$root=dirname(__DIR__);
$assert=static function(bool $ok,string $label):void {if (!$ok) throw new RuntimeException('CUSTOMER_HTTP: '.$label);};
foreach (['public/index.php','deployment/hostinger/office-test-index.php'] as $router) {
    $source=file_get_contents($root.'/'.$router);
    $assert(str_contains($source,"'/office-test/api/customer-intake/v1/request'")&&str_contains($source,"'/public/office-deal-customer-intake-api.php'"),'test router binding '.$router);
}
$api=$root.'/public/office-deal-customer-intake-api.php';
$source=file_get_contents($api);
foreach (['OFFICE_DEAL_CUSTOMER_INTAKE_ENABLED','OFFICE_DEAL_CUSTOMER_INTAKE_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED','OFFICE_DEAL_CUSTOMER_PORTAL_SECRET','HTTP_ORIGIN','HTTP_COOKIE','QUERY_STRING','HTTP_X_OFFICE_INTAKE_NONCE','Cache-Control: no-store','OfficeIntakeReceiverEnvironment::databaseName'] as $gate) {
    $assert(str_contains($source,$gate),'API gate '.$gate);
}
$panel=file_get_contents($root.'/src/Crm/OfficeDealCustomerIntakePanel.php');
foreach (['OfficeMailOutboundDispatchService','OfficeMailOutboundDeliveryRepository','confirm_send','OFFICE_DEAL_CUSTOMER_PORTAL_TEST_RECIPIENT','OFFICE_DEAL_CUSTOMER_INTAKE_MAIL_ENABLED','invitationForDispatch','customer_intake_review'] as $gate) $assert(str_contains($panel,$gate),'operator action '.$gate);
$controller=file_get_contents($root.'/public/office-crm-opportunity-transition.php');
foreach (['customer_intake_issue','customer_intake_send','customer_intake_review','customer_intake_revoke','OfficeDealCustomerIntakePanel::available()','HTTP_SEC_FETCH_SITE','hash_equals','canEditCrm'] as $gate) $assert(str_contains($controller,$gate),'controller gate '.$gate);
$run=static function(array $overrides,array $env=[]) use ($api):array {
    $server=array_replace(['REQUEST_METHOD'=>'POST','HTTPS'=>'on','HTTP_HOST'=>'office-test.brebobv.nl','CONTENT_TYPE'=>'application/json','QUERY_STRING'=>''],$overrides);
    $environment=array_replace(['OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>'office-test.brebobv.nl','OFFICE_DEAL_CUSTOMER_INTAKE_ENABLED'=>'enabled','OFFICE_DEAL_CUSTOMER_INTAKE_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED'=>'enabled','OFFICE_DEAL_CUSTOMER_PORTAL_SECRET'=>str_repeat('x',48)],$env);
    $code='$_SERVER='.var_export($server,true).'; foreach ('.var_export($environment,true).' as $key=>$value) putenv($key."=".$value); register_shutdown_function(static function(){fwrite(STDERR,"HTTP_STATUS=".http_response_code());}); require '.var_export($api,true).';';
    $proc=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('CUSTOMER_HTTP: child process unavailable');
    fclose($pipes[0]);$body=stream_get_contents($pipes[1]);fclose($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
    $exit=proc_close($proc);
    return [$exit,$body,$stderr];
};
foreach ([
    [[],['OFFICE_DEAL_CUSTOMER_INTAKE_ENABLED'=>'disabled']],
    [[],['OFFICE_DEAL_CUSTOMER_INTAKE_SCHEMA_VERIFIED'=>'disabled']],
    [[],['OFFICE_BASE_PATH'=>'/office']],
    [['REQUEST_METHOD'=>'GET'],[]],
    [['HTTPS'=>'off'],[]],
    [['HTTP_HOST'=>'office.brebobv.nl'],[]],
    [['HTTP_ORIGIN'=>'https://dev-platform.example.invalid'],[]],
    [['HTTP_COOKIE'=>'session=abc'],[]],
    [['QUERY_STRING'=>'token=secret'],[]],
] as [$server,$env]) {
    [$exit,$body,$status]=$run($server,$env);
    $assert($exit===0&&$body==='{"error":"not_found"}'&&$status==='HTTP_STATUS=404','deny invalid environment / browser request');
}
[$exit,$body,$status]=$run(['CONTENT_TYPE'=>'text/plain']);
$assert($exit===0&&$body==='{"error":"invalid_content_type"}'&&$status==='HTTP_STATUS=415','deny incorrect content type');
echo "DEAL_CUSTOMER_INTAKE_HTTP_DENIAL_CONTRACT_PASS\n";
