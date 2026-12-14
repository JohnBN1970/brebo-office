<?php
declare(strict_types=1);
use Brebo\Office\Strategy\OfficeStrategy;
use Brebo\Office\Strategy\OfficeStrategyView as View;
use Brebo\Office\Finance\Center\InvestmentPreview;
use Brebo\Office\Finance\Center\InvestmentVariance;

header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);exit;}
require_once dirname(__DIR__).'/src/Strategy/OfficeStrategy.php';
require_once dirname(__DIR__).'/src/Strategy/OfficeStrategyView.php';
if(!OfficeStrategy::enabled()){http_response_code(503);exit('Directie & Strategie is nog niet geactiveerd.');}
$host=getenv('OFFICE_PUBLIC_HOST');if(!is_string($host)||$host===''||!hash_equals($host,(string)($_SERVER['HTTP_HOST']??''))||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){http_response_code(403);exit;}
if($method==='POST'&&((int)($_SERVER['CONTENT_LENGTH']??0)>160000||!hash_equals('https://'.$host,(string)($_SERVER['HTTP_ORIGIN']??'')))){http_response_code(403);exit;}
try{
    foreach(['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)require_once dirname(__DIR__).'/src/Intake/'.$file;
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $op=(new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if(!$op){header('Location: /office-test/inloggen',true,302);exit;}
    $actor=(string)$op->operatorId;$store=new OfficeStrategy($db);
    if(!$store->allows($actor)){http_response_code(403);exit('Geen Directie & Strategie-toegang.');}
    if(!OfficeStrategy::ready($db)){http_response_code(503);exit('Directiedossieropslag ontbreekt.');}
    $secret=getenv('OFFICE_DASHBOARD_CSRF_SECRET');$csrf=is_string($secret)&&strlen($secret)>=32?hash_hmac('sha256','office-strategy:v1:'.$op->sessionId,$secret):'';
    $today=OfficeStrategy::today();$year=$_GET['year']??substr($today,0,4);
    if(!is_string($year)||!preg_match('/^20[0-9]{2}$/D',$year))throw new InvalidArgumentException('Ongeldig planjaar.');
    $year=(int)$year;$id=$_GET['id']??null;$new=($_GET['new']??null)==='1';
    if($id!==null&&(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)))throw new InvalidArgumentException('Ongeldig dossier.');
    if($method==='POST'&&($id===null||$csrf===''||!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf']))){http_response_code(403);exit('Ongeldige formulierbeveiliging.');}
    $row=$id===null?null:$store->get($actor,$id);
    $p=$row['payload']??['kind'=>'business','year'=>$year];$error='';$variance=null;
    if($id!==null&&$row===null&&$method==='GET'){http_response_code(404);exit('Dossier niet gevonden.');}
    if($method==='POST'){
        $rev=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if(!is_int($rev))throw new InvalidArgumentException('Ongeldige revisie.');
        $action=is_string($_POST['action']??null)?$_POST['action']:'';
        try{
            if($action==='save'){
                $store->save($actor,$id,$rev,$_POST,$today);
            }elseif($action==='variance'){
                if(!$row||$row['kind']!=='investment'||$row['revision']!==$rev)throw new DomainException('Open de actuele investeringsrevisie.');
                $variance=InvestmentVariance::compare(InvestmentPreview::calculate($p['start_month'],$p['cash_flows']),is_string($_POST['actual']??null)?$_POST['actual']:'',is_string($_POST['source']??null)?$_POST['source']:'',$today);
            }else{
                if(($_POST['confirmed']??null)!=='yes')throw new DomainException('Bevestiging vereist.');
                $store->transition($actor,$id,$rev,$action,is_string($_POST['reason']??null)?$_POST['reason']:'',$today);
            }
            if($action!=='variance'){header('Location: '.View::url(['id'=>$id]),true,303);exit;}
        }catch(DomainException|InvalidArgumentException $e){
            http_response_code(422);$error=$e->getMessage();
            if($action==='save'){
                foreach(['kind','year','title','owner','goal','assumptions','marketing_id','parent_id','start_month','cash_flows','milestone_text'] as $k)if(is_string($_POST[$k]??null))$p[$k]=substr($_POST[$k],0,48000);
                if($row){$p['kind']=$row['kind'];$p['year']=$row['plan_year'];}
                elseif(!isset(OfficeStrategy::KINDS[$p['kind']])||!$store->can($actor,'edit',$p['kind']))$p['kind']='business';
            }
        }
    }
    $marketing=$store->marketingPlans($actor);$year=(int)($row['plan_year']??$p['year']);if($year<2000||$year>2099)$year=(int)substr($today,0,4);$p['year']=$year;$items=$store->catalogue($actor,$year);
    header('Content-Type: text/html; charset=utf-8');
    if($row||$new||$method==='POST'){
        if(!$row&&!$store->allows($actor,'edit')){http_response_code(403);exit;}
        $id??=bin2hex(random_bytes(16));
        echo View::page('Directiedossier',View::editor($store,$actor,$csrf,$id,$row,$p,$marketing,$items,$row?$store->baseline($actor,$id):null,$row?$store->history($actor,$id):[],$error,$variance));
    }else{
        $filter=$_GET['view']??'all';if(!is_string($filter)||!in_array($filter,['all','business','plans','investments'],true))throw new InvalidArgumentException('Ongeldige weergave.');
        echo View::page('Directie & Strategie',View::catalogue($store,$actor,$year,$items,$marketing,$filter));
    }
}catch(DomainException){http_response_code(403);exit('Geen toegang tot dit dossier.');}
catch(InvalidArgumentException){http_response_code(400);exit('Ongeldige dossierinvoer.');}
catch(Throwable $e){error_log('Strategy workspace unavailable: '.get_class($e));http_response_code(503);exit('Directie & Strategie tijdelijk niet beschikbaar.');}
