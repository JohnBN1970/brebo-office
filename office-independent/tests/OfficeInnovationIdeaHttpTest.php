<?php
declare(strict_types=1);

/** Real controller + Office session cookies + disposable MySQL, no VPS or business data. */
require_once __DIR__.'/../src/Approval/OfficeInnovationIdeaSchema.php';
use Brebo\Office\Approval\OfficeInnovationIdeaSchema;

$dsn=getenv('OFFICE_INNOVATION_CI_DSN');
$user=getenv('OFFICE_INNOVATION_CI_USER');
$password=getenv('OFFICE_INNOVATION_CI_PASSWORD');
if ($dsn!=='mysql:host=127.0.0.1;port=3307;dbname=brebo_office_test;charset=utf8mb4'
    || $user!=='innovation_ci' || $password!=='innovation_ci_fixture') {
    throw new RuntimeException('Dedicated disposable loopback innovation fixture required');
}
$db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test'
    || (int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0) {
    throw new RuntimeException('Empty innovation CI database required');
}
$root=dirname(__DIR__);
$dir=sys_get_temp_dir().'/office-innovation-http-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create temporary fixture');
$process=null;
$created=[];
$checks=0;
$must=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('INNOVATION_HTTP_FAILED='.$label);
    ++$checks;
};
try{
    $tables=[
        'office_operator_accounts'=>'CREATE TABLE office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL,can_edit_crm TINYINT NOT NULL)',
        'office_operator_sessions'=>'CREATE TABLE office_operator_sessions (token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT UNSIGNED,expires_at DATETIME,revoked_at DATETIME NULL)',
        'office_test_site_administrators'=>'CREATE TABLE office_test_site_administrators (operator_id VARCHAR(128) PRIMARY KEY)',
    ];
    foreach($tables as $table=>$sql){$db->exec($sql);$created[]=$table;}
    foreach(OfficeInnovationIdeaSchema::statements() as $sql){
        if(!preg_match('/^CREATE TABLE IF NOT EXISTS (office_innovation_idea(?:s|_events)) \(/',$sql,$m))
            throw new RuntimeException('Unexpected fixture table');
        $db->exec($sql);$created[]=$m[1];
    }
    $must(OfficeInnovationIdeaSchema::ready($db),'schema_ready');
    $db->exec('INSERT INTO office_operator_accounts VALUES (71,1,0),(72,1,0),(73,1,0)');
    $db->exec("INSERT INTO office_test_site_administrators VALUES ('73')");
    $tokens=[];
    $q=$db->prepare('INSERT INTO office_operator_sessions VALUES (?,?,?,NULL)');
    foreach([71,72,73] as $actor){
        $tokens[$actor]=bin2hex(random_bytes(32));
        $q->execute([hash('sha256',$tokens[$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);
    }
    // Local fixture emulates only TLS termination; the handler itself remains unchanged.
    $router='<?php $_SERVER["HTTPS"]="on"; require '.var_export($root.'/public/office-innovation-ideas.php',true).';';
    file_put_contents($dir.'/router.php',$router);
    $listener=stream_socket_server('tcp://127.0.0.1:0');
    $must(is_resource($listener),'fixture_listener');
    $address=stream_socket_get_name($listener,false);fclose($listener);
    $env=[
        'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>'office-test.brebobv.nl',
        'OFFICE_VPS_TEST_ROUTER_ENABLED'=>'enabled','OFFICE_CRM_SESSION_MODE'=>'enabled',
        'OFFICE_TEST_INNOVATION_IDEAS_ENABLED'=>'enabled',
        'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>$user,'OFFICE_INTAKE_DB_PASSWORD'=>$password,
    ];
    $process=proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],
        [0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$root,$env);
    $must(is_resource($process),'fixture_server');fclose($pipes[0]);
    $started=false;
    for($i=0;$i<100;$i++){
        if($socket=@stream_socket_client('tcp://'.$address,$errno,$error,0.1)){fclose($socket);$started=true;break;}
        usleep(50000);
    }
    $must($started,'fixture_started');
    $request=static function(int $actor,?array $post=null)use($address,$tokens):array{
        $h=curl_init('http://'.$address.'/office-test/ideeenbus');
        $headers=['Host: office-test.brebobv.nl','Connection: close'];
        if(isset($tokens[$actor]))$headers[]='Cookie: office_test_session='.$tokens[$actor];
        if($post!==null){
            $headers[]='Origin: https://office-test.brebobv.nl';
            $headers[]='Content-Type: application/x-www-form-urlencoded';
            curl_setopt($h,CURLOPT_POST,true);
            curl_setopt($h,CURLOPT_POSTFIELDS,http_build_query($post,'','&',PHP_QUERY_RFC3986));
        }
        curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers,CURLOPT_PROXY=>'']);
        $body=curl_exec($h);
        if(!is_string($body))throw new RuntimeException('Innovation HTTP fixture transport failed');
        $status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);
        return [$status,$body];
    };
    $form=static function(string $html,string $action):array{
        $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8" ?>'.$html);
        libxml_clear_errors();libxml_use_internal_errors($previous);
        $xpath=new DOMXPath($doc);$result=[];
        foreach($xpath->query('//form[.//input[@name="form_action" and @value="'.$action.'"]]//input[@type="hidden"]') as $input){
            $result[$input->getAttribute('name')]=$input->getAttribute('value');
        }
        return $result;
    };
    [$status]=$request(0);$must($status===302,'anonymous_redirect');
    [$status,$html]=$request(71);
    $must($status===200&&str_contains($html,'Mijn ideeën'),'authenticated_owner_empty_register');
    $submit=$form($html,'submit');
    $must(isset($submit['request_id'],$submit['csrf']),'submit_form');
    $title='FICTIEF verbetering werkproces '.bin2hex(random_bytes(4));
    $submit+=['category'=>'process','title'=>$title,'problem'=>'Fictief procesprobleem voor acceptatie.',
        'proposal'=>'Fictieve verbetering met een gecontroleerde proef.','benefit'=>'Minder wachttijd.'];
    [$status]=$request(71,$submit);$must($status===303,'submit_redirect');
    [$status,$html]=$request(71);$must($status===200&&str_contains($html,$title),'owner_reads_saved_idea');
    [$status,$html]=$request(72);$must($status===200&&!str_contains($html,$title),'other_owner_cannot_read');
    [$status,$html]=$request(73);$must($status===200&&str_contains($html,'Innovatieboard')&&str_contains($html,$title),'admin_reads_board');
    $review=$form($html,'transition');
    $must(isset($review['idea_id'],$review['event_id'],$review['csrf'],$review['expected_revision']),'review_form');
    $review+=['status'=>'screening','priority'=>'normal','assessment'=>'FICTIEF eerste haalbaarheidsnotitie.',
        'reason'=>'FICTIEF toetsmoment vastgelegd.'];
    [$status]=$request(72,$review);$must($status===403,'nonadmin_review_denied');
    [$status]=$request(73,$review);$must($status===303,'admin_review_saved');
    [$status,$html]=$request(73);
    $must($status===200&&str_contains($html,'Besluitgeschiedenis')&&str_contains($html,$review['reason']),'history_rendered');
    [$status,$html]=$request(71);$must($status===200&&str_contains($html,$review['assessment']),'owner_reads_review');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_ideas')->fetchColumn()===1,'one_idea');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===2,'two_events');
    echo "OFFICE_INNOVATION_IDEA_HTTP=PASS checks=".$checks."\n";
}finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    foreach(array_reverse($created) as $table)$db->exec('DROP TABLE '.$table);
    @unlink($dir.'/router.php');@unlink($dir.'/server.log');@rmdir($dir);
}
