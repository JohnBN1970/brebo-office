<?php
declare(strict_types=1);

use Brebo\Office\Approval\OfficeInnovationIdea;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;

header('Cache-Control: no-store, private');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
$src=dirname(__DIR__).'/src';
require_once $src.'/Intake/OfficeMount.php';
if (!OfficeMount::isTest()||($_SERVER['HTTP_HOST']??'')!=='office-test.brebobv.nl'
    ||($_SERVER['HTTPS']??'')!=='on'||getenv('OFFICE_VPS_TEST_ROUTER_ENABLED')!=='enabled'
    ||getenv('OFFICE_CRM_SESSION_MODE')!=='enabled'
    ||getenv('OFFICE_TEST_INNOVATION_IDEAS_ENABLED')!=='enabled') {
    http_response_code(404);exit;
}
foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
    require_once $src.'/Intake/'.$file;
}
require_once $src.'/Approval/OfficeTestSiteAdministratorAccess.php';
require_once $src.'/Approval/OfficeDevelopmentRequest.php';
require_once $src.'/Approval/OfficeInnovationIdea.php';
require_once $src.'/Approval/OfficeInnovationIdeaRepository.php';
try {
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',
        getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') {
        http_response_code(503);exit('Testomgeving niet bevestigd.');
    }
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(
        new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if ($operator===null) {header('Location: /office-test/inloggen',true,302);exit;}
    $admin=(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($operator->operatorId,true);
} catch (Throwable $e) {http_response_code(503);exit('Ideeënbus tijdelijk niet beschikbaar.');}

$draft=[];$formError=null;$duplicateMatches=[];$notice=null;
if ($method==='POST') {
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    $action=$_POST['form_action']??'';
    try {
        if ($action==='submit') {
            $payload=OfficeInnovationIdea::submitPayload($_POST,$operator->operatorId,$operator->sessionId,$origin);
            $receipt=(new OfficeInnovationIdeaRepository($db))->create($operator->operatorId,$payload);
            if (($receipt['id']??null)!==$payload['idea_uuid']) throw new RuntimeException('Geen ontvangstbevestiging.');
            if (($receipt['duplicate']??false)===true) {
                if (!is_array($receipt['matches']??null)||count($receipt['matches'])<1||count($receipt['matches'])>5) {
                    throw new RuntimeException('Geen geldige duplicaatcontrole.');
                }
                $duplicateMatches=$receipt['matches'];
                $draft=$_POST;
                http_response_code(409);
            } else {
                if (($receipt['status']??null)!=='new') throw new RuntimeException('Registratie niet bevestigd.');
                header('Location: /office-test/ideeenbus?saved='.$payload['idea_uuid'],true,303);exit;
            }
        } elseif ($action==='transition') {
            $payload=OfficeInnovationIdea::transitionPayload($_POST,$operator->operatorId,$operator->sessionId,$origin,$admin);
            $receipt=(new OfficeInnovationIdeaRepository($db))->transition($operator->operatorId,$payload);
            if (($receipt['idea_id']??null)!==$payload['idea_uuid']
                ||($receipt['status']??null)!==$payload['status']) throw new RuntimeException('Besluit niet bevestigd.');
            header('Location: /office-test/ideeenbus?updated='.$payload['idea_uuid'],true,303);exit;
        } else {
            throw new InvalidArgumentException('Ongeldige actie.');
        }
    } catch (InvalidArgumentException $e) {
        http_response_code($action==='transition'&&!$admin?403:422);
        $formError=$e->getMessage();
        if ($action==='submit') $draft=$_POST;
    } catch (Throwable $e) {
        http_response_code(503);
        $formError='Opslag of wijziging is niet bevestigd. Controleer eerst het overzicht voordat je opnieuw probeert.';
        if ($action==='submit') $draft=$_POST;
    }
}
try {
    $result=(new OfficeInnovationIdeaRepository($db))->listForOperator($operator->operatorId);
    $admin=(bool)($result['admin']??false);
    if (!is_array($result['ideas']??null)) throw new RuntimeException('Geen ideeenoverzicht.');
    $ideas=$result['ideas'];
} catch (Throwable $e) {http_response_code(503);exit('Het afgeschermde ideeënregister is niet bereikbaar. Er is niets gewijzigd.');}

$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$states=OfficeInnovationIdea::STATES;
$categories=OfficeInnovationIdea::CATEGORIES;
$priorities=OfficeInnovationIdea::PRIORITIES;
$grouped=[];foreach($states as $key=>$label)$grouped[$key]=[];
foreach($ideas as $idea){if(isset($grouped[$idea['status']??'']))$grouped[$idea['status']][]=$idea;}
$id=bin2hex(random_bytes(16));$csrf=OfficeInnovationIdea::csrf($operator->sessionId,$id);
$counts=[];foreach($grouped as $key=>$rows)$counts[$key]=count($rows);
?>
<!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Ideeënbus · CompanyControl</title>
<style>
:root{color-scheme:light dark}body{margin:0;font:14px/1.5 system-ui,sans-serif;color:CanvasText;background:Canvas}
.idea-wrap{max-width:1440px;margin:0 auto;padding:20px}.idea-hero,.idea-panel,.idea-card{border:1px solid GrayText;border-radius:12px;background:Canvas;padding:18px;margin:0 0 16px}
.idea-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;border-left:5px solid #27855b}
.idea-kicker{font-size:.75rem;letter-spacing:.1em;font-weight:750}.idea-muted{opacity:.75}.idea-actions{display:flex;gap:10px;flex-wrap:wrap}
.idea-button{display:inline-block;padding:9px 13px;border:1px solid GrayText;border-radius:8px;color:LinkText;background:Canvas;font:inherit;font-weight:650;text-decoration:none;cursor:pointer}
.idea-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px}
.idea-field{display:block;margin:12px 0}.idea-field label{display:block;font-weight:650;margin-bottom:5px}
.idea-field input,.idea-field textarea,.idea-field select{box-sizing:border-box;width:100%;padding:10px;border:1px solid GrayText;border-radius:7px;background:Canvas;color:CanvasText;font:inherit}
.idea-field textarea{min-height:90px}.idea-board{display:grid;grid-template-columns:repeat(8,minmax(230px,1fr));gap:12px;overflow-x:auto;padding-bottom:8px}
.idea-column{min-width:230px;border:1px solid GrayText;border-radius:10px;padding:10px;background:color-mix(in srgb,Canvas 94%,GrayText 6%)}
.idea-column h2{font-size:.95rem;margin:4px 0 12px}.idea-count{display:inline-block;border:1px solid GrayText;border-radius:20px;padding:1px 8px;margin-left:5px;font-size:.8rem}
.idea-card{padding:13px;margin:0 0 10px}.idea-card h3{margin:5px 0 8px;font-size:1rem}.idea-card p{overflow-wrap:anywhere}
.idea-card details{margin:8px 0}.idea-card summary{cursor:pointer;font-weight:650}
.idea-card pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;margin:6px 0}
.idea-history{border-top:1px solid GrayText;margin-top:10px;padding-top:8px}.idea-history li{margin:6px 0}
.idea-alert{padding:12px;border:1px solid #b7791f;border-radius:8px;margin:12px 0}.idea-empty{padding:14px;border:1px dashed GrayText;border-radius:8px}
.idea-kpis{display:flex;gap:18px;flex-wrap:wrap}.idea-kpis strong{display:block;font-size:1.35rem}
@media(max-width:700px){.idea-wrap{padding:12px}.idea-board{grid-template-columns:repeat(8,minmax(230px,1fr))}}
</style></head>
<body><main class="idea-wrap">
<section class="idea-hero"><div><span class="idea-kicker">COMPANYCONTROL · INNOVATIE</span><h1>Ideeënbus</h1>
<p>Leg een idee of bedrijfsverbetering vast. Eerst onderzoeken en onderbouwen; pas na een gemotiveerd besluit wordt het een innovatieproject.</p>
<p class="idea-muted">Ideeën zijn intern en standaard vertrouwelijk. Geen automatische ontwikkeling, externe verzending of investering.</p></div>
<div class="idea-actions"><a class="idea-button" href="/office-test/instellingen/ontwikkelen">Ontwikkelcentrum</a><a class="idea-button" href="/office-test/">CompanyControl</a></div></section>

<section class="idea-panel"><h2>Nieuw idee indienen</h2>
<p class="idea-muted">Beschrijf het probleem en de mogelijke oplossing in gewone taal. Een technische uitwerking is niet nodig. Deel geen wachtwoorden of gevoelige persoonsgegevens.</p>
<?php if($formError!==null): ?><div class="idea-alert" role="alert"><?= $h($formError) ?></div><?php endif; ?>
<?php if($duplicateMatches!==[]): ?><div class="idea-alert" role="alert"><strong>Vergelijkbaar idee gevonden.</strong> Er is nog niets opgeslagen.
<?php foreach($duplicateMatches as $match): ?><p><?= $h($match['title']) ?> · <?= $h($states[$match['status']]??'Onbekend') ?></p><?php endforeach; ?>
<label><input type="checkbox" form="idea-submit" name="allow_duplicate" value="yes"> Toch als afzonderlijk idee registreren.</label></div><?php endif; ?>
<form id="idea-submit" method="post" action="/office-test/ideeenbus">
<input type="hidden" name="form_action" value="submit"><input type="hidden" name="request_id" value="<?= $h($id) ?>"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<div class="idea-grid">
<div class="idea-field"><label for="category">Categorie</label><select id="category" name="category"><?php foreach($categories as $key=>$label): ?><option value="<?= $h($key) ?>"<?= ($draft['category']??'')===$key?' selected':'' ?>><?= $h($label) ?></option><?php endforeach; ?></select></div>
<div class="idea-field"><label for="title">Korte titel</label><input id="title" name="title" required minlength="3" maxlength="160" value="<?= $h($draft['title']??'') ?>" placeholder="Bijvoorbeeld: circulair stelkozijn"></div>
</div>
<div class="idea-field"><label for="problem">Welk probleem of welke kans zie je?</label><textarea id="problem" name="problem" required minlength="10" maxlength="4000"><?= $h($draft['problem']??'') ?></textarea></div>
<div class="idea-field"><label for="proposal">Wat is je idee of mogelijke oplossing?</label><textarea id="proposal" name="proposal" required minlength="10" maxlength="4000"><?= $h($draft['proposal']??'') ?></textarea></div>
<div class="idea-field"><label for="benefit">Wat kan het opleveren? (optioneel)</label><textarea id="benefit" name="benefit" maxlength="2000"><?= $h($draft['benefit']??'') ?></textarea></div>
<button class="idea-button" type="submit">Idee intern registreren</button>
</form></section>

<?php if($admin): ?>
<section class="idea-panel"><h2>Innovatieboard</h2><p class="idea-muted">Alle ideeën · alleen bevoegde sitebeheerders kunnen beoordelen en de status wijzigen. Een goedgekeurd idee is nog geen opdracht of investeringsakkoord.</p>
<div class="idea-kpis"><?php foreach($states as $key=>$label): ?><div><small><?= $h($label) ?></small><strong><?= $h($counts[$key]??0) ?></strong></div><?php endforeach; ?></div></section>
<div class="idea-board">
<?php foreach($states as $state=>$label): ?><section class="idea-column"><h2><?= $h($label) ?><span class="idea-count"><?= $h($counts[$state]??0) ?></span></h2>
<?php if(($grouped[$state]??[])===[]): ?><p class="idea-muted">Nog geen ideeën.</p><?php endif; ?>
<?php foreach($grouped[$state]??[] as $idea): ?><article class="idea-card">
<p class="idea-muted"><?= $h($categories[$idea['category']]??'Overig') ?> · <?= $h($priorities[$idea['priority']]??'Normaal') ?> · <?= $h($idea['created']??'') ?></p>
<h3><?= $h($idea['title']) ?></h3>
<p><?= $h($idea['problem']) ?></p>
<details><summary>Oplossing en opbrengst</summary><p><?= $h($idea['proposal']) ?></p><?php if(($idea['benefit']??'')!==''): ?><p><strong>Beoogde opbrengst:</strong> <?= $h($idea['benefit']) ?></p><?php endif; ?></details>
<?php if(($idea['assessment']??'')!==''): ?><details><summary>Haalbaarheidsbeoordeling</summary><pre><?= $h($idea['assessment']) ?></pre><?php if(($idea['decision_reason']??'')!==''): ?><p><strong>Besluitreden:</strong> <?= $h($idea['decision_reason']) ?></p><?php endif; ?></details><?php endif; ?>
<details class="idea-history"><summary>Besluitgeschiedenis</summary><ul><?php foreach($idea['events']??[] as $event): ?><li><?= $h($event['created']??'') ?> · <?= $h($states[$event['to_status']]??$event['to_status']) ?><?php if(($event['reason']??'')!==''): ?> · <?= $h($event['reason']) ?><?php endif; ?></li><?php endforeach; ?></ul></details>
<form method="post" action="/office-test/ideeenbus">
<?php $eventId=bin2hex(random_bytes(16)); ?>
<input type="hidden" name="form_action" value="transition"><input type="hidden" name="idea_id" value="<?= $h($idea['id']) ?>">
<input type="hidden" name="event_id" value="<?= $h($eventId) ?>"><input type="hidden" name="csrf" value="<?= $h(OfficeInnovationIdea::csrf($operator->sessionId,$eventId)) ?>">
<input type="hidden" name="expected_revision" value="<?= $h($idea['revision']) ?>">
<div class="idea-field"><label>Status</label><select name="status"><?php foreach($states as $key=>$text): ?><option value="<?= $h($key) ?>"<?= $key===$state?' selected':'' ?>><?= $h($text) ?></option><?php endforeach; ?></select></div>
<div class="idea-field"><label>Prioriteit</label><select name="priority"><?php foreach($priorities as $key=>$text): ?><option value="<?= $h($key) ?>"<?= $key===($idea['priority']??'normal')?' selected':'' ?>><?= $h($text) ?></option><?php endforeach; ?></select></div>
<div class="idea-field"><label>Haalbaarheidsnotitie</label><textarea name="assessment" maxlength="4000"><?= $h($idea['assessment']??'') ?></textarea></div>
<div class="idea-field"><label>Besluitreden (verplicht bij besluit/goedkeuren/uitstellen/afwijzen)</label><textarea name="reason" maxlength="2000"></textarea></div>
<button class="idea-button" type="submit">Beoordeling opslaan</button>
</form></article><?php endforeach; ?></section><?php endforeach; ?></div>
<?php else: ?>
<section class="idea-panel"><h2>Mijn ideeën</h2><p class="idea-muted">Alleen jouw eigen inzendingen zijn zichtbaar. De directiebeoordeling en eventuele vervolgstappen worden hier bijgewerkt zodra die zijn vastgelegd.</p>
<?php if($ideas===[]): ?><p class="idea-empty">Je hebt nog geen ideeën ingediend.</p><?php endif; ?>
<?php foreach($ideas as $idea): ?><article class="idea-card"><p class="idea-muted"><?= $h($categories[$idea['category']]??'Overig') ?> · <?= $h($idea['created']??'') ?></p><h3><?= $h($idea['title']) ?></h3><p><strong>Status:</strong> <?= $h($states[$idea['status']]??'Onbekend') ?></p><details><summary>Details en beoordeling</summary><p><?= $h($idea['problem']) ?></p><p><?= $h($idea['proposal']) ?></p><?php if(($idea['benefit']??'')!==''): ?><p><strong>Beoogde opbrengst:</strong> <?= $h($idea['benefit']) ?></p><?php endif; ?><?php if(($idea['assessment']??'')!==''): ?><p><strong>Beoordeling:</strong> <?= $h($idea['assessment']) ?></p><?php endif; ?><?php if(($idea['decision_reason']??'')!==''): ?><p><strong>Besluitreden:</strong> <?= $h($idea['decision_reason']) ?></p><?php endif; ?></details></article><?php endforeach; ?>
</section>
<?php endif; ?>
<section class="idea-panel"><strong>Volgende ontwikkelfase</strong><p>AI-haalbaarheidsonderzoek, bronverificatie, subsidieonderzoek, businesscase, documentbijlagen en koppeling aan een goedgekeurd innovatieproject worden afzonderlijk ontwikkeld. Er wordt nu nog geen AI-beoordeling of GO-besluit gesimuleerd.</p></section>
</main></body></html>
