<?php
declare(strict_types=1);

use Brebo\Office\WorkingBudget\StockPurchaseControl;
use Brebo\Office\Governance\OfficeGovernanceCsrf;

/** Actual existing Inkoop endpoint, using the session and database fixture. */
function stockPurchaseReviewHttpFixture(PDO $db,int $order,int $otherOrder):void
{
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='office_stock_ledger_ci')throw new RuntimeException('Wrong procurement HTTP fixture.');
    require_once dirname(__DIR__).'/src/Governance/OfficeGovernanceCsrf.php';
    $dir=sys_get_temp_dir().'/stock-review-http-'.bin2hex(random_bytes(6));
    if(!mkdir($dir,0700))throw new RuntimeException('Cannot create procurement fixture router.');
    $router=$dir.'/router.php';$target=realpath(dirname(__DIR__).'/public/office-governance.php');
    file_put_contents($router,"<?php\n\$_SERVER['HTTPS']='on';require ".var_export($target,true).";\n");
    $server=stream_socket_server('tcp://127.0.0.1:0',$err,$message);
    if($server===false)throw new RuntimeException('Cannot allocate local port.');
    $address=stream_socket_get_name($server,false);fclose($server);
    $secret=hash('sha256','fixture-stock-governance-csrf');$env=getenv();
    foreach([
        'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>'stock.test',
        'OFFICE_CRM_SESSION_MODE'=>'enabled','OFFICE_TEST_GOVERNANCE_ENABLED'=>'enabled','OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_GOVERNANCE_CSRF_SECRET'=>$secret,
        'OFFICE_TEST_STOCK_ENABLED'=>'enabled','OFFICE_TEST_STOCK_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED'=>'enabled',
        'OFFICE_INTAKE_PDO_DSN'=>getenv('OFFICE_STOCK_CI_DSN'),'OFFICE_INTAKE_DB_USER'=>getenv('OFFICE_STOCK_CI_USER'),'OFFICE_INTAKE_DB_PASSWORD'=>getenv('OFFICE_STOCK_CI_PASSWORD'),
    ] as $key=>$value)$env[$key]=(string)$value;
    $process=proc_open([PHP_BINARY,'-S',$address,$router],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,null,$env);
    if(!is_resource($process))throw new RuntimeException('Cannot launch procurement HTTP fixture.');
    fclose($pipes[0]);$path='/office-test/inkoop';
    $send=static function(?int $actor,string $route,?array $post=null,?string $origin='https://stock.test')use($address,$secret):array{
        $headers=['Host: stock.test'];
        $token=$actor===null?null:hash('sha256','stock-fixture-token-'.$actor);
        if($token!==null)$headers[]='Cookie: office_test_session='.$token;
        if($post!==null){
            $headers[]='Content-Type: application/x-www-form-urlencoded';
            if($origin!==null)$headers[]='Origin: '.$origin;
            if($token!==null&&!array_key_exists('csrf',$post)){
                $post['csrf']=OfficeGovernanceCsrf::token(hash('sha256',$token),'procurement',(int)$post['project_id'],(int)$post['building_id'],$secret,time());
            }
        }
        $context=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','header'=>implode("\r\n",$headers),
            'content'=>$post===null?'':http_build_query($post),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5]]);
        $body=@file_get_contents('http://'.$address.$route,false,$context);
        $response=$http_response_header??[];
        if($body===false||!isset($response[0])||!preg_match('/\s([0-9]{3})\s/',$response[0],$m))throw new RuntimeException('Procurement HTTP fixture request failed.');
        return [(int)$m[1],$body,$response];
    };
    try{
        $ready=false;
        for($i=0;$i<80;$i++){if(($sock=@stream_socket_client('tcp://'.$address,$e,$s,.1))!==false){fclose($sock);$ready=true;break;}usleep(25000);}
        if(!$ready)throw new RuntimeException('Procurement HTTP fixture did not start.');
        $detail=$path.'?'.http_build_query(['project_id'=>18,'building_id'=>18,'stock_order'=>$order]);
        stockExpect($send(null,$detail)[0]===302,'Existing Inkoop session gate remains active');
        stockExpect($send(32,$detail)[0]===403,'No procurement membership or mandate means no review');
        [$status,$body]=$send(30,$detail);
        stockExpect($status===200&&str_contains($body,'Materiaalbestelbonnen vanuit Resources')
            &&str_contains($body,'KIT-01')&&str_contains($body,'Fixture Leverancier')
            &&str_contains($body,'Materiaalbestelbon goedkeuren'),'Actual Inkoop shows exact source-backed material order to independent reviewer');
        if(!preg_match('/name="reviewed_hash" value="([a-f0-9]{64})"/',$body,$matches))throw new RuntimeException('Missing reviewed hash in approval form.');
        $hash=$matches[1];
        stockExpect($hash===StockPurchaseControl::review($db,18,$order,30)['hash'],'Rendered approval binds exact source hash');
        [$status,$body]=$send(10,$detail);
        stockExpect($status===200&&!str_contains($body,'Materiaalbestelbon goedkeuren'),'Creator cannot approve own draft in UI');
        [$status,$body]=$send(31,$detail);
        stockExpect($status===200&&!str_contains($body,'Materiaalbestelbon goedkeuren'),'Read/write without approval mandate has no approval form');
        [$status,$body]=$send(30,$path.'?'.http_build_query(['project_id'=>18,'building_id'=>18,'stock_order'=>$otherOrder]));
        stockExpect($status===200&&str_contains($body,'Materiaalbestelbon niet beschikbaar')&&!str_contains($body,'name="reviewed_hash"'),'Cross-project order selection does not disclose review data');
        $post=['action'=>'approve_stock_order','project_id'=>18,'building_id'=>18,'stock_order_id'=>$order,
            'reviewed_hash'=>$hash,'stock_evidence'=>'Conflict opgeheven; exacte regel gecontroleerd'];
        stockExpect($send(30,$path,$post+['csrf'=>'invalid'])[0]===403,'Existing Inkoop CSRF protects stock approval');
        stockExpect($send(30,$path,$post,'https://other.test')[0]===403,'Existing Inkoop origin check protects stock approval');
        stockExpect($send(10,$path,$post)[0]===403,'Crafted own approval rejected server-side');
        stockExpect($send(31,$path,$post)[0]===403,'Crafted unprivileged approval rejected server-side');
        stockExpect($send(30,$path,array_replace($post,['reviewed_hash'=>str_repeat('0',64)]))[0]===403,'Stale reviewed hash rejected over HTTP');
        stockExpect($send(30,$path,array_replace($post,['stock_order_id'=>$otherOrder]))[0]===403,'Cross-project approval rejected');
        stockExpect($send(30,$path,$post)[0]===303&&$send(30,$path,$post)[0]===303,'Independent approval and exact retry through existing Inkoop');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_purchase_approvals WHERE order_id=$order AND approved_by=30")->fetchColumn()===1,'One approval record after retry');
        [$status,$body]=$send(10,$detail);
        stockExpect($status===200&&str_contains($body,'Verstrekking registreren')&&str_contains($body,'geen verzending vanuit dit scherm'),'Award actor sees explicit registration, not supplier send');
        $award=array_replace($post,['action'=>'issue_stock_order','stock_evidence'=>'Fixture opdrachtbewijs']);
        stockExpect($send(30,$path,$award)[0]===403,'Approval right alone is not award authority');
        stockExpect($send(10,$path,array_replace($award,['reviewed_hash'=>str_repeat('0',64)]))[0]===403,'Award form binds reviewed hash');
        stockExpect($send(10,$path,$award)[0]===303&&$send(10,$path,$award)[0]===303,'Award registration and idempotent retry via existing Inkoop');
        stockExpect($db->query("SELECT status FROM office_work_budget_purchase_orders WHERE id=$order")->fetchColumn()==='issued','Existing canonical order issued once');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_procurement_orders WHERE project_id=18")->fetchColumn()===1,'Existing cancelled legacy record preserved; no mirrored obligation');
        [$status,$body]=$send(10,$detail);
        stockExpect($status===200&&str_contains($body,'Verstrekking geregistreerd')&&!str_contains($body,'name="reviewed_hash"'),'Issued detail has audit evidence and no repeat action');
        $open=StockPurchaseControl::review($db,18,$order,10)['delivery']['open_milli'];
        stockExpect(str_contains($body,'Leverdatum nog niet bevestigd')&&str_contains($body,'Leverdatum registreren'),'Existing Inkoop shows unknown promised date after issue');
        $postDelivery=['action'=>'confirm_stock_delivery','project_id'=>18,'building_id'=>18,'stock_order_id'=>$order,
            'delivery_order_hash'=>$hash,'delivery_open'=>$open,'delivery_revision'=>0,'delivery_operation'=>'confirm',
            'delivery_date'=>'2027-03-19','stock_evidence'=>'Fixture leveranciersbevestiging'];
        stockExpect($send(10,$path,$postDelivery+['csrf'=>'invalid'])[0]===403,'Delivery confirmation CSRF enforced');
        stockExpect($send(10,$path,$postDelivery,'https://other.test')[0]===403,'Delivery confirmation origin enforced');
        stockExpect($send(32,$path,$postDelivery)[0]===403,'Unauthorized delivery confirmation refused');
        stockExpect($send(10,$path,array_replace($postDelivery,['delivery_open'=>$open-1]))[0]===403,'Exact open quantity rechecked');
        stockExpect($send(10,$path,array_replace($postDelivery,['delivery_order_hash'=>str_repeat('0',64)]))[0]===403,'Source hash rechecked');
        stockExpect($send(10,$path,$postDelivery)[0]===303,'Supplier-confirmed date saved in existing Inkoop');
        stockExpect($send(10,$path,$postDelivery)[0]===403,'Stale delivery POST refused');
        [$status,$body]=$send(10,$detail);
        stockExpect($status===200&&str_contains($body,'Bevestigde leverdatum: 2027-03-19')&&str_contains($body,'Fixture leveranciersbevestiging'),'Confirmed date and evidence read back');
        $clear=array_replace($postDelivery,['delivery_operation'=>'revoke','delivery_date'=>'','delivery_revision'=>1,'stock_evidence'=>'Leverancier meldt uitstel']);
        stockExpect($send(10,$path,$clear)[0]===303,'Supplier confirmation can be revoked explicitly');
        [$status,$body]=$send(10,$detail);
        stockExpect($status===200&&str_contains($body,'Leverdatum nog niet bevestigd'),'Revocation removes forecast arrival, not order');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_delivery_confirmations c JOIN office_work_budget_purchase_order_lines l ON l.id=c.order_line_id WHERE l.order_id=$order")->fetchColumn()===2,'Exact two append-only supplier events');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_work_budget_receipts r JOIN office_work_budget_purchase_order_lines l ON l.id=r.order_line_id WHERE l.order_id=$order")->fetchColumn()===0,'Delivery promises never create physical receipts');
        echo "OFFICE_STOCK_PURCHASE_REVIEW_HTTP=PASS\n";
    }catch(Throwable $error){
        if(is_file($dir.'/server.log'))fwrite(STDERR,substr((string)file_get_contents($dir.'/server.log'),-8000));
        throw $error;
    }finally{
        proc_terminate($process);proc_close($process);
        @unlink($router);@unlink($dir.'/server.log');@rmdir($dir);
    }
}
