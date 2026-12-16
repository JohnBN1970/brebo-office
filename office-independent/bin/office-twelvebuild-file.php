<?php
declare(strict_types=1);

use Brebo\Office\Integrations\TwelveBuild\{
    TwelveBuildClient,TwelveBuildFactory,TwelveBuildInvitations,TwelveBuildPrivateConfig,TwelveBuildFileTransport,TwelveBuildFileService
};

if(PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()===0||count($argv)!==3||$argv[1]!=='OFFICE-TEST'||$argv[2]!=='--serve')exit(1);
ini_set('display_errors','0');ini_set('log_errors','0');ini_set('zend.exception_ignore_args','1');
$sent=false;
try{
    foreach(['OFFICE_TEST_TWELVEBUILD_FILES_ENABLED','OFFICE_TWELVEBUILD_DETAILS_SCHEMA_VERIFIED','OFFICE_TEST_TWELVEBUILD_SYNC_ENABLED'] as $flag)
        if(getenv($flag,true)!=='enabled')throw new RuntimeException('File service disabled.');
    $line=fgets(STDIN,2048);
    if(!is_string($line)||!str_ends_with($line,"\n"))throw new InvalidArgumentException('Invalid file request.');
    $request=json_decode($line,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($request)||array_keys($request)!==['invitation','revision','type','document']
        ||count(array_filter($request,'is_string'))!==4)throw new InvalidArgumentException('Invalid file request.');
    foreach(['Client','Authentication','HttpTransport','PrivateConfig','Invitations','Factory','DetailMapping','DocumentSelection','FileTransport','FileService'] as $name)
        require_once __DIR__.'/../src/Integrations/TwelveBuild/TwelveBuild'.$name.'.php';
    $dsn=getenv('TWELVEBUILD_SYNC_DB_DSN',true);$user=getenv('TWELVEBUILD_SYNC_DB_USER',true);$password=getenv('TWELVEBUILD_SYNC_DB_PASSWORD',true);
    if($dsn!=='mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4'||$user!=='brebo_12build_sync'||!is_string($password)||$password==='')
        throw new RuntimeException('Invalid file service configuration.');
    $db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $config=TwelveBuildPrivateConfig::fromProcessEnvironment();
    [$auth,$parse]=TwelveBuildFactory::authCallbacks($config);
    $client=new TwelveBuildClient($config['base_url'],$config['api_key'],'/tokens',new TwelveBuildFileTransport());
    $api=new TwelveBuildInvitations($client,$auth,$parse);
    $download=static fn(string $type,string $id):array=>$client->request('/file/'.$type.'/'.$id,['method'=>'GET'],$auth,$parse);
    $result=(new TwelveBuildFileService($db,$api,$download))->open($request['invitation'],$request['revision'],$request['type'],$request['document']);
    $header=json_encode(['status'=>'ok','size'=>$result['size'],'pdf'=>$result['pdf']],JSON_THROW_ON_ERROR)."\n";
    $sent=true;
    try{
        if(fwrite(STDOUT,$header)!==strlen($header)||stream_copy_to_stream($result['stream'],STDOUT,$result['size'])!==$result['size'])exit(1);
    }finally{fclose($result['stream']);}
    exit(0);
}catch(Throwable){
    if(!$sent)fwrite(STDOUT,"{\"status\":\"unavailable\"}\n");
    fwrite(STDERR,"TWELVEBUILD_FILE_UNAVAILABLE\n");exit(1);
}
