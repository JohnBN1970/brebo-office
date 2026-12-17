<?php
declare(strict_types=1);

use Brebo\Office\Approval\OfficeInnovationIdea;
use Brebo\Office\Approval\OfficeInnovationIdeaRepository;
use Brebo\Office\Approval\OfficeInnovationFeasibility;
use Brebo\Office\Approval\OfficeInnovationBusinessCase;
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
header("Content-Security-Policy: default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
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
require_once $src.'/Approval/OfficeInnovationIdea.php';
require_once $src.'/Approval/OfficeInnovationIdeaRepository.php';
require_once $src.'/Approval/OfficeInnovationFeasibility.php';
require_once $src.'/Approval/OfficeInnovationBusinessCase.php';
require_once $src.'/Finance/OfficeInvestmentScenarioView.php';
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

$reportView=$_GET['view']??'';
if(!is_string($reportView)||!in_array($reportView,['','feasibility-report','feasibility-pdf','feasibility-word'],true)){
    http_response_code(400);exit('Ongeldige dossierweergave.');
}
if($reportView!==''&&$method!=='GET'){header('Allow: GET');http_response_code(405);exit;}
if($reportView!==''&&!$admin){http_response_code(403);exit('Geen bevoegdheid voor haalbaarheidsrapportage.');}

$requestedPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
$requestedIdea=is_string($_GET['idea']??null)&&preg_match('/^[a-f0-9]{32}$/D',$_GET['idea'])?$_GET['idea']:null;
$draft=[];$formError=null;$duplicateMatches=[];$notice=null;$feasibilityPreview=null;
if ($method==='POST') {
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    $action=$_POST['form_action']??'';
    try {
        if ($action==='feasibility_preview') {
            if(!$admin) throw new InvalidArgumentException('Geen bevoegdheid voor haalbaarheidsonderzoek.');
            $feasibilityPreview=(new OfficeInnovationFeasibility(new OfficeInnovationIdeaRepository($db)))
                ->preview($operator->operatorId,$operator->sessionId,$origin,$_POST);
        } elseif ($action==='businesscase_preview') {
            if(!$admin) throw new InvalidArgumentException('Geen bevoegdheid voor de businesscase.');
            $feasibilityPreview=(new OfficeInnovationBusinessCase(new OfficeInnovationIdeaRepository($db)))
                ->preview($operator->operatorId,$operator->sessionId,$origin,$_POST);
        } elseif ($action==='submit') {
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
            header('Location: /office-test/ideeenbus?page='.$requestedPage.'&idea='.$payload['idea_uuid'] .'&updated='.$payload['idea_uuid'].'#review-save-status',true,303);exit;
        } else {
            throw new InvalidArgumentException('Ongeldige actie.');
        }
    } catch (InvalidArgumentException $e) {
        http_response_code(in_array($action,['transition','feasibility_preview','businesscase_preview'],true)&&!$admin?403:422);
        $formError=$e->getMessage();
        if ($action==='submit') $draft=$_POST;
    } catch (DomainException $e) {
        http_response_code(in_array($action,['feasibility_preview','businesscase_preview'],true)?409:503);
        $formError=in_array($action,['feasibility_preview','businesscase_preview'],true)?'Het idee is gewijzigd, niet beschikbaar of nog niet in onderzoek. Vernieuw het overzicht.':'Opslag of wijziging is niet bevestigd. Controleer eerst het overzicht voordat je opnieuw probeert.';
    } catch (Throwable $e) {
        http_response_code(503);
        $formError=in_array($action,['feasibility_preview','businesscase_preview'],true)?'Het onderzoeksconcept kon niet worden bevestigd. Er is niets opgeslagen.':'Opslag of wijziging is niet bevestigd. Controleer eerst het overzicht voordat je opnieuw probeert.';
        if ($action==='submit') $draft=$_POST;
    }
}
try {
    $result=(new OfficeInnovationIdeaRepository($db))->listForOperator($operator->operatorId,$requestedPage);
    $admin=(bool)($result['admin']??false);
    if (!is_array($result['ideas']??null)) throw new RuntimeException('Geen ideeenoverzicht.');
    $ideas=$result['ideas'];
    $counts=$result['counts'];$page=$result['page'];$pages=$result['pages'];$total=$result['total'];
} catch (Throwable $e) {http_response_code(503);exit('Het afgeschermde ideeënregister is niet bereikbaar. Er is niets gewijzigd.');}

$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$states=OfficeInnovationIdea::STATES;
$categories=OfficeInnovationIdea::CATEGORIES;
$priorities=OfficeInnovationIdea::PRIORITIES;
$aiResearchAvailable=$admin&&OfficeInnovationFeasibility::aiAvailable();
$webResearchAvailable=$admin&&OfficeInnovationFeasibility::webAvailable();
$grouped=[];foreach($states as $key=>$label)$grouped[$key]=[];
foreach($ideas as $idea){if(isset($grouped[$idea['status']??'']))$grouped[$idea['status']][]=$idea;}
if($feasibilityPreview!==null){
    $visible=false;
    if($admin)foreach($ideas as $idea){
        if($idea['id']===$feasibilityPreview['idea_id']&&(int)$idea['revision']===$feasibilityPreview['revision']){$visible=true;break;}
    }
    if(!$visible){$feasibilityPreview=null;http_response_code(409);$formError='Het idee is niet meer zichtbaar op deze pagina. Open het actuele idee opnieuw.';}
}
// Select only from the already authorized, bounded list; never fetch by raw query ID.
$selectedIdea=null;
if($admin){
    $selection=$requestedIdea;
    if($method==='POST'&&in_array($action??'',['transition','feasibility_preview','businesscase_preview'],true)
        &&is_string($_POST['idea_id']??null)&&preg_match('/^[a-f0-9]{32}$/D',$_POST['idea_id'])) {
        $selection=$_POST['idea_id'];
    }
    foreach($ideas as $candidate)if($candidate['id']===$selection){$selectedIdea=$candidate;break;}
    if($selection!==null&&$selectedIdea===null&&$formError===null){
        $formError='Het idee is niet zichtbaar op deze pagina. Open het opnieuw vanuit het overzicht.';
    }
}
$researchArchive=[];$researchArchiveUnavailable=false;$savedReview=null;$savedBusinessCase=null;$businessCaseUnavailable=false;
if($selectedIdea!==null){
    // Use a persisted matching event, never a client-provided "updated" query flag.
    $last=$selectedIdea['events'][0]??null;
    if(is_array($last)&&(int)$selectedIdea['revision']>1
        &&(int)$last['revision']===(int)$selectedIdea['revision']
        &&$last['to_status']===$selectedIdea['status']&&$last['priority']===$selectedIdea['priority']
        &&$last['assessment']===$selectedIdea['assessment']&&$last['reason']===$selectedIdea['decision_reason']){
        $savedReview=$last;
    }
    try{
        $researchArchive=(new OfficeInnovationIdeaRepository($db))->researchArchive(
            $operator->operatorId,$selectedIdea['id'],(int)$selectedIdea['revision'],OfficeInnovationFeasibility::webCriteria());
    }catch(Throwable $e){$researchArchiveUnavailable=true;}
    try{
        $savedBusinessCase=(new OfficeInnovationIdeaRepository($db))->savedBusinessCase(
            $operator->operatorId,$selectedIdea['id'],(int)$selectedIdea['revision']);
    }catch(Throwable $e){$businessCaseUnavailable=true;}
}
if($reportView!==''){
    $revision=$_GET['revision']??null;
    if(!$admin){http_response_code(403);exit('Geen bevoegdheid voor haalbaarheidsrapportage.');}
    if($selectedIdea===null||!is_string($revision)||!preg_match('/\A[1-9][0-9]{0,8}\z/D',$revision)
        ||(int)$revision!==(int)$selectedIdea['revision']||((int)$revision>1&&$savedReview===null)){
        http_response_code(409);exit('De opgeslagen dossierrevisie is niet beschikbaar. Open het dossier opnieuw.');
    }
    if($researchArchiveUnavailable||$businessCaseUnavailable){
        http_response_code(503);exit('De opgeslagen rapportgrondslag kon niet worden bevestigd.');
    }
    try{
        require_once $src.'/Documents/OfficeInnovationReport.php';
        $report=\Brebo\Office\Documents\OfficeInnovationReport::build($selectedIdea,$researchArchive,$savedBusinessCase);
        (new OfficeInnovationIdeaRepository($db))->feasibilityContext($operator->operatorId,$selectedIdea['id'],(int)$revision);
        $dossierUrl='/office-test/ideeenbus?page='.$page.'&idea='.$selectedIdea['id'];
        $reportUrl=$dossierUrl.'&revision='.$revision;
        if($reportView==='feasibility-report'){
            require_once $src.'/Documents/OfficeReportPrintView.php';
            $body=OfficeReportPrintView::render($report,(int)$revision);
            echo '<!doctype html><html lang="nl" data-innovation-print="1"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                .'<title>Concept-haalbaarheidsrapport · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/report-studio.css">'
                .'<link rel="stylesheet" href="/office-test/assets/office-development-panel.css"></head><body class="office-innovation-report">'
                .'<nav class="idea-report-toolbar" aria-label="Rapportageacties"><a href="'.$h($dossierUrl).'">Terug naar dossier</a> '
                .'<a href="'.$h($reportUrl.'&view=feasibility-pdf').'">Concept-PDF downloaden</a> '
                .'<a href="'.$h($reportUrl.'&view=feasibility-word').'">Concept-Word downloaden</a>'
                .'<p>Uitsluitend opgeslagen dossierrevisie '.$h($revision).'; intern vertrouwelijk, niet definitief vrijgegeven.</p></nav>'
                .$body.'</body></html>';
            exit;
        }
        if($reportView==='feasibility-pdf'){
            require_once $src.'/Documents/OfficePdfWriter.php';
            require_once $src.'/Documents/OfficeReportPdfRenderer.php';
            $bytes=\Brebo\Office\Documents\OfficeReportPdfRenderer::render($report,(int)$revision);
            $type='application/pdf';$ext='pdf';
        }else{
            require_once $src.'/Documents/OfficeReportWordRenderer.php';
            $bytes=\Brebo\Office\Documents\OfficeReportWordRenderer::render($report,(int)$revision);
            $type='application/vnd.openxmlformats-officedocument.wordprocessingml.document';$ext='docx';
        }
        header('Content-Type: '.$type);
        header('Content-Disposition: attachment; filename="haalbaarheidsrapport-r'.$revision.'.'.$ext.'"');
        header('Content-Length: '.strlen($bytes));
        echo $bytes;exit;
    }catch(DomainException $e){http_response_code(409);exit('Het dossier is gewijzigd. Open het opnieuw.');}
    catch(Throwable $e){http_response_code(503);exit('Het concept-haalbaarheidsrapport kon niet worden bevestigd.');}
}
$boardUrl='/office-test/ideeenbus?page='.$page;
$id=bin2hex(random_bytes(16));$csrf=OfficeInnovationIdea::csrf($operator->sessionId,$id);

?>
<!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Ideeënbus · CompanyControl</title>
<link rel="stylesheet" href="/office-test/assets/office-development-panel.css"></head>
<body class="office-innovation-page"><main class="idea-wrap">
<section class="idea-hero"><div><span class="idea-kicker">COMPANYCONTROL · INNOVATIE</span><h1>Ideeënbus</h1>
<p>Leg een idee of bedrijfsverbetering vast. Eerst onderzoeken en onderbouwen; pas na een gemotiveerd besluit wordt het een innovatieproject.</p>
<p class="idea-muted">Ideeën zijn intern en standaard vertrouwelijk. Geen automatische ontwikkeling, externe verzending of investering.</p></div>
<div class="idea-actions"><a class="idea-button" href="/office-test/instellingen/ontwikkelen">Ontwikkelcentrum</a><a class="idea-button" href="/office-test/">CompanyControl</a></div></section>

<?php if($formError!==null): ?><div class="idea-alert" role="alert"><?= $h($formError) ?></div><?php endif; ?>
<?php if($selectedIdea===null): ?>
<details class="idea-panel idea-submit-panel"<?= (!$admin||$draft!==[]||$duplicateMatches!==[])?' open':'' ?>>
<summary>+ Nieuw idee indienen</summary>
<p class="idea-muted">Beschrijf het probleem en de mogelijke oplossing in gewone taal. Een technische uitwerking is niet nodig. Deel geen wachtwoorden of gevoelige persoonsgegevens.</p>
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
</form></details>

<nav class="idea-panel idea-pagination" aria-label="Ideeën doorbladeren">
<span><?= $h($total) ?> ideeën · pagina <?= $h($page) ?> van <?= $h($pages) ?></span>
<?php if($page>1): ?><a class="idea-button" href="/office-test/ideeenbus?page=<?= $h($page-1) ?>">Vorige pagina</a><?php endif; ?>
<?php if($page<$pages): ?><a class="idea-button" href="/office-test/ideeenbus?page=<?= $h($page+1) ?>">Volgende pagina</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php if($admin&&$selectedIdea===null): ?>
<section class="idea-panel"><h2>Innovatieboard</h2><p class="idea-muted">Alle ideeën · de aantallen gelden voor het gehele register; kaarten tonen de huidige pagina, nieuwste eerst. Alleen bevoegde sitebeheerders kunnen beoordelen en de status wijzigen. Een goedgekeurd idee is nog geen opdracht of investeringsakkoord.</p>
<div class="idea-kpis"><?php foreach($states as $key=>$label): ?><div><small><?= $h($label) ?></small><strong><?= $h($counts[$key]??0) ?></strong></div><?php endforeach; ?></div></section>
<div class="idea-board">
<?php foreach($states as $state=>$label): ?><section class="idea-column"><h2><?= $h($label) ?><span class="idea-count"><?= $h($counts[$state]??0) ?></span></h2>
<?php if(($grouped[$state]??[])===[]): ?><p class="idea-muted"><?= ($counts[$state]??0)>0?'Geen kaarten op deze pagina.':'Nog geen ideeën.' ?></p><?php endif; ?>
<?php foreach($grouped[$state]??[] as $idea): ?>
<?php $cardUrl=$boardUrl.'&idea='.$idea['id']; ?>
<article class="idea-card idea-card-compact">
<p class="idea-muted"><?= $h($categories[$idea['category']]??'Overig') ?> · <?= $h($priorities[$idea['priority']]??'Normaal') ?></p>
<h3><a href="<?= $h($cardUrl) ?>"><?= $h($idea['title']) ?></a></h3>
<p class="idea-muted"><?= $h($idea['created']??'') ?></p>
<a class="idea-button" href="<?= $h($cardUrl) ?>">Dossier openen</a>
</article><?php endforeach; ?></section><?php endforeach; ?></div>
<?php elseif($admin): ?>
<?php
$idea=$selectedIdea;$state=$idea['status'];$detailUrl=$boardUrl.'&idea='.$idea['id'];
$previewForIdea=$feasibilityPreview!==null&&$feasibilityPreview['idea_id']===$idea['id']&&$feasibilityPreview['revision']===(int)$idea['revision'];
$scenarioDraft=$previewForIdea&&$feasibilityPreview['mode']==='businesscase'?$feasibilityPreview['scenario']:null;
$savedScenario=$savedBusinessCase!==null?OfficeInnovationBusinessCase::fromSavedNote($savedBusinessCase['assessment']):null;
$scenarioResult=$scenarioDraft??$savedScenario;
?>
<section class="idea-panel idea-dossier-header">
<a class="idea-button" href="<?= $h($boardUrl) ?>">Terug naar innovatieboard</a>
<h2><?= $h($idea['title']) ?></h2>
<p class="idea-muted"><?= $h($states[$state]??'Onbekend') ?> · <?= $h($categories[$idea['category']]??'Overig') ?> · <?= $h($priorities[$idea['priority']]??'Normaal') ?> · <?= $h($idea['created']??'') ?></p>
<?php if(in_array($state,OfficeInnovationFeasibility::STATES,true)): ?>
<div class="idea-actions"><a class="idea-button idea-businesscase-action" href="#businesscase">Businesscase berekenen</a></div>
<?php endif; ?>
<?php if(!$researchArchiveUnavailable&&!$businessCaseUnavailable&&((int)$idea['revision']===1||$savedReview!==null)): ?>
<div class="idea-actions"><a class="idea-button" href="<?= $h($detailUrl.'&revision='.$idea['revision'].'&view=feasibility-report') ?>">Haalbaarheidsrapport bekijken</a>
<a class="idea-button" href="<?= $h($detailUrl.'&revision='.$idea['revision'].'&view=feasibility-pdf') ?>">Concept-PDF</a>
<a class="idea-button" href="<?= $h($detailUrl.'&revision='.$idea['revision'].'&view=feasibility-word') ?>">Concept-Word</a></div>
<p class="idea-muted">Rapport uit opgeslagen revisie <?= $h($idea['revision']) ?>. Niet-opgeslagen formulierwijzigingen worden niet opgenomen.</p>
<?php endif; ?>
<?php if($scenarioResult!==null): ?>
<section id="businesscase-result" class="idea-businesscase-result" data-scenario-state="<?= $scenarioDraft!==null?'draft':'saved' ?>" aria-label="Businesscaseresultaat">
<h3><?= $scenarioDraft!==null?'Businesscase — concept, nog niet opgeslagen':'Businesscase — opgeslagen scenario' ?></h3>
<?php if($scenarioDraft!==null): ?><p class="idea-muted">Berekend met de ingevoerde bedragen. <?= $scenarioDraft['assumptions']===''?'Nog niet onderbouwd. ':'' ?>Niet financieel geverifieerd. Het rapport bevat uitsluitend de opgeslagen revisie.</p>
<?php else: ?><p class="idea-muted">Herberekend uit de opgeslagen scenarionotitie, revisie <?= $h($savedBusinessCase['revision']) ?>. Niet financieel geverifieerd; geen investeringsbesluit.</p><?php endif; ?>
<?= \Brebo\Office\Finance\OfficeInvestmentScenarioView::render($scenarioResult) ?>
</section>
<?php elseif($savedBusinessCase!==null): ?><p class="idea-muted">De opgeslagen businesscasenotitie is niet eenduidig herberekenbaar. Bekijk de notitie of bereken opnieuw; er worden geen KPI's verzonnen.</p><?php endif; ?>
</section>
<div class="idea-dossier-grid">
<section class="idea-card idea-dossier-context"><h2>Idee en onderbouwing</h2><h3>Probleem of kans</h3><p><?= $h($idea['problem']) ?></p>
<details open><summary>Oplossing en opbrengst</summary><p><?= $h($idea['proposal']) ?></p><?php if(($idea['benefit']??'')!==''): ?><p><strong>Beoogde opbrengst:</strong> <?= $h($idea['benefit']) ?></p><?php endif; ?></details>
<?php if(($idea['assessment']??'')!==''): ?><details><summary>Haalbaarheidsbeoordeling (opgeslagen)</summary><pre><?= $h($idea['assessment']) ?></pre><?php $savedSources=OfficeInnovationFeasibility::savedSourceUrls($idea['assessment']);if($savedSources!==[]): ?><p><strong>Bronlinks uit de opgeslagen notitie</strong> (handmatig opgeslagen, niet onafhankelijk geverifieerd)</p><ul><?php foreach($savedSources as $n=>$url): ?><li><a href="<?= $h($url) ?>" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Bron <?= $h($n) ?>: <?= $h($url) ?></a></li><?php endforeach; ?></ul><?php endif; ?><?php if(($idea['decision_reason']??'')!==''): ?><p><strong>Besluitreden:</strong> <?= $h($idea['decision_reason']) ?></p><?php endif; ?></details><?php endif; ?>
<details class="idea-research-archive"<?= $researchArchive!==[]?' open':'' ?>><summary>Opgeslagen onderzoeken<?= $researchArchiveUnavailable?'':' · '.$h(count($researchArchive)) ?></summary>
<?php if($researchArchiveUnavailable): ?><p>Het onderzoeksarchief kon niet worden bevestigd. Open het dossier opnieuw.</p>
<?php else: ?><p class="idea-muted">Laatst handmatig opgeslagen webnotitie per criterium, ook uit oudere revisies. Geen bewijs van onafhankelijke broncontrole of volledigheid.</p>
<?php if($researchArchive===[]): ?><p>Nog geen webonderzoek opgeslagen.</p><?php endif; ?>
<?php foreach(OfficeInnovationFeasibility::webCriteria() as $key=>$label): ?>
<?php if(isset($researchArchive[$key])):$entry=$researchArchive[$key]; ?>
<details class="idea-archive-entry"><summary><?= $h($label) ?> <span class="idea-saved-tag">Opgeslagen</span></summary>
<p class="idea-muted">Revisie <?= $h($entry['revision']) ?> · <?= $h($entry['created']) ?> (servertijd)</p>
<pre><?= $h($entry['assessment']) ?></pre>
<?php $archiveSources=OfficeInnovationFeasibility::savedSourceUrls($entry['assessment']);if($archiveSources!==[]): ?><ul><?php foreach($archiveSources as $n=>$url): ?><li><a href="<?= $h($url) ?>" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Bron <?= $h($n) ?></a></li><?php endforeach; ?></ul><?php endif; ?>
</details><?php endif; ?>
<?php endforeach; ?>
<?php if(count($researchArchive)<count(OfficeInnovationFeasibility::webCriteria())): ?><p class="idea-muted">Voor de overige criteria is nog geen herkenbare webnotitie opgeslagen.</p><?php endif; ?>
<?php endif; ?></details>
<details class="idea-research-archive"><summary>Businesscase<?= $savedBusinessCase!==null?' (opgeslagen)':'' ?></summary>
<?php if($businessCaseUnavailable): ?><p>De opgeslagen businesscase kon niet worden bevestigd.</p>
<?php elseif($savedBusinessCase!==null): ?><p class="idea-muted">Handmatig opgeslagen scenario · revisie <?= $h($savedBusinessCase['revision']) ?> · <?= $h($savedBusinessCase['created']) ?> (servertijd). Niet financieel geverifieerd.</p><pre><?= $h($savedBusinessCase['assessment']) ?></pre>
<?php else: ?><p>Nog geen financieel scenario opgeslagen.</p><?php endif; ?></details>
<details class="idea-history"><summary>Besluitgeschiedenis</summary><ul><?php foreach($idea['events']??[] as $event): ?><li>Revisie <?= $h($event['revision']) ?> · <?= $h($event['created']??'') ?> · <?= $h($states[$event['to_status']]??$event['to_status']) ?><?php if(($event['reason']??'')!==''): ?> · <?= $h($event['reason']) ?><?php endif; ?></li><?php endforeach; ?></ul></details>

</section>
<section class="idea-card idea-dossier-review"><h2>Haalbaarheid onderzoeken</h2>
<?php if(in_array($state,OfficeInnovationFeasibility::STATES,true)): ?>
<details open><summary>Haalbaarheidstoets voorbereiden</summary>
<p class="idea-muted">Een interne onderzoeksopzet met tien criteria. Geen feiten of besluiten worden automatisch vastgesteld of opgeslagen.</p>
<?php $researchId=bin2hex(random_bytes(16)); ?>
<form method="post" action="<?= $h($detailUrl) ?>">
<input type="hidden" name="form_action" value="feasibility_preview"><input type="hidden" name="idea_id" value="<?= $h($idea['id']) ?>">
<input type="hidden" name="expected_revision" value="<?= $h($idea['revision']) ?>"><input type="hidden" name="research_id" value="<?= $h($researchId) ?>">
<input type="hidden" name="research_csrf" value="<?= $h(OfficeInnovationFeasibility::csrf($operator->sessionId,$idea['id'],(int)$idea['revision'],$researchId)) ?>">
<button class="idea-button" name="mode" value="local" type="submit">Interne onderzoeksopzet</button>
<?php if($aiResearchAvailable): ?>
<div class="idea-field"><label>Vrijgegeven algemene onderzoeksvraag (maximaal 300 bytes)</label><textarea name="question" maxlength="300" placeholder="Een algemene, niet-vertrouwelijke onderzoeksvraag"></textarea></div>
<p class="idea-muted">Alleen de gekozen categorie en deze afzonderlijke vraag worden via de bestaande AI-dienst verwerkt. Geen automatische overdracht van titel, dossier, bijlagen of interne kennis. Het gewone AI-concept zoekt geen externe bronnen.</p>
<label><input type="checkbox" name="public_scope_confirmed" value="yes"> Deze vraag bevat uitsluitend openbare of expliciet voor externe AI vrijgegeven informatie, geen vertrouwelijk ontwerp, octrooidetails of persoonsgegevens.</label>
<button class="idea-button" name="mode" value="ai" type="submit">AI-onderzoeksconcept maken</button>
<?php if($webResearchAvailable): ?>
<h3>Openbaar bronnenonderzoek</h3>
<div class="idea-field"><label for="research-criterion">Onderzoekscriterium</label><select id="research-criterion" name="criterion"><?php foreach(OfficeInnovationFeasibility::webCriteria() as $key=>$label): ?><option value="<?= $h($key) ?>"><?= $h($label) ?></option><?php endforeach; ?></select></div>
<p class="idea-muted">Een afgebakende openbare zoekactie. De algemene vraag, categorie en het gekozen criterium gaan naar de externe AI- en zoekdienst. Gevonden bronverwijzingen zijn geen onafhankelijk bewijs of technische vrijgave.</p>
<label><input type="checkbox" name="web_scope_confirmed" value="yes"> Deze algemene vraag mag ook voor openbare webzoekopdrachten worden gebruikt.</label>
<button class="idea-button" name="mode" value="web" type="submit">Openbare bronnen onderzoeken</button>
<?php else: ?><p class="idea-muted">Openbaar bronnenonderzoek is nog niet afzonderlijk vrijgegeven.</p><?php endif; ?>
<?php else: ?><p class="idea-muted">Externe AI is nog niet vrijgegeven. De interne onderzoeksopzet werkt zonder AI-provider.</p><?php endif; ?>
</form></details>
<section class="idea-businesscase" id="businesscase" aria-labelledby="businesscase-heading"><h3 id="businesscase-heading">Businesscase berekenen</h3>
<p class="idea-muted">Lokaal rekenvoorbeeld op basis van handmatige invoer. Vul elk bedrag bewust in; 0 is een echte aanname, niet onbekend. Geen AI, automatische opslag of investeringsbesluit.</p>
<?php $scenarioId=bin2hex(random_bytes(16)); ?>
<form method="post" action="<?= $h($detailUrl.'#businesscase-result') ?>">
<input type="hidden" name="form_action" value="businesscase_preview">
<input type="hidden" name="idea_id" value="<?= $h($idea['id']) ?>">
<input type="hidden" name="expected_revision" value="<?= $h($idea['revision']) ?>">
<input type="hidden" name="research_id" value="<?= $h($scenarioId) ?>">
<input type="hidden" name="research_csrf" value="<?= $h(OfficeInnovationFeasibility::csrf($operator->sessionId,$idea['id'],(int)$idea['revision'],$scenarioId)) ?>">
<div class="idea-grid">
<div class="idea-field"><label for="scenario-investment">Initiële investering (EUR excl. btw)</label><input id="scenario-investment" name="investment" inputmode="decimal" maxlength="11" required value="<?= $scenarioDraft!==null?$h(\Brebo\Office\Finance\OfficeInvestmentScenario::inputAmount($scenarioDraft['investment'])):'' ?>"></div>
<div class="idea-field"><label for="scenario-benefit">Jaarlijkse opbrengst of besparing (EUR)</label><input id="scenario-benefit" name="annual_benefit" inputmode="decimal" maxlength="11" required value="<?= $scenarioDraft!==null?$h(\Brebo\Office\Finance\OfficeInvestmentScenario::inputAmount($scenarioDraft['annual_benefit'])):'' ?>"></div>
<div class="idea-field"><label for="scenario-cost">Jaarlijkse extra exploitatiekosten (EUR)</label><input id="scenario-cost" name="annual_cost" inputmode="decimal" maxlength="11" required value="<?= $scenarioDraft!==null?$h(\Brebo\Office\Finance\OfficeInvestmentScenario::inputAmount($scenarioDraft['annual_cost'])):'' ?>"></div>
<div class="idea-field"><label for="scenario-horizon">Looptijd (1–20 jaar)</label><input id="scenario-horizon" name="horizon" type="number" min="1" max="20" required value="<?= $scenarioDraft!==null?$h($scenarioDraft['horizon']):'' ?>"></div>
</div>
<div class="idea-field"><label for="scenario-assumptions">Grondslag, bronnen en onzekerheden (optioneel)</label><textarea id="scenario-assumptions" name="assumptions" maxlength="1000" placeholder="Toelichting kan ook later worden toegevoegd."><?= $scenarioDraft!==null?$h($scenarioDraft['assumptions']):'' ?></textarea><p class="idea-muted">Zonder toelichting wordt de berekening aangeduid als nog niet onderbouwd.</p></div>
<button class="idea-button idea-businesscase-action" type="submit">Businesscase berekenen</button>
</form></section>
<?php endif; ?>
<?php if($previewForIdea): ?><div class="idea-alert" role="status"><strong><?= $feasibilityPreview['mode']==='businesscase'?'Businesscaseconcept berekend — nog niet opgeslagen.':'Onderzoeksconcept voorbereid — nog niet opgeslagen.' ?></strong><p><?= $feasibilityPreview['mode']==='businesscase'?'Controleer de invoer, berekening, grondslag en onzekerheden.':'Controleer en vul feiten, bronnen, peildata, tegenbewijs en toetscriteria aan.' ?> Onderstaande beoordeling is alleen een bewerkbaar concept. De huidige opgeslagen beoordeling blijft ongewijzigd tot je bewust opslaat.</p><?php if(($idea['assessment']??'')!==''): ?><details><summary>Huidige opgeslagen beoordeling (behouden in historie)</summary><pre><?= $h($idea['assessment']) ?></pre></details><?php endif; ?></div><?php endif; ?>
<?php if($previewForIdea&&is_array($feasibilityPreview['research']??null)): ?>
<?php $research=$feasibilityPreview['research']; ?>
<section class="idea-alert"><h3>Bronnenonderzoek — concept</h3><p><?= $h($research['criterion']) ?> · <?= $h($research['date']) ?> (UTC). Controleer de bronnen en de conclusies zelf.</p>
<pre><?php foreach($research['segments'] as $segment): ?><?= $h($segment['text']) ?><?php foreach($segment['citations'] as $sourceId): ?> <a href="<?= $h($research['sources'][$sourceId-1]['url']) ?>" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">[bron <?= $h($sourceId) ?>]</a><?php endforeach; ?><?php endforeach; ?></pre>
<?php if($research['sources']!==[]): ?><ol><?php foreach($research['sources'] as $source): ?><li><a href="<?= $h($source['url']) ?>" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"><?= $h($source['title']) ?></a></li><?php endforeach; ?></ol><?php endif; ?>
</section>
<?php endif; ?>
<h2>Beoordeling en besluit</h2>
<div id="review-save-status" role="status" data-save-state="<?= $previewForIdea?'draft':($savedReview!==null&&$formError===null?'saved':'unconfirmed') ?>" class="<?= $previewForIdea?'idea-alert':($savedReview!==null&&$formError===null?'idea-save-confirmation':'idea-save-neutral') ?>">
<?php if($previewForIdea): ?><strong><?= $feasibilityPreview['mode']==='businesscase'?'Businesscaseconcept — nog niet opgeslagen':'Onderzoeksconcept — nog niet opgeslagen' ?></strong>
<?php if($savedReview!==null): ?><p>Vorige opgeslagen beoordeling: revisie <?= $h($savedReview['revision']) ?> · <?= $h($savedReview['created']) ?> (servertijd).</p><?php endif; ?>
<?php elseif($savedReview!==null): ?><strong><?= $formError===null?'✓ Laatste beoordeling opgeslagen':'Eerder opgeslagen beoordeling' ?></strong>
<p>Revisie <?= $h($savedReview['revision']) ?> · <?= $h($savedReview['created']) ?> (servertijd).</p>
<?php else: ?><strong><?= (int)$idea['revision']===1?'Nog geen beoordeling opgeslagen':'Opslagstatus niet bevestigd' ?></strong><?php endif; ?>
<p>Wijzigingen in het formulier worden pas bewaard wanneer je op Beoordeling opslaan klikt.</p></div>
<form method="post" action="<?= $h($detailUrl) ?>">
<?php $eventId=bin2hex(random_bytes(16)); ?>
<input type="hidden" name="form_action" value="transition"><input type="hidden" name="idea_id" value="<?= $h($idea['id']) ?>">
<input type="hidden" name="event_id" value="<?= $h($eventId) ?>"><input type="hidden" name="csrf" value="<?= $h(OfficeInnovationIdea::csrf($operator->sessionId,$eventId)) ?>">
<input type="hidden" name="expected_revision" value="<?= $h($idea['revision']) ?>">
<div class="idea-grid"><div class="idea-field"><label for="review-status">Status</label><select id="review-status" name="status"><?php foreach($states as $key=>$text): ?><option value="<?= $h($key) ?>"<?= $key===$state?' selected':'' ?>><?= $h($text) ?></option><?php endforeach; ?></select></div>
<div class="idea-field"><label for="review-priority">Prioriteit</label><select id="review-priority" name="priority"><?php foreach($priorities as $key=>$text): ?><option value="<?= $h($key) ?>"<?= $key===($idea['priority']??'normal')?' selected':'' ?>><?= $h($text) ?></option><?php endforeach; ?></select></div></div>
<div class="idea-field"><label for="review-assessment">Haalbaarheidsnotitie</label><textarea id="review-assessment" name="assessment" maxlength="4000" rows="16"><?= $h($previewForIdea?$feasibilityPreview['note']:($idea['assessment']??'')) ?></textarea></div>
<div class="idea-field"><label for="review-reason">Besluitreden (verplicht bij besluit/goedkeuren/uitstellen/afwijzen)</label><textarea id="review-reason" name="reason" maxlength="2000" rows="4"></textarea></div>
<button class="idea-button" type="submit">Beoordeling opslaan</button>
</form>
</section></div>
<?php else: ?>
<section class="idea-panel"><h2>Mijn ideeën</h2><p class="idea-muted">Alleen jouw eigen inzendingen zijn zichtbaar. De directiebeoordeling en eventuele vervolgstappen worden hier bijgewerkt zodra die zijn vastgelegd.</p>
<?php if($ideas===[]): ?><p class="idea-empty">Je hebt nog geen ideeën ingediend.</p><?php endif; ?>
<?php foreach($ideas as $idea): ?><article class="idea-card"><p class="idea-muted"><?= $h($categories[$idea['category']]??'Overig') ?> · <?= $h($idea['created']??'') ?></p><h3><?= $h($idea['title']) ?></h3><p><strong>Status:</strong> <?= $h($states[$idea['status']]??'Onbekend') ?></p><details><summary>Details en beoordeling</summary><p><?= $h($idea['problem']) ?></p><p><?= $h($idea['proposal']) ?></p><?php if(($idea['benefit']??'')!==''): ?><p><strong>Beoogde opbrengst:</strong> <?= $h($idea['benefit']) ?></p><?php endif; ?><?php if(($idea['assessment']??'')!==''): ?><p><strong>Beoordeling:</strong> <?= $h($idea['assessment']) ?></p><?php endif; ?><?php if(($idea['decision_reason']??'')!==''): ?><p><strong>Besluitreden:</strong> <?= $h($idea['decision_reason']) ?></p><?php endif; ?></details></article><?php endforeach; ?>
</section>
<?php endif; ?>
<section class="idea-panel"><strong>Volgende ontwikkelfase</strong><p>De onderzoeksopzet onderscheidt hypothesen, onbekend bewijs, tegenargumenten en toetsvragen. Extern AI-onderzoek vereist afzonderlijke technische en privacyvrijgave. Het concept-haalbaarheidsrapport gebruikt de bestaande rapportagerenderers en opgeslagen revisies. Handmatige scenario’s zijn niet financieel geverifieerd. Onafhankelijke bronverificatie, gestructureerd bewijsregister, definitieve rapportvrijgave, bijlagen en projectkoppeling volgen afzonderlijk; geen automatisch GO-besluit.</p></section>
</main></body></html>
