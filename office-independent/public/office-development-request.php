<?php
declare(strict_types=1);

use Brebo\Office\Approval\OfficeDevelopmentRequest;
use Brebo\Office\Approval\OfficeDevelopmentContext;
use Brebo\Office\Approval\OfficeSandboxOverview;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;

header('Cache-Control: no-store, private');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
// Same-origin forms must retain a real Origin header; the parent iframe uses
// referrerpolicy=no-referrer so no business page URL is sent when it opens.
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
$src=dirname(__DIR__).'/src';
require_once $src.'/Intake/OfficeMount.php';
if (!OfficeMount::isTest()||($_SERVER['HTTP_HOST']??'')!=='office-test.brebobv.nl'
    ||($_SERVER['HTTPS']??'')!=='on'||getenv('OFFICE_VPS_TEST_ROUTER_ENABLED')!=='enabled'
    ||getenv('OFFICE_CRM_SESSION_MODE')!=='enabled'||getenv('OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED')!=='enabled') {
    http_response_code(404);exit;
}
foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once $src.'/Intake/'.$file;
foreach (['OfficeTestSiteAdministratorAccess.php','OfficeSandboxOverview.php','OfficeDevelopmentRequest.php'] as $file) require_once $src.'/Approval/'.$file;
try {
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') {http_response_code(503);exit('Testomgeving niet bevestigd.');}
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if ($operator===null) {
        if (isset($_GET['pane'])) {http_response_code(401);exit('Meld opnieuw aan in CompanyControl.');}
        header('Location: /office-test/inloggen',true,302);exit;
    }
    if (!(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($operator->operatorId,true)) {http_response_code(403);exit('Alleen toegankelijk voor sitebeheer.');}
} catch (Throwable $e) {http_response_code(503);exit('Ontwikkelcentrum tijdelijk niet beschikbaar.');}
$release=OfficeSandboxOverview::release(dirname(__DIR__));
if ($release===null) {http_response_code(503);exit('Actuele sandboxversie niet bevestigd. Vernieuw de pagina.');}
$path=OfficeDevelopmentContext::PATH;
$page='';
$panel=isset($_GET['pane']);
if ($panel) {
    $candidate=$_GET['page']??null;$proof=$_GET['context']??null;
    if (($_GET['pane']??null)!=='1'||!is_string($candidate)||!is_string($proof)
        ||!OfficeDevelopmentContext::verify($candidate,$proof,$release,$operator->sessionId)) {
        http_response_code(409);exit('Paginacontext verlopen of ongeldig. Open de zijbalk opnieuw vanuit de actuele pagina.');
    }
    $page=$candidate;
    $path=OfficeDevelopmentContext::panelUrl($page,$release,$operator->sessionId);
    // Only the verified panel representation is embeddable by the same origin.
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; base-uri 'none'; frame-ancestors 'self'; frame-src https://office-test.brebobv.nl/office-test/instellingen/ontwikkelen/opdracht; form-action 'self'");
}
$statusOnly=$panel&&($_GET['status']??null)==='1';
if ($statusOnly&&$method!=='GET') {header('Allow: GET');http_response_code(405);exit;}
$formError=null;$matches=[];$draft=[];$id=null;
if ($method==='POST') {
    // Reject invalid authorization first; only authenticated input may be rendered back.
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    $postedId=$_POST['request_id']??null;$postedCsrf=$_POST['csrf']??null;
    try {
        if ($origin!=='https://office-test.brebobv.nl'||!is_string($postedId)||!is_string($postedCsrf)
            ||!hash_equals(OfficeDevelopmentRequest::csrf($operator->sessionId,$postedId),$postedCsrf)) {
            throw new InvalidArgumentException('Ongeldige aanvraag. Vernieuw het formulier.');
        }
    } catch (InvalidArgumentException $e) {http_response_code(400);exit('Ongeldige aanvraag. Vernieuw het formulier.');}
    if (($_POST['release']??null)!==$release||OfficeSandboxOverview::release(dirname(__DIR__))!==$release) {
        http_response_code(409);exit('De sandboxversie is gewijzigd. Open een nieuw formulier.');
    }
    $id=$postedId;
    foreach (['title'=>160,'description'=>6000,'module'=>100,'kind'=>30,'delivery'=>30] as $field=>$limit) {
        $value=$_POST[$field]??null;
        if (is_string($value)) $draft[$field]=substr($value,0,$limit);
    }
    try {
        $payload=OfficeDevelopmentRequest::payload($_POST,$operator->operatorId,$operator->sessionId,$release,$origin,$page);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $formError=$e->getMessage();
    }
    if ($formError===null) {
        try {
            $receipt=OfficeDevelopmentRequest::call($payload);
            if (($receipt['id']??null)!==$payload['id']) throw new RuntimeException('Geen bevestiging.');
            if (($receipt['duplicate']??false)===true) {
                if (!is_array($receipt['matches']??null)||count($receipt['matches'])<1||count($receipt['matches'])>5) throw new RuntimeException('Geen bevestiging.');
                foreach ($receipt['matches'] as $match) {
                    if (!is_array($match)||!is_string($match['title']??null)||!is_string($match['state']??null)) throw new RuntimeException('Geen bevestiging.');
                }
                $matches=$receipt['matches'];
                http_response_code(409);
            } else {
                if (!in_array($receipt['state']??null,['local','queued','sending','submitted','blocked','uncertain'],true)) throw new RuntimeException('Geen bevestiging.');
                header('Location: '.$path.($panel?'&':'?').'saved='.$payload['id'],true,303);exit;
            }
        } catch (Throwable $e) {
            http_response_code(503);
            echo 'Opslag is niet bevestigd. Open eerst <a href="'.htmlspecialchars($path,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">het opdrachtenoverzicht</a> om te controleren of de opdracht al is ontvangen. Verstuur niet zomaar opnieuw.';
            exit;
        }
    }
}
try {
    $list=['action'=>'list','actor'=>$operator->operatorId];
    if ($panel) $list['page_key']=$page;
    $result=OfficeDevelopmentRequest::call($list);
    if (!is_array($result['requests']??null)) throw new RuntimeException('Geen overzicht.');
    $requests=$result['requests'];
} catch (Throwable $e) {http_response_code(503);exit('De afgeschermde ontwikkelservice is nog niet bereikbaar. Er is niets verzonden.');}
$id=$id??bin2hex(random_bytes(16));
$csrf=OfficeDevelopmentRequest::csrf($operator->sessionId,$id);
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$states=['local'=>'Intern geregistreerd','queued'=>'Wacht op overdracht','sending'=>'Overdracht gestart, bevestiging vereist','submitted'=>'Ontvangen door ontwikkelteam','blocked'=>'Overdracht geblokkeerd','uncertain'=>'Ontvangst onzeker, niet opnieuw verzenden'];
$trackerStates=[
    'open'=>'Open bij het ontwikkelteam',
    'closed_completed'=>'Afgesloten bij het ontwikkelteam',
    'closed_not_planned'=>'Niet ingepland / afgesloten bij het ontwikkelteam',
    'closed_unknown'=>'Afgesloten, reden niet bevestigd',
    'unverified'=>'Actuele ontwikkelstatus niet bevestigd',
];
$trackerStamp=static function(mixed $value):?int {
    if (!is_string($value)||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\+00:00\z/D',$value)) return null;
    $parsed=strtotime($value);
    return $parsed===false||$parsed>time()?null:$parsed;
};
$statusUrl=$panel?$path.'&status=1':null;
$reasons=['public-not-authorized'=>'Openbare overdracht is niet toegestaan.','destination-not-confirmed'=>'Bestemming niet bevestigd.','visibility-not-confirmed'=>'Zichtbaarheid niet bevestigd.','external-receipt-not-confirmed'=>'Ontvangst bij het ontwikkelteam niet bevestigd.'];
?>
<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ontwikkelopdracht · CompanyControl Sandbox</title>
<style>
.request-center{max-width:980px;margin:auto}.request-card{padding:20px;margin-bottom:16px;border:1px solid var(--office-line,#dce4ed);border-radius:12px;background:var(--office-surface,#fff)}.request-card h1,.request-card h2{margin-top:0}.request-card label{display:block;font-weight:650;margin:14px 0 5px}.request-card input[type=text],.request-card textarea,.request-card select{box-sizing:border-box;width:100%;padding:10px;border:1px solid #8794a2;border-radius:6px;font:inherit;color:inherit;background:var(--office-surface,#fff)}.request-card textarea{min-height:145px}.request-card fieldset{margin:18px 0;padding:14px;border:1px solid var(--office-line,#dce4ed);border-radius:8px}.request-card fieldset label{font-weight:500;line-height:1.55}.request-card button{padding:12px 18px;font:inherit;font-weight:700;cursor:pointer}.request-card article{padding:14px 0;border-top:1px solid var(--office-line,#dce4ed)}.request-card article h3{margin:5px 0}.request-muted{color:var(--office-muted,#54677e)}.request-card p{line-height:1.5}.request-card pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}.request-kicker{font-size:.77rem;letter-spacing:.1em;font-weight:750}
html{color-scheme:light dark}body{margin:0;font:14px/1.5 system-ui,sans-serif}.request-card{--office-surface:Canvas;--office-line:GrayText;color:CanvasText}.request-card input,.request-card textarea,.request-card select{color:CanvasText;background:Canvas}.request-card button{border:1px solid GrayText;border-radius:8px}.request-card a{color:LinkText}body.request-panel .request-card{padding:14px;border:0;border-bottom:1px solid GrayText;border-radius:0;margin:0}body.request-panel .request-card h1{font-size:20px}body.request-panel .request-card textarea{min-height:110px}
.build-steps{display:flex;flex-wrap:wrap;gap:.45rem;list-style:none;padding:0}
.build-steps li{border:1px solid currentColor;border-radius:.5rem;padding:.3rem .55rem;font-size:.85rem}
.build-steps .completed{border-color:#27855b;color:#27855b;font-weight:650}
.build-steps [aria-current=step]{background:#10594d;color:white;font-weight:700}
.build-steps [aria-current=step]::before{content:"● "}
<?php if ($statusOnly): ?>body{overflow-wrap:anywhere}<?php endif; ?>
</style></head><body<?= $panel?' class="request-panel"':'' ?>><main class="request-center">
<?php if (!$statusOnly): ?><section class="request-card"><span class="request-kicker">COMPANYCONTROL SANDBOX · TESTOMGEVING</span><h1>Nieuwe ontwikkelopdracht</h1>
<p>Beschrijf wat je wilt verbeteren en welk resultaat je verwacht. Gebruik fictieve voorbeelden, geen klantgegevens, wachtwoorden of documenten.</p>
<?php if ($panel): ?><p><strong>Pagina:</strong> <?= $h(OfficeDevelopmentContext::PAGES[$page][1]) ?></p>
<p class="request-muted">Alleen de schermnaam wordt gekoppeld; geen dossier, klantgegevens of ingevulde velden.</p>
<?php else: ?><p><a href="/office-test/instellingen/ontwikkelen">Terug naar Ontwikkelcentrum</a></p><?php endif; ?>
<?php if ($formError!==null): ?><p role="alert"><strong><?= $h($formError) ?></strong> De ingevulde tekst blijft staan. Er is niets opgeslagen.</p><?php endif; ?>
<form method="post" action="<?= $h($path) ?>"<?= $draft!==[]?' data-request-dirty="1"':'' ?>>
<input type="hidden" name="request_id" value="<?= $h($id) ?>"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="release" value="<?= $h($release) ?>">
<?php if ($panel): ?><input type="hidden" name="module" value="<?= $h(OfficeDevelopmentContext::PAGES[$page][0]) ?>">
<?php else: ?><label for="module">Onderdeel</label><select name="module" id="module"><?php foreach (OfficeDevelopmentRequest::MODULES as $module): ?><option<?= ($draft['module']??'')===$module?' selected':'' ?>><?= $h($module) ?></option><?php endforeach; ?></select><?php endif; ?>
<label for="kind">Type opdracht</label><select name="kind" id="kind"><?php foreach (OfficeDevelopmentContext::KINDS as $key=>$label): ?><option value="<?= $h($key) ?>"<?= $key===($draft['kind']??'improvement')?' selected':'' ?>><?= $h($label) ?></option><?php endforeach; ?></select>
<label for="title">Korte titel</label><input id="title" type="text" name="title" required minlength="3" maxlength="160" value="<?= $h($draft['title']??'') ?>" placeholder="Bijvoorbeeld: duidelijker urenoverzicht">
<label for="description">Wat moet er veranderen?</label><textarea id="description" name="description" required minlength="10" maxlength="6000" placeholder="Wat werkt nu niet goed? Hoe moet het straks werken?"><?= $h($draft['description']??'') ?></textarea>
<fieldset><legend>Overdracht</legend>
<label><input type="radio" name="delivery" value="local"<?= ($draft['delivery']??'local')==='local'?' checked':'' ?>> Intern registreren (niets extern versturen)</label>
<label><input type="radio" name="delivery" value="private"<?= ($draft['delivery']??'local')==='private'?' checked':'' ?>> Doorzetten naar ontwikkelteam, uitsluitend via een bevestigde besloten repository</label>
<label><input type="radio" name="delivery" value="public-consent"<?= ($draft['delivery']??'local')==='public-consent'?' checked':'' ?>> Doorzetten naar ontwikkelteam, eventueel openbaar</label>
<label><input type="checkbox" name="public_ack" value="yes"> Deze specifieke tekst mag openbaar worden. Ik heb gecontroleerd dat er geen vertrouwelijke informatie in staat.</label>
<p class="request-muted">Openbare overdracht blijft ook afhankelijk van een aparte beheerinstelling. Een opdracht start geen AI-uitvoering en geeft geen productie vrij.</p></fieldset>
<?php if ($matches!==[]): ?>
<fieldset class="request-duplicates"><legend>Vergelijkbare opdracht gevonden</legend>
<p role="alert">Er is nog niets opgeslagen. Dezelfde titel of omschrijving komt al voor bij jouw opdrachten in dit onderdeel en scherm.</p>
<?php foreach ($matches as $match): ?><p><strong><?= $h($match['title']) ?></strong> · <?= $h($states[$match['state']]??'Onbekend') ?></p><?php endforeach; ?>
<label><input type="checkbox" name="allow_duplicate" value="yes"> Toch een afzonderlijke ontwikkelopdracht registreren.</label>
</fieldset>
<?php endif; ?>
<button type="submit">Ontwikkelopdracht registreren</button>
</form></section>
<?php endif; ?>
<?php if ($panel&&!$statusOnly): ?>
<section class="request-card"><h2>Mijn opdrachten op dit scherm</h2><p class="request-muted">De voortgang wordt afzonderlijk bijgewerkt. Je concept blijft staan.</p>
<p id="office-development-status-message" role="status">Voortgang wordt geladen.</p><iframe id="office-development-status" title="Actuele ontwikkelvoortgang" src="<?= $h($statusUrl) ?>" sandbox="allow-same-origin" referrerpolicy="no-referrer" style="width:100%;height:520px;border:0"></iframe></section>
<?php else: ?>
<section class="request-card" id="development-status-content"><?php if (!$statusOnly): ?><h2>Mijn ontwikkelopdrachten</h2><?php endif; ?><p class="request-muted">De laatste 15 opdrachten. Controleer of je verbetering hier al staat. Overdrachtsstatus is geen bewijs dat een ontwikkeling is gestart of gereed is.</p>
<?php if (!$requests): ?><p>Er zijn nog geen opdrachten geregistreerd.</p><?php endif; ?>
<?php foreach ($requests as $row): ?>
<article id="opdracht-<?= $h($row['id']??'') ?>" data-request-id="<?= $h($row['id']??'') ?>"><p class="request-muted"><?= $h($row['module']??'') ?> · <?= $h(OfficeDevelopmentContext::PAGES[$row['page_key']??''][1]??'Algemeen') ?> · <?= $h(OfficeDevelopmentContext::KINDS[$row['kind']??'']??'Verbetering') ?> · <?= $h($states[$row['state']??'']??'Onbekend') ?></p>
<h3><?= $h($row['title']??'') ?></h3>
<?php if (($row['state']??'')==='submitted'):
    $tracker=$row['tracker_state']??'unverified';
    $observed=$trackerStamp($row['tracker_observed_at']??null);
    $fresh=$observed!==null&&time()-$observed<=1800&&isset($trackerStates[$tracker])&&$tracker!=='unverified';
    $phase=$row['phase']??null;
    $checked=$trackerStamp($row['checked']??null);
    $ci=$fresh&&$checked!==null&&time()-$checked<=1800?($row['ci']??null):null;
    $step=match($phase) {
        'assessed','waiting','release-queued','release-claimed'=>1,
        'running','built'=>2,
        'linked'=>match($ci) {'testing'=>3,'review'=>4,'merged'=>5,'draft'=>2,default=>-1},
        null=>0,
        default=>-1,
    };
    if (!$fresh||($tracker!=='open'&&$ci!=='merged')) $step=-1;
    if ($phase==='running'&&time()-($trackerStamp($row['build_updated']??null)??0)>900) $step=-1;
    $proof=null;
    if ($step===5&&($row['evidence']??null)===$release) {
        try {
            require_once $src.'/Approval/OfficeTestModuleAcceptanceRepository.php';
            require_once $src.'/Approval/OfficeSandboxReleasePreparation.php';
            $catalog=require $src.'/Approval/office-test-module-acceptance-catalog.php';
            $records=(new \Brebo\Office\Approval\OfficeTestModuleAcceptanceRepository($db))->latestForCatalog($catalog,$release);
            $report=\Brebo\Office\Approval\OfficeSandboxReleasePreparation::report($release,$catalog,$records);
            if ($report['gates'][0]['status']==='confirmed'&&OfficeSandboxOverview::release(dirname(__DIR__))===$release) {
                $step=6;
                $proof=$report['evidence_sha256'];
            }
        } catch (Throwable $e) { $step=-1; }
    }
?>
<ol class="build-steps" aria-label="Ontwikkelvoortgang">
<?php foreach (['Ontvangen','Beoordeeld','In ontwikkeling','Wordt getest','Gereed voor beoordeling','Geïntegreerd','Goedgekeurd','Live'] as $index=>$label): ?>
<li<?= $step===$index?' aria-current="step"':($step>$index?' class="completed"':'') ?>><?= $h($label) ?></li>
<?php endforeach; ?>
</ol>
<?php if (in_array($phase,['release-queued','release-claimed'],true)): ?>
<p role="status"><strong><?= $h($phase==='release-queued'?'Vrijgave geregistreerd':'Vrijgave opgehaald') ?></strong> · <?= $h($phase==='release-queued'?'Wacht op de ontwikkelservice; Codex is nog niet gestart.':'Uitvoering nog niet bevestigd; geen automatische herstart.') ?><?= !$fresh?' Extern trackerbewijs nog niet actueel bevestigd.':'' ?></p>
<?php elseif ($step<0): ?><p role="status"><strong>Aandacht vereist</strong> · <?= $h(match(true) {
    $phase==='stopped'=>'Handmatig gestopt',
    $ci==='failed'=>'Controle mislukt of PR gesloten',
    $phase==='attention'=>'Wacht op ontwikkelaar',
    default=>'Controleer het actuele bewijs',
}) ?></p>
<?php elseif (in_array($phase,[null,'waiting','assessed','built'],true)): ?>
<p>Wacht op ontwikkelaar<?= $phase==='built'?' voor overdracht naar de PR':'' ?>.</p>
<?php endif; ?>
<details><summary>Technisch ontwikkelbewijs</summary>
<p>Issue #<?= $h($row['external_id']??'') ?>
<?php if (isset($row['pr'])): ?> · PR #<?= $h($row['pr']) ?> · CI <?= $h($ci??'onbevestigd') ?><?php endif; ?></p>
<?php if (isset($row['head'])): ?><p>Branch feature/cc-<?= $h($row['id']) ?> · Head <code><?= $h($row['head']) ?></code></p><?php endif; ?>
<?php if ($ci==='merged'): ?><p>Merge <?= $h($row['evidence']) ?> · Sandbox <?= $h($release) ?></p><?php endif; ?>
<?php if ($proof): ?><p>Acceptatiebewijs <?= $h($proof) ?></p><?php endif; ?>
</details>
<p><strong><?= $h($fresh?$trackerStates[$tracker]:'Ontwikkelstatus nog niet actueel bevestigd') ?></strong></p>
<?php if ($observed!==null): ?><p class="request-muted">Laatste bevestigde status: <?= $h(gmdate('d-m-Y H:i',$observed)) ?> UTC. <?= $fresh?'':'Opnieuw controleren vereist. ' ?>Afsluiting is geen functionele acceptatie of publicatie.</p><?php endif; ?>
<?php endif; ?>
<details><summary>Omschrijving</summary><pre><?= $h($row['description']??'') ?></pre></details>
<?php if (($row['detail']??'')!==''): ?><p><?= $h($reasons[$row['detail']]??'Controle door beheer nodig.') ?></p><?php endif; ?>
<?php if (is_string($_GET['saved']??null)&&$_GET['saved']===($row['id']??null)): ?><p><strong>Opdracht geregistreerd.</strong></p><?php endif; ?>
<details><summary>Technisch ontvangstbewijs</summary><p>Referentie: <?= $h($row['id']??'') ?> · <?= $h($row['created']??'') ?></p><?php if (isset($row['external_id'])): ?><p>Ontvangstnummer ontwikkelteam: <?= $h($row['external_id']) ?></p><?php endif; ?></details>
</article>
<?php endforeach; ?></section><?php endif; ?></main></body></html>
