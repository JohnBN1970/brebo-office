<?php
declare(strict_types=1);
/** Disposable MariaDB + native Office session + actual HTTP review controller. */
require_once __DIR__.'/../src/Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeAccess.php';
require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeReview.php';
use Brebo\Office\Documents\{OfficeAiKnowledgeAccess,OfficeAiKnowledgeStore,OfficeAiKnowledgeReview};

$dsn=getenv('OFFICE_AI_KNOWLEDGE_CI_DSN');
if (!is_string($dsn)||!preg_match('/^mysql:host=127\.0\.0\.1;port=(?:3306|33306);dbname=calc_ai_knowledge_ci(?:;charset=utf8mb4)?$/D',$dsn)) throw new RuntimeException('Disposable local knowledge CI database required.');
$user=getenv('OFFICE_AI_KNOWLEDGE_CI_USER')?:'root';$password=getenv('OFFICE_AI_KNOWLEDGE_CI_PASSWORD')?:'';
$db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='calc_ai_knowledge_ci')throw new RuntimeException('Unsafe database');
$dir=sys_get_temp_dir().'/office-knowledge-http-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$secret=bin2hex(random_bytes(32));$path='/office-test/beheer/ai-kennis';
$env=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
 'OFFICE_TEST_AI_KNOWLEDGE_ENABLED'=>'enabled','OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED'=>'enabled','OFFICE_CL204_CSRF_SECRET'=>$secret,
 'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>$user,'OFFICE_INTAKE_DB_PASSWORD'=>$password];
foreach($env as $k=>$v)putenv($k.'='.$v);
$tables=[
 'office_operator_accounts'=>'(id BIGINT PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)',
 'office_operator_sessions'=>'(token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT,expires_at DATETIME,revoked_at DATETIME NULL)',
 'office_projects'=>'(id BIGINT PRIMARY KEY,code VARCHAR(100),title VARCHAR(255))',
 'office_project_memberships'=>'(project_id BIGINT,operator_id BIGINT,permission VARCHAR(20))',
 'office_module_permissions'=>'(operator_id BIGINT,module VARCHAR(64),permission VARCHAR(64))',
];
$created=[];$ids=[];$process=null;$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
try{
    // Refuse existing fixture tables rather than overwriting another test's state.
    foreach($tables as $name=>$definition){$db->exec('CREATE TABLE '.$name.' '.$definition);$created[]=$name;}
    $db->exec('INSERT INTO office_operator_accounts VALUES(701,1,1),(702,1,0),(703,1,0),(704,1,0)');
    $db->exec("INSERT INTO office_projects VALUES(901,'CI-901','Fictief onderhoud'),(902,'CI-902','AFGESCHERMD PROJECT')");
    $db->exec("INSERT INTO office_project_memberships VALUES(901,701,'manage'),(901,702,'read'),(901,703,'read'),(902,704,'manage')");
    $db->exec("INSERT INTO office_module_permissions VALUES(701,'ai_knowledge','read'),(701,'ai_knowledge','create'),(701,'ai_knowledge','review'),(701,'ai_knowledge','withdraw'),(702,'ai_knowledge','read'),(702,'ai_knowledge','review'),(703,'ai_knowledge','read'),(704,'ai_knowledge','read'),(704,'ai_knowledge','create')");
    $tokens=[];$q=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
    foreach([701,702,703,704] as $actor){$tokens[$actor]=bin2hex(random_bytes(32));$q->execute([hash('sha256',$tokens[$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);}
    $access=new OfficeAiKnowledgeAccess($db);$store=new OfficeAiKnowledgeStore($db,Closure::fromCallable($access));
    $rule=json_encode(['schema'=>'mjop_advice_v1','classification'=>'CI-1','material'=>'CI hout','description'=>'Fictieve maatregel <script>','kind'=>'preventief','defect_code'=>null,'cycle_years'=>6,'cycle_basis'=>'maintenance','building_year_fallback'=>false,'unit'=>'m2','unit_cost_cents'=>12345,'price_year'=>2026,'price_kind'=>'estimate'],JSON_THROW_ON_ERROR);
    $id=$store->create('701','project','901','inspection','CI onderhoud <script>',$rule,'CI bron');$ids[]=$id;
    $private=$store->create('704','project','902','inspection','AFGESCHERMDE KENNIS',$rule,'CI andere bron');$ids[]=$private;
    $public=realpath(__DIR__.'/../public');
    $router='<?php $_SERVER["HTTPS"]="on"; if(($_GET["_case"]??"")==="http")$_SERVER["HTTPS"]="off";'
        .'if(($_GET["_case"]??"")==="disabled")putenv("OFFICE_TEST_AI_KNOWLEDGE_ENABLED=disabled");'
        .'require '.var_export($public.'/office-ai-knowledge.php',true).';';
    file_put_contents($dir.'/router.php',$router);
    $socket=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($socket,false);fclose($socket);
    $env['OFFICE_PUBLIC_HOST']=$address;
    $process=proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$public,array_merge(getenv(),$env));
    if(!is_resource($process))throw new RuntimeException('HTTP server unavailable');
    fclose($pipes[0]);$started=false;
    for($i=0;$i<100;$i++){if($c=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1)){fclose($c);$started=true;break;}usleep(50000);}
    $check($started,'HTTP server startup');
    $request=static function(int $actor,string $url,?array $post=null,?string $origin=null)use($address,$tokens):array{
        $h=curl_init('http://'.$address.$url);$headers=['Connection: close'];
        if(isset($tokens[$actor]))$headers[]='Cookie: office_test_session='.$tokens[$actor];
        if($post!==null){$headers[]='Origin: '.($origin??'https://'.$address);$headers[]='Content-Type: application/x-www-form-urlencoded';curl_setopt($h,CURLOPT_POST,true);curl_setopt($h,CURLOPT_POSTFIELDS,http_build_query($post,'','&',PHP_QUERY_RFC3986));}
        curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers]);
        $body=curl_exec($h);if($body===false)throw new RuntimeException('Local HTTP transport: '.curl_error($h));
        $status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);return [$status,$body];
    };
    $form=static function(string $html,string $action='approve'):array{
        $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);libxml_clear_errors();libxml_use_internal_errors($previous);
        $xpath=new DOMXPath($doc);$result=[];
        foreach($xpath->query('//form[.//input[@name="action" and @value="'.$action.'"]]//input[@name]') as $node)$result[$node->getAttribute('name')]=$node->getAttribute('value');
        return $result;
    };
    $url=$path.'?'.http_build_query(['project_id'=>'901','domain'=>'inspection','knowledge_id'=>$id]);
    $check($request(0,$path)[0]===302,'Anonymous GET rejected');
    $check($request(702,$path.'?_case=http')[0]===403,'HTTPS boundary');
    $check($request(702,$path.'?_case=disabled')[0]===404,'Feature flag boundary');
    [$status,$html]=$request(702,$path);
    $check($status===200&&str_contains($html,'CI-901')&&!str_contains($html,'AFGESCHERMD PROJECT'),'Project selection only authorized');
    $check($request(702,$path.'?project_id=902')[0]===403,'Cross-project catalogue rejected');
    $check($request(702,$path.'?project_id=901&domain=inspection&knowledge_id='.$private)[0]===404,'Cross-project source rejected');
    $check($request(702,$path.'?project_id[]=901')[0]===400,'Array query rejected');
    [$status,$html]=$request(701,$url);$check($status===200&&$form($html)===[],'Author cannot see approve action');
    [$status,$html]=$request(703,$url);$check($status===200&&$form($html)===[],'Reader cannot see approve action');
    [$status,$html]=$request(702,$url);$post=$form($html);
    $check($status===200&&isset($post['csrf'])&&str_contains($html,'123,45')&&str_contains($html,'&lt;script&gt;')&&!str_contains($html,'<script>'),'Reviewer sees exact safe content');
    $check($request(0,$url,$post)[0]===401,'Anonymous POST rejected');
    $check($request(703,$url,$post)[0]===403,'Read permission cannot approve');
    $check($request(701,$url,$post)[0]===403,'Session-bound token rejected');
    $check($request(702,$url,$post,'https://attacker.invalid')[0]===403,'Foreign origin rejected');
    $check($request(702,$url,array_replace($post,['content_hash'=>str_repeat('0',64)]))[0]===403,'Tampered hash rejected');
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id=702 AND module='ai_knowledge' AND permission='review'");
    $check($request(702,$url,$post)[0]===403,'Revoked review grant rejected');
    $db->exec("INSERT INTO office_module_permissions VALUES(702,'ai_knowledge','review')");
    $check($store->approved('701','project','901','inspection')===[],'Rejected POSTs did not approve');
    $store->revise('701','project','901',$id,1,'CI nieuwe revisie',$rule,'CI gewijzigde bron');
    $check($request(702,$url,$post)[0]===409,'Stale review rejected');
    [$status,$html]=$request(702,$url);$current=$form($html);
    $check($status===200&&($current['revision']??'')==='2','Reviewer must see current revision');
    $self=array_replace($current,['csrf'=>OfficeAiKnowledgeReview::token(hash('sha256',$tokens[701]),$secret,'901','inspection',$id,'2',$current['content_hash'])]);
    $check($request(701,$url,$self)[0]===409,'Even valid own-session token cannot self-approve');
    [$status,$html]=$request(701,$url);$oldWithdrawal=$form($html,'withdraw')+['reason'=>'CI oude conceptintrekking'];
    $check($status===200&&($oldWithdrawal['expected_status']??'')==='draft','Draft withdrawal form is bound to draft status');
    $check($request(702,$url,$current)[0]===303,'Independent HTTP approval saved');
    $approved=$store->approved('701','project','901','inspection');
    $check(count($approved)===1&&(int)$approved[0]['revision']===2&&$approved[0]['approved_by']==='702','Existing store contains exact approved revision');
    $check($request(702,$url,$current)[0]===409,'Repeated approval rejected');
    [$status,$html]=$request(702,$url.'&approved=1');
    $check($status===200&&$form($html)===[]&&str_contains($html,'Revisie is goedgekeurd.'),'Readback confirms no repeat action');
    $check($request(701,$url,$oldWithdrawal)[0]===409,'Draft withdrawal cannot target newly approved status');
    [$status,$html]=$request(701,$url);$withdraw=$form($html,'withdraw');
    $check($status===200&&($withdraw['expected_status']??'')==='approved','Authorized manager sees approved withdrawal form');
    [$status,$html]=$request(702,$url);
    $check($status===200&&$form($html,'withdraw')===[],'Reviewer without withdrawal grant sees no action');
    $check($request(702,$url,$withdraw+['reason'=>'CI unauthorized'])[0]===403,'Review permission cannot withdraw');
    $check($request(701,$url,array_replace($withdraw,['csrf'=>$current['csrf'],'reason'=>'CI wrong action']))[0]===403,'Approval token cannot authorize withdrawal');
    $check($request(701,$url,$withdraw+['reason'=>'CI cross origin'],'https://attacker.invalid')[0]===403,'Withdrawal origin must match');
    [$status,$html]=$request(701,$url,$withdraw+['reason'=>'']);
    $check($status===422&&$form($html,'withdraw')===$withdraw&&str_contains($html,'geldige reden')&&str_contains($html,'<details open><summary>Kennis intrekken</summary>'),'Invalid reason preserves exact authorized form');
    [$status,$html]=$request(701,$url,$withdraw+['reason'=>str_repeat('x',1001).'<script>']);
    $check($status===422&&str_contains($html,'&lt;script&gt;')&&!str_contains($html,'<script>'),'Rejected reason is safely escaped');
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id=701 AND module='ai_knowledge' AND permission='withdraw'");
    $check($request(701,$url,$withdraw+['reason'=>'CI revoked'])[0]===403,'Revoked withdrawal right rejected');
    $db->exec("INSERT INTO office_module_permissions VALUES(701,'ai_knowledge','withdraw')");
    $check(count($store->approved('701','project','901','inspection'))===1,'Denied withdrawals do not change source');
    $reason='CI bron vervallen';
    $check($request(701,$url,$withdraw+['reason'=>$reason])[0]===303,'Authorized exact revision withdrawn');
    $check($store->approved('701','project','901','inspection')===[],'Withdrawn source no longer available for new advice');
    $history=$store->history('701','project','901',$id);
    $check(count($history)===2&&$history[0]['status']==='withdrawn'&&$history[0]['withdrawn_by']==='701'&&$history[0]['withdrawal_reason']===$reason&&$history[0]['content']===$rule,'Withdrawal audit retains exact content and revision');
    $check($request(701,$url,$withdraw+['reason'=>$reason])[0]===409,'Repeated withdrawal rejected');
    [$status,$html]=$request(701,$url.'&withdrawn=1');
    $check($status===200&&$form($html,'withdraw')===[]&&str_contains($html,'Revisie is ingetrokken.')&&str_contains($html,$reason),'Withdrawal readback has no repeat action');
    [$status,$html]=$request(701,$url);$revision=$form($html,'revise');
    $check($status===200&&($revision['expected_status']??'')==='withdrawn'&&($revision['knowledge_rule[unit_cost_euros]']??'')==='123,45'
        &&str_contains($html,'Onderhoudskennis reviseren'),'Manager can revise exact withdrawn maintenance source with original price');
    foreach(array_keys($revision) as $key)if(str_starts_with($key,'knowledge_rule['))unset($revision[$key]);
    $fields=['title'=>'CI onderhoud revisie 3','source'=>'CI nieuwe bron revisie','classification'=>'CI-1','material'=>'CI hout',
        'description'=>'CI herzien schilderwerk','unit'=>'m2','kind'=>'preventief','defect_code'=>'','cycle_years'=>'7',
        'cycle_basis'=>'maintenance','building_year_fallback'=>'0','unit_cost_euros'=>'234,56','price_year'=>'2026','price_kind'=>'estimate'];
    $revise=$revision+['knowledge_rule'=>$fields];
    [$status,$html]=$request(702,$url);
    $check($status===200&&$form($html,'revise')===[],'Reviewer cannot edit without create grant');
    $check($request(702,$url,$revise)[0]===403,'Review right cannot revise');
    $check($request(701,$url,array_replace($revise,['csrf'=>$withdraw['csrf']]))[0]===403,'Withdrawal token cannot revise');
    $check($request(701,$url,array_replace($revise,['content_hash'=>str_repeat('0',64)]))[0]===403,'Changed hash cannot revise');
    [$status,$html]=$request(701,$url,array_replace($revise,['knowledge_rule'=>array_replace($fields,['price_year'=>'','description'=>'CI <script>'])]));
    $check($status===422&&str_contains($html,'<details open><summary>Onderhoudskennis reviseren</summary>')&&str_contains($html,'CI &lt;script&gt;')
        &&!str_contains($html,'<script>')&&str_contains($html,'value="234,56"'),'Invalid price pairing keeps safe exact revision form');
    $check(count($store->history('701','project','901',$id))===2,'Invalid revision leaves history untouched');
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id=701 AND module='ai_knowledge' AND permission='create'");
    $check($request(701,$url,$revise)[0]===403,'Revoked creation right rejected');
    $db->exec("INSERT INTO office_module_permissions VALUES(701,'ai_knowledge','create')");
    $check($request(701,$url,$revise)[0]===303,'Structured revision saved as draft');
    $history=$store->history('701','project','901',$id);
    $check(count($history)===3&&(int)$history[0]['revision']===3&&$history[0]['status']==='draft'&&$history[0]['approved_by']===null
        &&json_decode($history[0]['content'],true)['unit_cost_cents']===23456
        &&$history[1]['status']==='withdrawn'&&$history[1]['withdrawal_reason']===$reason&&$history[1]['content']===$rule,'Exact cents and withdrawal audit preserved; new revision is draft');
    $check($store->approved('701','project','901','inspection')===[],'New draft is not an approved source');
    $check($request(701,$url,$revise)[0]===409,'Repeated revision cannot create another draft');
    [$status,$html]=$request(702,$url);$third=$form($html);
    $check($status===200&&($third['revision']??'')==='3'&&$request(702,$url,$third)[0]===303,'Independent reviewer approves exact revised source');
    $approved=$store->approved('701','project','901','inspection');
    $check(count($approved)===1&&(int)$approved[0]['revision']===3,'Revised approved source available');
    [$status,$html]=$request(701,$url);$fourth=$form($html,'revise');
    foreach(array_keys($fourth) as $key)if(str_starts_with($key,'knowledge_rule['))unset($fourth[$key]);
    $check($status===200&&($fourth['expected_status']??'')==='approved'
        &&$request(701,$url,$fourth+['knowledge_rule'=>array_replace($fields,['cycle_years'=>'8'])])[0]===303,'Approved source can be revised as a new draft');
    $check($store->approved('701','project','901','inspection')===[]&&count($store->history('701','project','901',$id))===4,'No silent fallback to previously approved source');
    foreach(['../public/index.php','../deployment/hostinger/office-test-index.php'] as $file)$check(str_contains((string)file_get_contents(__DIR__.'/'.$file),"'/office-test/beheer/ai-kennis' => 'office-ai-knowledge.php'"),'Existing router registration '.$file);
    require_once __DIR__.'/../src/Documents/OfficeKnowledgeApprovalSchema.php';
    $schema=\Brebo\Office\Documents\OfficeKnowledgeApprovalSchema::class;
    $check(in_array($schema::migrate($db),['PLANNED','VERIFIED'],true),'Schema preflight');
    $check($schema::migrate($db,true)==='VERIFIED' && $schema::migrate($db,true)==='VERIFIED','Repeatable migration');
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id=701 AND permission='review'");
    $grant="INSERT INTO office_module_permissions VALUES(701,'ai_knowledge','approve_own')";
    $db->exec($grant);
    [$status,$html]=$request(701,$url);
    $own=$form($html,'approve_own');
    $check($status===200 && ($own['revision']??'')==='4' && $form($html)===[],'Separate own approval');
    $check($request(702,$url,$own)[0]===403,'Other reviewer cannot use own action');
    $check($request(701,$url,array_replace($own,['csrf'=>str_repeat('0',64)]))[0]===403,'Own token required');
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id=701 AND permission='approve_own'");
    $check($request(701,$url,$own)[0]===403,'Revoked grant');
    $db->exec($grant);
    $check($request(701,$url,$own)[0]===303 && $request(701,$url,$own)[0]===409,'Own approval once');
    $published=$store->approved('701','project','901','inspection');
    $check(count($published)===1 && (int)$published[0]['self_approved']===1
        && $published[0]['approved_by']==='701' && $published[0]['authored_by']==='701'
        && (int)$published[0]['revision']===4,'Author identity retained');
    $check(str_contains($request(701,$url)[1],'Eigen revisie goedgekeurd'),'History identifies own approval');
    echo "OFFICE_KNOWLEDGE_REVIEW_HTTP_PASS checks=$n\n";
} catch(Throwable $e){fwrite(STDERR,substr((string)@file_get_contents($dir.'/server.log'),-3000)."\n");throw $e;}
finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    foreach($ids as $id){$db->prepare('DELETE FROM office_ai_knowledge_withdrawals WHERE knowledge_id=?')->execute([$id]);$db->prepare('DELETE FROM office_ai_knowledge_revisions WHERE knowledge_id=?')->execute([$id]);}
    foreach(array_reverse($created) as $table)$db->exec('DROP TABLE '.$table);
    foreach(glob($dir.'/*')?:[] as $file)unlink($file);
    rmdir($dir);
}
