<?php
declare(strict_types=1);

use Brebo\Office\Resources\OfficeStockWorkspace as Stock;

require_once dirname(__DIR__).'/src/Resources/OfficeStockWorkspace.php';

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
    $csrf=hash_hmac('sha256','stock:'.$path.':'.$operator->sessionId,$secret);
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
                    case 'permissions':
                        $workspace->setPermissions(Stock::integer($_POST['target']??null,true),$flag($_POST,'read'),$flag($_POST,'count'),
                            $flag($_POST,'expected_read'),$flag($_POST,'expected_count'),$val($_POST,'reason'));$position=null;break;
                    default:http_response_code(403);exit('Operationele acties horen onder Resources.');
                }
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
    $result=$workspace->positions($settings,$search,$page);
    $detail=$position===null?[]:$workspace->positions($settings,'',0,$position)['rows'];
    if($position!==null&&count($detail)!==1){http_response_code(404);exit('Voorraadpositie niet gevonden.');}
    $row=$detail[0]??null;
    $locations=[];$articles=[];$catalogueNotice='';$operators=[];$history=[];
    if($settings){
        $locations=$workspace->locations();$operators=$workspace->operators();
        try{$articles=$workspace->articles($val($_GET,'article_q'));}
        catch(Throwable $e){$catalogueNotice='Artikelkeuze niet beschikbaar: controleer materialen-leesrecht en de geverifieerde artikelbron.';}
    }elseif($row!==null){$history=$workspace->history($position);}
    $canCount=!$settings&&$workspace->canCount();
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
    'issue_receipt'=>'Uitgifte levering','release_receipt'=>'Vrijgave levering','return_receipt'=>'Retour levering'];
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
<div class="stock-table"><table><thead><tr><th>Artikel</th><th>Locatie</th><th>Eenheid</th><th>Fysiek</th><th>Gereserveerd</th><th>Vrij</th><th>Min.</th><th>Max.</th><th>Status</th></tr></thead><tbody>
<?php foreach($result['rows'] as $r):?><tr>
<td><a href="<?= $h($url($path,['position'=>$r['id'],'q'=>$search,'page'=>$page])) ?>"><?= $h($r['article_code']) ?></a><small><?= $h($r['specification']) ?></small></td>
<td><?= $h($r['location_code']) ?></td><td><?= $h($r['unit']) ?></td>
<td><?= $fmt($r['physical_milli']) ?></td><td><?= $fmt($r['reserved_milli']) ?></td><td><?= $fmt($r['available_milli']) ?></td>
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
<div class="stock-grid"><div><h3>Fysiek</h3><p><?= $fmt($row['physical_milli']) ?></p></div><div><h3>Vrij beschikbaar</h3><p><?= $fmt($row['available_milli']) ?></p></div></div>
<?php if($canCount&&$row['reconciled']):?>
<h3>Fysieke telling registreren</h3>
<?= $form('count').$hidden('position',$row['id']).$hidden('revision',$row['revision']).$hidden('request_key',bin2hex(random_bytes(32))) ?>
<label>Getelde hoeveelheid (<?= $h($row['unit']) ?>)<input name="quantity" inputmode="decimal" required placeholder="Werkelijk geteld"></label>
<label>Reden / telreferentie<input name="reason" maxlength="500" required></label><button>Telling opslaan</button></form>
<p class="stock-muted">Een telling is geen uitgifte of ontvangst. Een telling onder bestaande reserveringen wordt geweigerd.</p>
<?php endif;?>
<h3>Laatste voorraadmutaties</h3><div class="stock-table"><table><thead><tr><th>Datum</th><th>Handeling</th><th>Fysiek voor</th><th>Fysiek na</th><th>Gereserveerd na</th><th>Telreferentie</th></tr></thead><tbody>
<?php foreach($history as $e):?><tr><td><?= $h($e['created_at']) ?></td><td><?= $h($events[$e['event_type']]??'Mutatie') ?></td><td><?= $fmt($e['physical_before']) ?></td><td><?= $fmt($e['physical_after']) ?></td><td><?= $fmt($e['reserved_after']) ?></td><td><?= $h($e['reason']) ?></td></tr><?php endforeach;?></tbody></table></div>
<?php if($history===[]):?><p>Nog geen mutaties.</p><?php endif;?>
<?php endif;?>
</section>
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
</main></body></html>
