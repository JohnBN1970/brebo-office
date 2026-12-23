<?php
declare(strict_types=1);

use Brebo\Office\Resources\OfficeStockWorkspace as Stock;
use Brebo\Office\Resources\OfficeStockLotMetadata as Lots;
use Brebo\Office\WorkingBudget\ProjectMaterialSchedule;

require_once dirname(__DIR__).'/src/Resources/OfficeStockWorkspace.php';
require_once dirname(__DIR__).'/src/Resources/OfficeStockLotMetadata.php';

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
$settings=$path==='/office-test/instellingen/voorraad';
$operation='/office-test/resources/voorraad';
$adminPath='/office-test/instellingen/voorraad';
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');http_response_code(405);exit;}
if(!Stock::enabled()||(!$settings&&$path!==$operation)){http_response_code(404);exit;}
$host=getenv('OFFICE_PUBLIC_HOST');
if(!is_string($host)||$host===''||!hash_equals($host,(string)($_SERVER['HTTP_HOST']??''))||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){
    http_response_code(403);exit;
}
$secret=getenv('OFFICE_TEST_STOCK_CSRF_SECRET');
if(!is_string($secret)||strlen($secret)<32){http_response_code(503);exit('Voorraadbeveiliging ontbreekt.');}
foreach(['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)require_once dirname(__DIR__).'/src/Intake/'.$file;
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$val=static function(array $input,string $key,string $default=''):string{
    $v=$input[$key]??$default;if(!is_string($v))throw new DomainException('Ongeldige invoer.');return $v;
};
$flag=static function(array $input,string $key):bool{
    $v=$input[$key]??'0';if(!in_array($v,['0','1'],true))throw new DomainException('Ongeldige bevoegdheid.');return $v==='1';
};
$url=static fn(string $base,array $args=[]):string=>$base.($args===[]?'':'?'.http_build_query($args,'','&',PHP_QUERY_RFC3986));
$notice='';
try {
    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');
    if(!is_string($dsn)||!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Database unavailable.');
    $db=new PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $database=$db->query('SELECT DATABASE()')->fetchColumn();
    $fixture=PHP_SAPI==='cli-server'&&getenv('OFFICE_STOCK_HTTP_FIXTURE')==='enabled'
        &&$host==='stock.test'&&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)
        &&str_starts_with($dsn,'mysql:host=127.0.0.1;')&&$database==='office_stock_ledger_ci';
    if(!$fixture&&!in_array($database,['brebo_office_test','u213420663_office_test'],true))throw new RuntimeException('Wrong database.');
    $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
    $operator=$provider->currentOperator();
    if($operator===null){http_response_code(401);exit('Aanmelden vereist.');}
    try{$actor=Stock::integer($operator->operatorId,true);}catch(DomainException $e){http_response_code(403);exit('Geen geldige Office-operator.');}
    $workspace=new Stock($db,$actor,null,getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:'');
    if($settings?!$workspace->isAdmin():!Stock::allows($db,$actor,'read')){http_response_code(403);exit('Geen toegang tot dit voorraadscherm.');}
    Stock::verifySchema($db);
    $lotReady=Lots::ready($db);
    $lotService=$lotReady?new Lots($db,$actor):null;
    $lotManage=$settings&&$lotService!==null&&$lotService->canManage();
    $lotData=null;$lotNotice='';$lotSelection=null;$lotPage=0;
    $csrf=hash_hmac('sha256','stock:'.$path.':'.$operator->sessionId,$secret);
    require_once dirname(__DIR__).'/src/WorkingBudget/ProjectMaterialSchedule.php';
    $planningEnabled=!$settings&&ProjectMaterialSchedule::enabled();
    $planningView=$planningEnabled&&($val($_GET,'view')==='planning'||($method==='POST'&&($_POST['action']??null)==='assign_planning'));
    $planningProject=null;$planningData=null;$planningNotice='';$planningProjects=['rows'=>[],'more'=>false];$planningLine=null;$planningPage=0;
    if($planningView){
        $materialSchedule=new ProjectMaterialSchedule($db);
        $selection=$method==='POST'?($_POST['planning_project']??null):($_GET['planning_project']??null);
        $planningProject=$selection===null||$selection===''?null:Stock::integer($selection,true);
        $planningLine=isset($_GET['plan_line'])?Stock::integer($_GET['plan_line'],true):null;
        $planningPage=Stock::integer($_GET['plan_page']??'0');
        if($planningPage>100)throw new DomainException('Ongeldige materiaalplanningpagina.');
    }
    $position=isset($_GET['position'])?Stock::integer($_GET['position'],true):null;
    $search=$val($_GET,'q');$page=Stock::integer($_GET['page']??'0');
    if($method==='POST'){
        if(!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])
            ||!is_string($_SERVER['HTTP_ORIGIN']??null)||!hash_equals('https://'.$host,$_SERVER['HTTP_ORIGIN'])){
            http_response_code(403);exit('Ongeldige formulierbeveiliging.');
        }
        try {
            $action=$val($_POST,'action');
            if($settings) {
                switch($action){
                    case 'location':
                        $workspace->addLocation($val($_POST,'code'),$val($_POST,'name'));$position=null;break;
                    case 'position':
                        $position=$workspace->addPosition(Stock::integer($_POST['location']??null,true),Stock::integer($_POST['article']??null,true));break;
                    case 'policy':
                        $position=Stock::integer($_POST['position']??null,true);
                        $workspace->savePolicy($position,$val($_POST,'mode'),Stock::quantity($_POST['min']??null),
                            Stock::quantity($_POST['max']??null),Stock::integer($_POST['revision']??null),$val($_POST,'reason'));break;
                    case 'lot_policy':
                        if(!$lotManage){http_response_code(403);exit('Partijbeheer niet vrijgegeven.');}
                        $position=Stock::integer($_POST['position']??null,true);
                        $lotService->savePolicy($position,$val($_POST,'method'),Stock::integer($_POST['lot_revision']??null),$val($_POST,'reason'));break;
                    case 'lot_evidence':
                        if(!$lotManage){http_response_code(403);exit('Partijbeheer niet vrijgegeven.');}
                        $position=Stock::integer($_POST['position']??null,true);
                        $lotService->saveEvidence($position,Stock::integer($_POST['receipt']??null,true),Stock::integer($_POST['lot_revision']??null),
                            $flag($_POST,'single_lot'),$val($_POST,'lot_code'),$val($_POST,'expiry_kind'),$val($_POST,'expires_on'),
                            $val($_POST,'quality_state'),$val($_POST,'evidence_ref'),$val($_POST,'reason'));break;
                    case 'permissions':
                        $workspace->setPermissions(Stock::integer($_POST['target']??null,true),$flag($_POST,'read'),$flag($_POST,'count'),
                            $flag($_POST,'expected_read'),$flag($_POST,'expected_count'),$val($_POST,'reason'));$position=null;break;
                    default:http_response_code(403);exit('Operationele acties horen onder Resources.');
                }
            } elseif($action==='assign_planning'){
                if(!$planningEnabled||!$planningView||$planningProject===null){http_response_code(403);exit('Materiaalplanning niet vrijgegeven.');}
                $access=new \Brebo\Office\Project\OfficeNativeProjectAccess($db);
                if(!$access->canManage($actor,$planningProject)){http_response_code(403);exit('Geen recht om materiaal aan planning te koppelen.');}
                $binding=$val($_POST,'activity_binding');
                if(!preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D',$binding,$match))throw new DomainException('Selecteer een actuele activiteit.');
                $materialSchedule->assign($planningProject,$actor,Stock::integer($_POST['baseline_line']??null,true),
                    Stock::integer($match[1],true),Stock::integer($match[2],true),
                    Stock::integer($_POST['assignment_revision']??null),$val($_POST,'reason'));
                header('Location: '.$url($path,['view'=>'planning','planning_project'=>$planningProject,'saved'=>'1']),true,303);exit;
            } elseif($action==='register_return'){
                if(!$workspace->canCount()){http_response_code(403);exit('Geen magazijnrecht voor retourregistratie.');}
                $condition=$val($_POST,'condition');
                if(!in_array($condition,['reusable','damaged'],true))throw new DomainException('Ongeldige retourconditie.');
                $receiptRaw=$val($_POST,'receipt');
                $receipt=$receiptRaw===''?null:Stock::integer($receiptRaw,true);
                $workspace->registerReturn(
                    Stock::integer($_POST['project']??null,true),
                    Stock::integer($_POST['baseline_line']??null,true),
                    Stock::integer($_POST['position']??null,true),
                    Stock::quantity($_POST['quantity']??null),
                    $val($_POST,'request_key'),
                    $val($_POST,'reason'),
                    $val($_POST,'source_type'),
                    $receipt,
                    $condition==='reusable',
                    $val($_POST,'evidence_ref')
                );
                header('Location: '.$url($path,['view'=>'quarantine','saved'=>'1']).'#quarantine',true,303);exit;
            } elseif($action==='resolve_quarantine'){
                if(!$workspace->canManageQuarantine()){http_response_code(403);exit('Quarantainebeheer niet vrijgegeven.');}
                $receiptRaw=$val($_POST,'receipt');
                $receipt=$receiptRaw===''?null:Stock::integer($receiptRaw,true);
                $workspace->resolveQuarantine(
                    Stock::integer($_POST['project']??null,true),
                    Stock::integer($_POST['baseline_line']??null,true),
                    Stock::integer($_POST['position']??null,true),
                    Stock::integer($_POST['quantity_milli']??null,true),
                    $val($_POST,'request_key'),
                    $val($_POST,'reason'),
                    $val($_POST,'disposition'),
                    $val($_POST,'evidence_ref'),
                    $receipt
                );
                header('Location: '.$url($path,['view'=>'quarantine','saved'=>'1']).'#quarantine',true,303);exit;
            } else {
                if($action!=='count'||!$workspace->canCount()){http_response_code(403);exit('Deze actie is niet toegestaan onder Resources.');}
                $position=Stock::integer($_POST['position']??null,true);
                $workspace->countStock($position,Stock::quantity($_POST['quantity']??null),Stock::integer($_POST['revision']??null),
                    $val($_POST,'request_key'),$val($_POST,'reason'));
            }
            $params=['saved'=>'1'];if($position!==null)$params['position']=$position;
            header('Location: '.$url($path,$params),true,303);exit;
        }catch(DomainException|InvalidArgumentException $e){http_response_code(422);$notice='Wijziging niet opgeslagen. '.$e->getMessage();}
    }
    if($planningView){
        $planningProjects=$materialSchedule->projects($actor);
        if($planningProject!==null){
            $access=new \Brebo\Office\Project\OfficeNativeProjectAccess($db);
            if(!$access->canRead($actor,$planningProject)){http_response_code(403);exit('Geen toegang tot projectplanning.');}
            try{$planningData=$materialSchedule->forProject($planningProject,$actor);}
            catch(DomainException $e){$planningNotice='Materiaalplanning niet beschikbaar: actuele vergrendelde begroting of bron ontbreekt.';}
        }
    }
    $result=$planningView?['rows'=>[],'more'=>false]:$workspace->positions($settings,$search,$page);
    if($planningView)$position=null;
    $detail=$position===null?[]:$workspace->positions($settings,'',0,$position)['rows'];
    if($position!==null&&count($detail)!==1){http_response_code(404);exit('Voorraadpositie niet gevonden.');}
    $row=$detail[0]??null;
    $locations=[];$articles=[];$catalogueNotice='';$operators=[];$history=[];
    if($settings){
        $locations=$workspace->locations();$operators=$workspace->operators();
        try{$articles=$workspace->articles($val($_GET,'article_q'));}
        catch(Throwable $e){$catalogueNotice='Artikelkeuze niet beschikbaar: controleer materialen-leesrecht en de geverifieerde artikelbron.';}
    }elseif($row!==null){$history=$workspace->history($position);}
    if($row!==null&&$lotService!==null){
        try{
            $lotPage=Stock::integer($_GET['lot_page']??'0');
            $lotData=$lotService->forPosition($position,$settings,$lotPage);
            $selectedReceipt=isset($_GET['lot_receipt'])?Stock::integer($_GET['lot_receipt'],true):null;
            if($lotManage&&$selectedReceipt!==null)foreach($lotData['receipts']as$receipt)if($receipt['receipt_id']===$selectedReceipt)$lotSelection=$receipt;
        }catch(DomainException $e){$lotNotice='Partijgegevens vragen controle; geen bruikbaar saldo afgeleid.';}
        catch(Throwable $e){$lotNotice='Partijgegevens tijdelijk niet beschikbaar.';error_log('Office lot metadata: '.$e::class);}
    }elseif($row!==null&&getenv('OFFICE_TEST_STOCK_LOT_METADATA_ENABLED')==='enabled')$lotNotice='Partijregistratie nog niet geverifieerd.';
    $canCount=!$settings&&$workspace->canCount();
    $quarantineReady=$canCount&&Stock::quarantineSchemaReady($db);
    $returnCandidates=$canCount?$workspace->returnCandidates():[];
    $quarantineItems=$quarantineReady?$workspace->quarantineItems():[];
}catch(DomainException $e){http_response_code(400);exit('Ongeldige voorraadselectie.');}
catch(Throwable $e){error_log('Office stock workspace: '.$e::class);http_response_code(503);exit('Voorraad is nog niet beschikbaar.');}

$hidden=static fn(string $key,mixed $value):string=>'<input type="hidden" name="'.$h($key).'" value="'.$h($value).'">';
$form=static fn(string $action):string=>'<form method="post" action="'.$h($path).'">'.$hidden('csrf',$csrf).$hidden('action',$action);
$fmt=static fn(?int $n):string=>$h(Stock::format($n));
$status=static function(array $r):string{
    if(!$r['reconciled'])return 'Controle vereist';
    if($r['physical_milli']===null)return 'Nog niet geteld';
    if($r['mode']===null)return 'Beleid ontbreekt';
    if($r['below_minimum'])return 'Vrij onder minimum';
    return 'Beschikbaar';
};
$events=['count'=>'Telling','reserve'=>'Reservering','release'=>'Vrijgave','receive'=>'Ontvangst','issue'=>'Uitgifte','return'=>'Retour',
    'issue_receipt'=>'Uitgifte levering','release_receipt'=>'Vrijgave levering','return_receipt'=>'Retour levering',
    'quarantine_return'=>'Beschadigde retour','quarantine_receipt_return'=>'Beschadigde ontvangstretour',
    'quarantine_release'=>'Quarantaine vrijgegeven','quarantine_dispose'=>'Quarantaine afgevoerd'];
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $settings?'Voorraadbeheer':'Voorraad' ?> · CompanyControl</title>
<link rel="stylesheet" href="/office-test/assets/office-stock.css">
</head><body><main class="stock-workspace">
<header class="stock-heading">
<p><?= $settings?'<a href="/office-test/instellingen">Beheer</a> / Voorraad':'Resources / Voorraad' ?></p>
<h1><?= $settings?'Voorraadbeheer':'Voorraad' ?></h1>
<p><?= $settings?'Inrichten van magazijnen, bestaande artikelen, voorraadbeleid en voorraadrechten.':'Fysieke voorraad, gereserveerde aantallen en vrije beschikbaarheid per artikel en locatie.' ?></p>
</header>
<?php if($notice!==''):?><p class="stock-notice" role="alert"><?= $h($notice) ?></p><?php elseif(($_GET['saved']??'')==='1'):?><p role="status">Wijziging opgeslagen.</p><?php endif; ?>
<?php if($planningEnabled||$canCount): ?>
<nav aria-label="Resources voorraad"><a href="<?= $h($path) ?>">Voorraadoverzicht</a><?php if($planningEnabled): ?> · <a href="<?= $h($url($path,['view'=>'planning'])) ?>" <?= $planningView?'aria-current="page"':'' ?>>Materiaalplanning</a><?php endif; ?><?php if($canCount): ?> · <a href="<?= $h($path) ?>#quarantine">Retouren / schade</a><?php endif; ?></nav>
<?php endif; ?>
<?php if($canCount): ?>
<section class="stock-panel" id="return-intake"><h2>Materiaal retourmelden</h2>
<p>Dit wordt door uitvoerder of magazijn verwerkt; de monteur hoeft niets te registreren. Kies de exacte uitgiftebron en registreer alleen wat fysiek is teruggekomen.</p>
<?php if($returnCandidates===[]): ?><p>Geen openstaande projectuitgiften beschikbaar voor retour.</p>
<?php else: ?>
<div class="stock-table"><table><thead><tr><th>Artikel</th><th>Project</th><th>Begrotingsregel</th><th>Bron</th><th>Maximaal retour</th><th>Retour verwerken</th></tr></thead><tbody>
<?php foreach($returnCandidates as $candidate): ?><tr>
<td><?= $h($candidate['article_code']) ?><small><?= $h($candidate['specification']) ?> · <?= $h($candidate['location_code']) ?></small></td>
<td>#<?= $h($candidate['project_id']) ?></td><td>#<?= $h($candidate['baseline_line_id']) ?></td>
<td><?= $candidate['receipt_id']===null?'Projectuitgifte':'Ontvangst #'.$h($candidate['receipt_id']) ?></td>
<td><?= $fmt($candidate['returnable_milli']) ?> <?= $h($candidate['unit']) ?></td>
<td><?= $form('register_return').$hidden('project',$candidate['project_id']).$hidden('baseline_line',$candidate['baseline_line_id'])
    .$hidden('position',$candidate['position_id']).$hidden('source_type',$candidate['source_type'])
    .$hidden('receipt',$candidate['receipt_id']??'').$hidden('request_key',bin2hex(random_bytes(32))) ?>
<label>Retourhoeveelheid (<?= $h($candidate['unit']) ?>)<input name="quantity" inputmode="decimal" required placeholder="Werkelijk retour"></label>
<label>Conditie<select name="condition" required><option value="reusable">Heel en herbruikbaar</option><option value="damaged" <?= $quarantineReady?'':'disabled' ?>>Beschadigd / quarantaine<?= $quarantineReady?'':' (nog niet vrijgegeven)' ?></option></select></label>
<label>Bewijsreferentie (foto / dossier; verplicht bij beschadiging)<input name="evidence_ref" maxlength="500"></label>
<label>Reden / toelichting<input name="reason" maxlength="500" required></label>
<button>Retour registreren</button></form></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<section class="stock-panel" id="quarantine"><h2>Retouren en schadeafhandeling</h2>
<p>Monteurs hoeven niets te registreren. Uitvoerder of magazijn verwerkt retouren. Herstelde materialen worden na controle vrijgegeven; afgekeurde materialen worden afgevoerd. Een fysieke afvoer maakt niet automatisch een leverancierscredit of financiële boeking aan.</p>
<?php if(!$quarantineReady): ?>
<p role="status">Quarantaineadministratie nog niet geïnstalleerd of geverifieerd. Retourbeoordeling blijft geblokkeerd.</p>
<?php elseif($quarantineItems===[]): ?>
<p>Geen openstaande beschadigde retouren.</p>
<?php else: ?>
<div class="stock-table"><table><thead><tr><th>Artikel</th><th>Locatie</th><th>Project</th><th>Begrotingsregel</th><th>Ontvangst</th><th>Quarantaine</th><th>Beoordeling</th></tr></thead><tbody>
<?php foreach($quarantineItems as $item): ?><tr>
<td><?= $h($item['article_code']) ?><small><?= $h($item['specification']) ?></small></td>
<td><?= $h($item['location_code']) ?></td><td>#<?= $h($item['project_id']) ?></td><td>#<?= $h($item['baseline_line_id']) ?></td>
<td><?= $item['receipt_id']===null?'Uitgifte':('#'.$h($item['receipt_id'])) ?></td><td><?= $fmt($item['quantity_milli']) ?> <?= $h($item['unit']) ?></td>
<td><?= $form('resolve_quarantine').$hidden('project',$item['project_id']).$hidden('baseline_line',$item['baseline_line_id'])
    .$hidden('position',$item['position_id']).$hidden('quantity_milli',$item['quantity_milli'])
    .$hidden('receipt',$item['receipt_id']??'').$hidden('request_key',bin2hex(random_bytes(32))) ?>
<label>Bewijsreferentie (foto / dossier)<input name="evidence_ref" maxlength="500" required></label>
<label>Beoordeling / reden<input name="reason" maxlength="500" required></label>
<button name="disposition" value="release">Hersteld en vrijgeven</button>
<button name="disposition" value="dispose">Afgekeurd en afvoeren</button></form></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<?php endif; ?>
<?php if($planningView): ?>
<section class="stock-panel">
<h2>Materiaalplanning per project</h2>
<p>De actuele planning bepaalt de benodigddatum; de vergrendelde werkbegroting bepaalt de hoeveelheid. Geen dubbele hoeveelheden of automatische inkoop op basis van een conceptplanning.</p>
<form class="stock-search" method="get" action="<?= $h($path) ?>">
<?= $hidden('view','planning') ?>
<label>Project<select name="planning_project" required><option value="">Selecteer project</option>
<?php foreach($planningProjects['rows'] as $p): ?><option value="<?= $h($p['id']) ?>" <?= $planningProject===(int)$p['id']?'selected':'' ?>><?= $h($p['title']) ?></option><?php endforeach; ?>
</select></label><button>Openen</button></form>
<?php if($planningProjects['more']): ?><p>Maximaal 500 projecten getoond. Selecteer een project binnen de beschikbare lijst.</p><?php endif; ?>
<?php if($planningNotice!==''): ?><p role="status"><?= $h($planningNotice) ?></p><?php endif; ?>
<?php if($planningData!==null): 
$states=['missing_assignment'=>'Nog koppelen','invalid_material'=>'Materiaalidentiteit of hoeveelheid controleren','invalid_assignment'=>'Koppeling controleren','closed_activity'=>'Activiteit afgesloten','invalid_activity'=>'Activiteit controleren','missing_dates'=>'Datum ontbreekt','review_required'=>'Planning gewijzigd: herbeoordelen','draft_planning'=>'Conceptplanning','scheduled'=>'Gepland'];
?>
<p>Werkbegroting <?= $h($planningData['baseline_id']) ?> · versie <?= $h($planningData['baseline_version']) ?>. <?= $planningData['schedule_complete']?'Alle materiaalregels gepland.':'Nog niet alle materiaalregels zijn ingepland.' ?></p>
<p class="stock-muted">Leverancierslevertijden, veiligheidsmarge, technische vrijgave en voorraad-/orderdekking worden afzonderlijk gecontroleerd. Dit scherm plaatst geen bestelling.</p>
<div class="stock-table"><table><thead><tr><th>Materiaalregel</th><th>Hoeveelheid</th><th>Activiteit</th><th>Benodigd op</th><th>Bestellingen / leverdata</th><th>Status</th></tr></thead><tbody>
<?php foreach(array_slice($planningData['rows'],$planningPage*50,50) as $r): ?>
<tr><td><?= $h($r['material']['article_code']??'Onbekend') ?><small><?= $h($r['material']['specification']??'Identiteit controleren') ?> · regel <?= $h($r['baseline_line_id']) ?></small></td>
<td><?= $fmt($r['material']['quantity_milli']??null) ?> <?= $h($r['material']['unit']??'') ?></td>
<td><?= $h($r['activity_code']??'—') ?> <small><?= $h($r['activity_title']??'') ?></small></td>
<td><?= $h($r['needed_on']??'Onbekend') ?></td>
<td><?php if(!$r['delivery_scope_complete']): ?>Leveringsbron niet volledig geverifieerd.
<?php elseif($r['deliveries']===[]): ?>Geen actuele materiaalbestelbon.
<?php else: foreach($r['deliveries'] as $supply): ?>
<div>Bon <?= $h($supply['order_id']) ?> · <?= $fmt($supply['open_milli']) ?> <?= $h($r['material']['unit']??'') ?> open
<small><?= $h(match($supply['risk']){'draft_not_committed'=>'Concept (niet verstrekt)','received'=>'Volledig ontvangen, geen voorraadbewijs','date_unconfirmed'=>'Leverdatum onbekend / hercontrole','delivery_overdue'=>'Leverdatum verstreken: '.$supply['expected_on'],'need_date_unknown'=>'Bevestigd '.$supply['expected_on'].'; benodigddatum onbekend','after_needed_date'=>'Te laat voor planning: '.$supply['expected_on'],default=>'Bevestigd '.$supply['expected_on']}) ?></small>
<?php if(isset($supply['late_days'])): ?>
<strong><?= $r['state']==='review_required' ? 'Voorlopig · hercontrole nodig · ' : '' ?>Leverrisico +<?= $h(number_format($supply['late_days']/7,1,',','.')) ?> wk (<?= (int)$supply['late_days'] ?> d) na benodigddatum</strong>
<?php endif; ?></div>
<?php endforeach; endif; ?></td>
<td><?= $h($states[$r['state']]??'Controle vereist') ?>
<?php if($r['has_existing_purchase']||$r['has_existing_stock_allocation']): ?><small>Bestaande inkoop / voorraaddekking: niet automatisch wijzigen.</small><?php endif; ?>
<?php if($planningData['can_assign']&&$r['material']!==null&&$planningData['activities']!==[]): ?>
<small><a href="<?= $h($url($path,['view'=>'planning','planning_project'=>$planningProject,'plan_page'=>$planningPage,'plan_line'=>$r['baseline_line_id']])) ?>#material-assignment">Koppelen / herbeoordelen</a></small>
<?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<nav aria-label="Materiaalplanning paginering"><?php if($planningPage>0): ?><a href="<?= $h($url($path,['view'=>'planning','planning_project'=>$planningProject,'plan_page'=>$planningPage-1])) ?>">Vorige</a> <?php endif; ?><?php if(count($planningData['rows'])>($planningPage+1)*50): ?><a href="<?= $h($url($path,['view'=>'planning','planning_project'=>$planningProject,'plan_page'=>$planningPage+1])) ?>">Volgende</a><?php endif; ?></nav>
<?php if($planningData['can_assign']&&$planningLine!==null): 
$selected=null;
foreach($planningData['rows'] as $candidate)if($candidate['baseline_line_id']===$planningLine)$selected=$candidate;
if($selected!==null&&$selected['material']!==null&&$planningData['activities']!==[]):
?>
<section id="material-assignment"><h3>Materiaalregel <?= $h($selected['baseline_line_id']) ?> koppelen</h3>
<p><?= $h($selected['material']['article_code'].' · '.$selected['material']['specification']) ?> · <?= $fmt($selected['material']['quantity_milli']) ?> <?= $h($selected['material']['unit']) ?></p>
<?= $form('assign_planning').$hidden('planning_project',$planningProject).$hidden('baseline_line',$selected['baseline_line_id']).$hidden('assignment_revision',$selected['assignment_revision']) ?>
<label>Activiteit<select name="activity_binding" required><option value="">Selecteer actuele activiteit</option>
<?php foreach($planningData['activities'] as $a): ?><option value="<?= $h($a['id'].':'.$a['revision']) ?>" <?= $selected['activity_id']===(int)$a['id']?'selected':'' ?>><?= $h($a['code'].' · '.$a['title'].' · '.($a['starts_at']??'Geen datum')) ?></option><?php endforeach; ?>
</select></label><label>Reden / controle<input name="reason" maxlength="500" required></label><button>Koppeling opslaan</button></form></section>
<?php endif; endif; ?>
<?php if($planningData['rows']===[]): ?><p>Geen materiaalregels in de huidige werkbegroting.</p><?php endif; ?>
<?php if($planningData['activity_limit']): ?><p>Maximaal 500 actieve activiteiten getoond.</p><?php endif; ?>
<?php endif; ?>
</section>
<?php else: ?>
<?php if($settings):?>
<div class="stock-grid">
<section class="stock-panel"><h2>Magazijnen en locaties</h2>
<p>Nieuwe locaties beginnen zonder voorraad. Een eerste telling gebeurt uitsluitend onder Resources.</p>
<?= $form('location') ?><label>Locatiecode<input name="code" maxlength="64" required placeholder="MAG-01"></label>
<label>Naam<input name="name" maxlength="190" required></label><button>Locatie toevoegen</button></form>
<table><thead><tr><th>Code</th><th>Locatie</th></tr></thead><tbody>
<?php foreach($locations as $l):?><tr><td><?= $h($l['code']) ?></td><td><?= $h($l['name']) ?></td></tr><?php endforeach;?>
</tbody></table>
</section>
<section class="stock-panel"><h2>Artikel aan locatie koppelen</h2>
<p>Uitsluitend bestaande beoordeelde artikelen; geen tweede artikelbestand. Technische identiteit en eenheid worden uit de bron overgenomen.</p>
<form method="get" action="<?= $h($path) ?>"><label>Artikel zoeken<input name="article_q" value="<?= $h($val($_GET,'article_q')) ?>" maxlength="120"></label><button>Zoeken</button></form>
<?php if($catalogueNotice!==''):?><p role="status"><?= $h($catalogueNotice) ?></p>
<?php elseif($locations!==[]&&$articles!==[]):?>
<?= $form('position') ?><label>Locatie<select name="location" required><?php foreach($locations as $l):?><option value="<?= $h($l['id']) ?>"><?= $h($l['code'].' · '.$l['name']) ?></option><?php endforeach;?></select></label>
<label>Artikel (maximaal 50 zoekresultaten)<select name="article" required>
<?php foreach($articles as $a):?><option value="<?= $h($a['catalogue_article_id']) ?>"><?= $h($a['article_code'].' · '.$a['specification'].' · '.$a['unit']) ?></option><?php endforeach;?></select></label>
<button>Artikel koppelen</button></form>
<?php else:?><p>Maak eerst een locatie aan of zoek een beoordeeld artikel.</p><?php endif;?>
</section></div>
<?php endif; ?>
<section class="stock-panel"><h2><?= $settings?'Voorraadbeleid per artikel en locatie':'Voorraadoverzicht' ?></h2>
<form class="stock-search" method="get" action="<?= $h($path) ?>"><label>Artikel of locatie<input name="q" maxlength="120" value="<?= $h($search) ?>"></label><button>Zoeken</button></form>
<?php if($result['rows']===[]):?><p>Nog geen voorraadposities gevonden. Een ontbrekende positie is geen nulvoorraad.</p><?php else:?>
<div class="stock-table"><table><thead><tr><th>Artikel</th><th>Locatie</th><th>Eenheid</th><th>Fysiek</th><th>Gereserveerd</th><th>Quarantaine</th><th>Vrij</th><th>Min.</th><th>Max.</th><th>Status</th></tr></thead><tbody>
<?php foreach($result['rows'] as $r):?><tr>
<td><a href="<?= $h($url($path,['position'=>$r['id'],'q'=>$search,'page'=>$page])) ?>"><?= $h($r['article_code']) ?></a><small><?= $h($r['specification']) ?></small></td>
<td><?= $h($r['location_code']) ?></td><td><?= $h($r['unit']) ?></td>
<td><?= $fmt($r['physical_milli']) ?></td><td><?= $fmt($r['reserved_milli']) ?></td><td><?= $fmt($r['quarantined_milli']) ?></td><td><?= $fmt($r['available_milli']) ?></td>
<td><?= $fmt($r['min_milli']) ?></td><td><?= $fmt($r['max_milli']) ?></td>
<td><?= $h($status($r)) ?></td></tr><?php endforeach;?>
</tbody></table></div>
<?php endif;?>
<nav aria-label="Paginering"><?php if($page>0):?><a href="<?= $h($url($path,['q'=>$search,'page'=>$page-1])) ?>">Vorige</a> <?php endif;?><?php if($result['more']):?><a href="<?= $h($url($path,['q'=>$search,'page'=>$page+1])) ?>">Volgende</a><?php endif;?></nav>
<p class="stock-muted">Een signaal onder minimum is nog geen bestelvoorstel: open orders, leverdata en toekomstige vraag moeten eerst worden verrekend.</p>
</section>
<?php if($row!==null):?>
<section class="stock-panel" id="position"><h2><?= $h($row['article_code'].' · '.$row['location_code']) ?></h2><p><?= $h($row['specification'].' · '.$row['unit']) ?></p>
<?php if($settings):?>
<?= $form('policy').$hidden('position',$row['id']).$hidden('revision',$row['policy_revision']??0) ?>
<label>Bestelmethode<select name="mode" required><option value="" <?= $row['mode']===null?'selected':'' ?>>Kies beleid</option><option value="project" <?= $row['mode']==='project'?'selected':'' ?>>Projectgestuurd</option><option value="min_max" <?= $row['mode']==='min_max'?'selected':'' ?>>Minimum / maximum</option></select></label>
<div class="stock-grid"><label>Minimum (<?= $h($row['unit']) ?>)<input name="min" inputmode="decimal" required value="<?= $fmt($row['min_milli']??0) ?>"></label>
<label>Maximum (<?= $h($row['unit']) ?>)<input name="max" inputmode="decimal" required value="<?= $fmt($row['max_milli']??0) ?>"></label></div>
<p class="stock-muted">Projectgestuurd: minimum en maximum beide nul. Verpakking en prijs blijven bij de bestaande materiaal- en leveranciersbron.</p>
<label>Reden<input name="reason" maxlength="500" required></label><button>Beleid opslaan</button></form>
<?php else:?>
<div class="stock-grid"><div><h3>Fysiek</h3><p><?= $fmt($row['physical_milli']) ?></p></div><div><h3>Gereserveerd</h3><p><?= $fmt($row['reserved_milli']) ?></p></div><div><h3>Quarantaine</h3><p><?= $fmt($row['quarantined_milli']) ?></p></div><div><h3>Vrij beschikbaar</h3><p><?= $fmt($row['available_milli']) ?></p></div></div>
<?php if($canCount&&$row['reconciled']):?>
<h3>Fysieke telling registreren</h3>
<?= $form('count').$hidden('position',$row['id']).$hidden('revision',$row['revision']).$hidden('request_key',bin2hex(random_bytes(32))) ?>
<label>Getelde hoeveelheid (<?= $h($row['unit']) ?>)<input name="quantity" inputmode="decimal" required placeholder="Werkelijk geteld"></label>
<label>Reden / telreferentie<input name="reason" maxlength="500" required></label><button>Telling opslaan</button></form>
<p class="stock-muted">Een telling is geen uitgifte of ontvangst. Een telling onder bestaande reserveringen wordt geweigerd.</p>
<?php endif;?>
<h3>Laatste voorraadmutaties</h3><div class="stock-table"><table><thead><tr><th>Datum</th><th>Handeling</th><th>Fysiek voor</th><th>Fysiek na</th><th>Gereserveerd na</th><th>Quarantaine na</th><th>Telreferentie</th></tr></thead><tbody>
<?php foreach($history as $e):?><tr><td><?= $h($e['created_at']) ?></td><td><?= $h($events[$e['event_type']]??'Mutatie') ?></td><td><?= $fmt($e['physical_before']) ?></td><td><?= $fmt($e['physical_after']) ?></td><td><?= $fmt($e['reserved_after']) ?></td><td><?= $fmt($e['quarantined_after']) ?></td><td><?= $h($e['reason']) ?></td></tr><?php endforeach;?></tbody></table></div>
<?php if($history===[]):?><p>Nog geen mutaties.</p><?php endif;?>
<?php endif;?>
</section>
<?php if($lotNotice!==''):?><section class="stock-panel"><h2>Partijregistratie</h2><p role="status"><?= $h($lotNotice) ?></p></section><?php endif;?>
<?php if($lotData!==null):$lotPolicy=$lotData['policy'];$lotStates=['NO_EVIDENCE'=>'Label niet vastgelegd','QUARANTINE'=>'Quarantaine','UNKNOWN'=>'Nog te beoordelen','EXPIRED'=>'Houdbaarheid verstreken','POLICY_REVIEW'=>'Beleid / label opnieuw beoordelen','LABEL_VERIFIED'=>'Label gecontroleerd'];?>
<section class="stock-panel" id="lots"><h2>Partijregistratie en houdbaarheid</h2>
<p><strong>Uitgiftemethode:</strong> <?= $h($lotPolicy['method']??'Nog niet ingesteld') ?><?php if($lotPolicy!==null):?> · revisie <?= $h($lotPolicy['revision']) ?><?php endif;?></p>
<p class="stock-muted">FIFO: oudste ontvangst eerst voor gecontroleerd niet-houdbaarheidsgevoelig materiaal. FEFO: vroegste vervaldatum eerst bij houdbaarheidsdatum. Dit artikelbeleid geldt voor alle locaties van dezelfde artikelidentiteit. Partijgegevens wijzigen geen fysieke of gereserveerde voorraad. Partijgestuurde uitgifte is nog niet actief.</p>
<?php if($lotManage):?>
<?= $form('lot_policy').$hidden('position',$row['id']).$hidden('lot_revision',$lotPolicy['revision']??0) ?>
<label>Gecontroleerde uitgiftemethode<select name="method" required><option value="">Selecteer methode</option><option value="FIFO" <?= ($lotPolicy['method']??'')==='FIFO'?'selected':'' ?>>FIFO · geen houdbaarheidsdatum van toepassing</option><option value="FEFO" <?= ($lotPolicy['method']??'')==='FEFO'?'selected':'' ?>>FEFO · houdbaarheidsdatum vereist</option></select></label>
<label>Reden / bron van artikelbeleid<input name="reason" maxlength="500" required></label><button>Uitgiftebeleid opslaan</button></form>
<?php if($lotPolicy!==null):?><p class="stock-muted">Laatste wijziging: <?= $h($lotPolicy['created_at'].' · operator '.$lotPolicy['actor_id'].' · '.$lotPolicy['reason']) ?></p><?php endif;?>
<?php endif;?>
<h3>Bestaande magazijnontvangsten met gereserveerd restant</h3>
<p>Dit is alleen de ontvangstgebonden voorraad. Vrijgegeven, retour gekomen en algemene getelde voorraad hebben nog geen volledige partijherkomst. Een onbekend of verlopen label is geen vrijgavebewijs; de bestaande totale voorraadstand is niet hetzelfde als bruikbaar partijsaldo.</p>
<?php if($lotData['receipts']===[]):?><p>Geen magazijnontvangsten met gereserveerd restant gevonden.</p><?php else:?>
<div class="stock-table"><table><thead><tr><th>Ontvangst</th><th>Partijlabel</th><th>Ontvangen</th><th>Gereserveerd restant</th><th>Houdbaar tot</th><th>Labelstatus</th><?php if($lotManage):?><th>Beheer</th><?php endif;?></tr></thead><tbody>
<?php foreach($lotData['receipts']as$lot):?><tr><td>#<?= $h($lot['receipt_id']) ?><small><?= $h($lot['received_at']) ?></small></td>
<td><?= $h($lot['lot_code']!==''?$lot['lot_code']:'Onbekend') ?></td><td><?= $fmt($lot['received_milli']) ?> <?= $h($row['unit']) ?></td><td><?= $fmt($lot['held_milli']) ?> <?= $h($row['unit']) ?></td>
<td><?= $h($lot['expires_on']??($lot['expiry_kind']==='not_applicable'?'Niet van toepassing':'Onbekend')) ?></td><td><?= $h($lotStates[$lot['label_state']]??'Controle vereist') ?></td>
<?php if($lotManage):?><td><a href="<?= $h($url($path,['position'=>$row['id'],'lot_page'=>$lotPage,'lot_receipt'=>$lot['receipt_id']])) ?>#lot-evidence">Vastleggen / beoordelen</a></td><?php endif;?></tr><?php endforeach;?>
</tbody></table></div>
<?php endif;?>
<nav aria-label="Ontvangstpartijen paginering"><?php if($lotPage>0):?><a href="<?= $h($url($path,['position'=>$row['id'],'lot_page'=>$lotPage-1])) ?>#lots">Vorige</a> <?php endif;?><?php if($lotData['more']):?><a href="<?= $h($url($path,['position'=>$row['id'],'lot_page'=>$lotPage+1])) ?>#lots">Volgende</a><?php endif;?></nav>
<?php if($lotManage&&$lotSelection!==null):?>
<section id="lot-evidence"><h3>Partijbewijs ontvangst #<?= $h($lotSelection['receipt_id']) ?></h3>
<p>Registreer één gecontroleerd fysiek partijlabel voor de volledige oorspronkelijke ontvangst. Bij gemengde of onbekende partijen: niet als bruikbaar bevestigen. Er wordt geen aantal bijgeschreven of afgeboekt.</p>
<?= $form('lot_evidence').$hidden('position',$row['id']).$hidden('receipt',$lotSelection['receipt_id']).$hidden('lot_revision',$lotSelection['revision']) ?>
<label><input type="checkbox" name="single_lot" value="1" <?= $lotSelection['single_lot']===1?'checked':'' ?>> Ik heb vastgesteld dat de volledige ontvangst één fysieke partij betreft.</label>
<label>Partijnummer / lotcode<input name="lot_code" maxlength="120" value="<?= $h($lotSelection['lot_code']) ?>"></label>
<div class="stock-grid"><label>Houdbaarheidsclassificatie<select name="expiry_kind"><?php foreach(['unknown'=>'Onbekend','not_applicable'=>'Niet van toepassing','dated'=>'Datum op label']as$key=>$label):?><option value="<?= $h($key) ?>" <?= $lotSelection['expiry_kind']===$key?'selected':'' ?>><?= $h($label) ?></option><?php endforeach;?></select></label>
<label>Houdbaar tot<input type="date" name="expires_on" value="<?= $h($lotSelection['expires_on']??'') ?>"></label></div>
<label>Kwaliteitsstatus<select name="quality_state"><?php foreach(['unknown'=>'Nog te beoordelen','quarantine'=>'Quarantaine','verified_usable'=>'Label en bruikbaarheid gecontroleerd']as$key=>$label):?><option value="<?= $h($key) ?>" <?= $lotSelection['quality_state']===$key?'selected':'' ?>><?= $h($label) ?></option><?php endforeach;?></select></label>
<label>Bewijsreferentie (etiket / pakbon / inspectie)<input name="evidence_ref" maxlength="500" value="<?= $h($lotSelection['evidence_ref']) ?>" required></label>
<label>Reden / beoordeling<input name="reason" maxlength="500" required></label><button>Partijbewijs opslaan</button></form>
<?php if($lotSelection['revision']>0):?><p class="stock-muted">Revisie <?= $h($lotSelection['revision']) ?> · <?= $h($lotSelection['created_at'].' · operator '.$lotSelection['actor_id'].' · '.$lotSelection['reason']) ?></p><?php endif;?>
</section><?php endif;?>
</section>
<?php endif;?>
<?php endif;?>
<?php if($settings):?>
<section class="stock-panel"><h2>Voorraadrechten</h2><p>Expliciete bedrijfsbrede voorraadrechten per actief account. Sitebeheer geeft niet automatisch tel- of projectrechten. Overige modulerechten blijven ongewijzigd.</p>
<?php foreach($operators as $o):?>
<?= $form('permissions').$hidden('target',$o['id']).$hidden('expected_read',(int)$o['can_read']).$hidden('expected_count',(int)$o['can_count']) ?>
<div class="stock-rights"><strong><?= $h($o['username']) ?></strong>
<label><input type="checkbox" name="read" value="1" <?= (int)$o['can_read']===1?'checked':'' ?>> Lezen</label>
<label><input type="checkbox" name="count" value="1" <?= (int)$o['can_count']===1?'checked':'' ?>> Tellen</label>
<label>Reden<input name="reason" required maxlength="500"></label><button>Rechten opslaan</button></div></form>
<?php endforeach;?>
</section>
<?php endif;?>
<?php endif; ?>
</main></body></html>
