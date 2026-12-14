<?php
declare(strict_types=1);

use Brebo\Office\Approval\OfficeSandboxOverview;
use Brebo\Office\Approval\OfficeSandboxReleasePreparation;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Approval\OfficeTestModuleAcceptanceRepository;
use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;

header('Cache-Control: no-store, private');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
// Same-origin form POSTs must retain their Origin; the production link still suppresses referrers.
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
$src=dirname(__DIR__).'/src';
require_once $src.'/Intake/OfficeMount.php';
if (!OfficeMount::isTest()||($_SERVER['HTTP_HOST']??'')!=='office-test.brebobv.nl'
    ||($_SERVER['HTTPS']??'')!=='on'||getenv('OFFICE_VPS_TEST_ROUTER_ENABLED')!=='enabled'
    ||getenv('OFFICE_CRM_SESSION_MODE')!=='enabled') {http_response_code(404);exit;}
foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once $src.'/Intake/'.$file;
require_once $src.'/Approval/OfficeTestSiteAdministratorAccess.php';
require_once $src.'/Approval/OfficeTestModuleAcceptanceRepository.php';
require_once $src.'/Approval/OfficeSandboxOverview.php';
require_once $src.'/Approval/OfficeSandboxReleasePreparation.php';
try {
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') {http_response_code(503);exit('Testomgeving niet bevestigd.');}
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if ($operator===null) {header('Location: /office-test/inloggen',true,302);exit;}
    if (!(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($operator->operatorId,true)) {http_response_code(403);exit('Alleen toegankelijk voor sitebeheer.');}
} catch (Throwable $e) {http_response_code(503);exit('Ontwikkelcentrum tijdelijk niet beschikbaar.');}

$release=OfficeSandboxOverview::release(dirname(__DIR__));
$overview=null;
$evidence=null;
$catalog=require $src.'/Approval/office-test-module-acceptance-catalog.php';
$module=$_GET['module']??null;
if ($module!==null&&(!is_string($module)||!isset($catalog[$module]))) {http_response_code(400);exit('Onbekende module.');}
if ($method==='POST'&&in_array($_POST['action']??null,['request-plan','approve-plan'],true)) {
    if (isset($_GET['export'])||$module!==null||getenv('OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED')!=='enabled'
        ||($_SERVER['HTTP_ORIGIN']??'')!=='https://office-test.brebobv.nl') {http_response_code(400);exit('Ongeldige ontwikkelopdracht.');}
    $action=$_POST['action'];$id=$_POST['request_id']??null;$token=$_POST['csrf']??null;
    $seq=$_POST['plan_seq']??'0';
    if ($release===null||($_POST['release']??null)!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd. Open de opdracht opnieuw.');}
    if (!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!is_string($seq)
        ||!preg_match('/\A[0-9]{1,15}\z/D',$seq)||($action==='request-plan'&&$seq!=='0')
        ||($action==='approve-plan'&&(int)$seq<1)
        ||!is_string($token)||!hash_equals(hash_hmac('sha256','cc-ai-plan-v2:'.$action.':'.$release.':'.$id.':'.$seq,$operator->sessionId),$token)
        ||($_POST['plan_ack']??null)!=='yes') {http_response_code(422);exit('Bevestig het voorstel en de beschreven gegevensdeling.');}
    try {
        require_once $src.'/Approval/OfficeDevelopmentRequest.php';
        if (OfficeSandboxOverview::release(dirname(__DIR__))!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd.');}
        $data=['action'=>$action,'id'=>$id,'actor'=>$operator->operatorId,'release'=>$release];
        $data+= $action==='request-plan'?['authorize_analysis'=>true,'authorize_source_analysis'=>true]:['plan_seq'=>(int)$seq,'authorize_sdk'=>true];
        $receipt=\Brebo\Office\Approval\OfficeDevelopmentRequest::call($data);
        if (($receipt['id']??null)!==$id
            ||($action==='request-plan'&&!is_int($receipt['plan_seq']??null))
            ||($action==='approve-plan'&&!is_string($receipt['phase']??null))) throw new RuntimeException('Geen bevestiging.');
    } catch (Throwable $e) {http_response_code(409);exit('Actie niet bevestigd. Open de opdracht opnieuw en controleer de huidige fase. Niet dubbel indienen.');}
    header('Location: /office-test/instellingen/ontwikkelen?opdracht='.$id.'#opdracht-'.$id,true,303);exit;
}
if ($method==='POST'&&($_POST['action']??null)==='release-for-development') {
    if (isset($_GET['export'])||$module!==null||getenv('OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED')!=='enabled'
        ||($_SERVER['HTTP_ORIGIN']??'')!=='https://office-test.brebobv.nl') {http_response_code(400);exit('Ongeldige ontwikkelvrijgave.');}
    $id=$_POST['request_id']??null;$expected=$_POST['expected']??null;$token=$_POST['csrf']??null;
    $scope=$_POST['scope']??null;$instruction=$_POST['instruction']??null;
    if ($release===null||($_POST['release']??null)!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd.');}
    if (!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!is_string($expected)||!preg_match('/\A[1-9][0-9]{0,14}\z/D',$expected)
        ||!is_string($token)||!hash_equals(hash_hmac('sha256','cc-development-release-v1:'.$release.':'.$id.':'.$expected,$operator->sessionId),$token)
        ||!is_string($scope)||strlen($scope)>240||!is_string($instruction)||trim($instruction)===''||strlen($instruction)>2000
        ||($_POST['sdk_ack']??null)!=='yes') {http_response_code(422);exit('Controleer bronbestand, geschoonde instructie en expliciete SDK-toestemming.');}
    try {
        require_once $src.'/Approval/OfficeDevelopmentRequest.php';
        if (OfficeSandboxOverview::release(dirname(__DIR__))!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd.');}
        $receipt=\Brebo\Office\Approval\OfficeDevelopmentRequest::call(['action'=>'release-for-development','id'=>$id,'actor'=>$operator->operatorId,
            'release'=>$release,'expected'=>(int)$expected,'scope'=>trim($scope),
            'instruction'=>trim(str_replace(["\r\n","\r"],"\n",$instruction)),'authorize_sdk'=>true]);
        if (($receipt['id']??null)!==$id||!is_string($receipt['phase']??null)) throw new RuntimeException('Geen bevestiging.');
    } catch (Throwable $e) {http_response_code(409);exit('Vrijgave niet bevestigd. Controleer het overzicht, haalbaarheidsbesluit en de ontwikkelservice.');}
    header('Location: /office-test/instellingen/ontwikkelen#ontwikkelwachtrij',true,303);exit;
}
if ($method==='POST'&&($_POST['action']??null)==='request-review') {
    if (isset($_GET['export'])||$module!==null||getenv('OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED')!=='enabled'
        ||($_SERVER['HTTP_ORIGIN']??'')!=='https://office-test.brebobv.nl') {http_response_code(400);exit('Ongeldige opdrachtbeoordeling.');}
    $id=$_POST['request_id']??null;$decision=$_POST['decision']??null;$notes=$_POST['notes']??null;
    $token=$_POST['csrf']??null;$expected=$_POST['expected']??null;
    if ($release===null||($_POST['release']??null)!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd.');}
    if (!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!is_string($expected)||!preg_match('/\A[0-9]{1,15}\z/D',$expected)
        ||!is_string($token)||!hash_equals(hash_hmac('sha256','cc-request-review-v1:'.$release.':'.$id.':'.$expected,$operator->sessionId),$token)
        ||!in_array($decision,['feasible','rejected','information'],true)||!is_string($notes)||trim($notes)===''||strlen($notes)>2000) {
        http_response_code(422);exit('Ongeldige opdrachtbeoordeling; toelichting verplicht.');
    }
    try {
        require_once $src.'/Approval/OfficeDevelopmentRequest.php';
        if (OfficeSandboxOverview::release(dirname(__DIR__))!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd.');}
        $receipt=\Brebo\Office\Approval\OfficeDevelopmentRequest::call(['action'=>'review','id'=>$id,'actor'=>$operator->operatorId,
            'release'=>$release,'decision'=>$decision,'notes'=>trim(str_replace(["\r\n","\r"],"\n",$notes)),'expected'=>(int)$expected]);
        if (($receipt['id']??null)!==$id||!is_int($receipt['review_seq']??null)) throw new RuntimeException('Geen bevestiging.');
    } catch (Throwable $e) {http_response_code(409);exit('Beoordeling niet bevestigd. Open het overzicht opnieuw; de service kan een update nodig hebben.');}
    header('Location: /office-test/instellingen/ontwikkelen#ontwikkelwachtrij',true,303);exit;
}
if ($method==='POST') {
    if (isset($_GET['export'])||$module===null||($_SERVER['HTTP_ORIGIN']??'')!=='https://office-test.brebobv.nl') {http_response_code(400);exit('Ongeldige beoordeling.');}
    $postedRelease=$_POST['release']??null;
    $test=$_POST['test']??null;$status=$_POST['status']??null;$notes=$_POST['notes']??null;$token=$_POST['csrf']??null;
    if ($release===null||$postedRelease!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd. Open de beoordeling opnieuw.');}
    if (!is_string($test)||!isset($catalog[$module][$test])||!is_string($status)||!is_string($notes)||!is_string($token)
        ||!hash_equals(hash_hmac('sha256','cc-module-acceptance-v1:'.$release.':'.$module.':'.$test,$operator->sessionId),$token)) {
        http_response_code(400);exit('Ongeldige beoordeling.');
    }
    try {
        $acceptance=new OfficeTestModuleAcceptanceRepository($db);
        if (OfficeSandboxOverview::release(dirname(__DIR__))!==$release) {http_response_code(409);exit('Sandboxversie gewijzigd.');}
        $acceptance->record($module,$test,$release,$status,$notes,(int)$operator->operatorId);
    } catch (InvalidArgumentException $e) {http_response_code(422);exit('Ongeldig resultaat. Afkeuren vereist een toelichting.');}
    catch (Throwable $e) {http_response_code(503);exit('Opslag niet bevestigd. Controleer het overzicht.');}
    header('Location: /office-test/instellingen/ontwikkelen?module='.rawurlencode($module).'#beoordelen',true,303);exit;
}
$selectedModule=$module;
if ($release!==null) {
    try {
        $acceptance=new OfficeTestModuleAcceptanceRepository($db);
        $rows=$acceptance->latestForCatalog($catalog,$release);
        $candidate=OfficeSandboxReleasePreparation::report($release,$catalog,$rows);
        if (OfficeSandboxOverview::release(dirname(__DIR__))===$release) {
            $evidence=$candidate;
            $overview=$candidate['acceptance'];
        } else {
            $release=null;
        }
    } catch (Throwable $e) { /* Do not represent an unavailable ledger as zero progress. */ }
}
// Read-only export; the checksum is not a signature or authorization.
if (isset($_GET['export'])) {
    if ($_GET['export']!=='release-evidence') {http_response_code(400);exit('Ongeldige export.');}
    if ($evidence===null||OfficeSandboxOverview::release(dirname(__DIR__))!==$release) {
        http_response_code(503);exit('Actuele release-informatie niet beschikbaar.');
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="companycontrol-sandbox-release-evidence.json"');
    echo json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
    exit;
}
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
// Reuse the actor-scoped broker projection. Do not expose other users' private
// requests or any build command through the ordinary FPM socket.
$queue=null;
if ($release!==null&&getenv('OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED')==='enabled') {
    try {
        require_once $src.'/Approval/OfficeDevelopmentRequest.php';
        $result=\Brebo\Office\Approval\OfficeDevelopmentRequest::call(['action'=>'list','actor'=>$operator->operatorId]);
        if (is_array($result['requests']??null)&&count($result['requests'])<=15) $queue=$result['requests'];
    } catch (Throwable $e) { /* unavailable is not an empty queue */ }
}
?>
<!doctype html>
<html lang="nl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Ontwikkelcentrum · CompanyControl Sandbox</title>
<style>
.sandbox-center{max-width:1180px;margin:auto}.sandbox-hero,.sandbox-card,.sandbox-table,.sandbox-detail{background:var(--office-surface,#fff);border:1px solid var(--office-line,#dce4ed);border-radius:12px;padding:20px;margin:0 0 16px}.sandbox-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;border-left:5px solid #bf8b27}.sandbox-hero h1{margin:8px 0}.sandbox-kicker{font-size:.77rem;letter-spacing:.1em;font-weight:750;color:var(--office-muted,#54677e)}.sandbox-muted{color:var(--office-muted,#54677e)}.sandbox-actions{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}.sandbox-card{min-width:0}.sandbox-card h2{font-size:1.04rem;margin:0 0 10px}.sandbox-button{display:inline-block;padding:10px 14px;border:1px solid #2966a2;border-radius:8px;text-decoration:none;font-weight:650}.sandbox-disabled{display:inline-block;border:1px solid var(--office-line,#dce4ed);border-radius:8px;padding:10px 14px;color:var(--office-muted,#54677e);font-weight:650}.sandbox-table{overflow-x:auto}.sandbox-table table{min-width:580px;width:100%;border-collapse:collapse}.sandbox-table td,.sandbox-table th{text-align:left;padding:12px 8px;border-bottom:1px solid var(--office-line,#dce4ed)}.sandbox-table progress{display:block;width:100%;margin-top:7px;accent-color:#27855b}.sandbox-kpis{display:flex;gap:24px;flex-wrap:wrap;margin:16px 0}.sandbox-kpis strong{display:block;font-size:1.5rem}.sandbox-detail code{overflow-wrap:anywhere}.sandbox-detail summary{cursor:pointer;font-weight:650}.sandbox-card p{line-height:1.5}.sandbox-release-table{overflow-x:auto;margin-bottom:12px}.sandbox-release-table table{min-width:540px;width:100%;border-collapse:collapse}.sandbox-release-table th,.sandbox-release-table td{text-align:left;vertical-align:top;padding:12px 8px;border-bottom:1px solid var(--office-line,#dce4ed)}.sandbox-release-table td:nth-child(2){min-width:130px}
</style>
</head>
<body><main class="sandbox-center">
<section class="sandbox-hero">
<div><span class="sandbox-kicker">COMPANYCONTROL SANDBOX · TESTOMGEVING</span>
<h1>Ontwikkelcentrum</h1>
<p>Verbeter de werking van CompanyControl en beoordeel het resultaat hier, voordat je het naar productie vrijgeeft.</p></div>
<a class="sandbox-button" href="<?= $h(OfficeSandboxOverview::LIVE_URL) ?>" rel="noreferrer noopener" referrerpolicy="no-referrer">Terug naar productie</a>
</section>
<div class="sandbox-actions">
<section class="sandbox-card"><h2>1. Ontwikkelen</h2><p>Beschrijf de gewenste werking in gewone taal. Registreer intern of geef afzonderlijk toestemming voor overdracht naar het ontwikkelteam.</p><?php if (getenv('OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED')==='enabled'): ?><a class="sandbox-button" href="/office-test/instellingen/ontwikkelen/opdracht">Nieuwe ontwikkelopdracht</a><?php else: ?><span class="sandbox-disabled">Nieuwe ontwikkelopdracht · aansluiting nog niet geactiveerd</span><?php endif; ?></section>
<section class="sandbox-card"><h2>2. Testen en verbeteren</h2><p>Open de bestaande functionele beoordelingen. Geef akkoord of leg een opmerking vast.</p><a class="sandbox-button" href="#functionele-beoordeling">Beoordelen</a></section>
<section class="sandbox-card"><h2>3. Innovatie</h2><p>Leg product-, materiaal-, proces- en bedrijfsverbeteringen vast en volg de beoordeling.</p><?php if (getenv('OFFICE_TEST_INNOVATION_IDEAS_ENABLED')==='enabled'): ?><a class="sandbox-button" href="/office-test/ideeenbus">Ideeënbus openen</a><?php else: ?><span class="sandbox-disabled">Ideeënbus · aansluiting nog niet geactiveerd</span><?php endif; ?></section>
<section class="sandbox-card"><h2>4. Publiceren</h2><p>Controleer wat nog nodig is om deze versie veilig vrij te geven.</p><a class="sandbox-button" href="#releasevoorbereiding">Release voorbereiden</a></section>
</div>
<section class="sandbox-card" id="ontwikkelwachtrij">
<h2>Mijn ontwikkelwachtrij</h2><p class="sandbox-muted">Laatste 15 eigen opdrachten, vanuit alle schermen. Een haalbaarheidsbesluit start niets. Alleen afzonderlijk vrijgegeven, afgebakende opdrachten gaan naar de ontwikkelservice; nooit naar productie.</p>
<?php if ($queue===null): ?><p role="status">Actuele opdrachten niet beschikbaar.</p>
<?php elseif (!$queue): ?><p>Nog geen opdrachten geregistreerd.</p>
<?php else:
    $groups=['received'=>[],'assessment'=>[],'development'=>[],'review'=>[],'attention'=>[]];
    foreach ($queue as $item) {
        $phase=$item['phase']??null;$state=$item['state']??null;$ci=$item['ci']??null;$decision=$item['review_decision']??null;
        $planState=($item['plan_release']??null)===$release&&(int)($item['plan_review_seq']??-1)===(int)($item['review_seq']??0)?($item['plan_state']??null):null;
        $group=match(true) {
            in_array($state,['blocked','uncertain','sending'],true),in_array($phase,['attention','stopped'],true),$ci==='failed'=>'attention',
            $phase==='linked'&&in_array($ci,['review','merged'],true)=>'review',
            in_array($phase,['release-queued','release-claimed','running','built','linked'],true)=>'development',
            $phase===null&&in_array($planState,['attention','needs-review'],true)=>'attention',
            $phase===null&&in_array($planState,['queued','claimed','ready'],true)=>'assessment',
            in_array($phase,['assessed','waiting'],true),$decision==='feasible'=>'assessment',
            in_array($decision,['rejected','information'],true)=>'attention',
            default=>'received',
        };
        $groups[$group][]=$item;
    }
?>
<div class="sandbox-actions">
<?php foreach (['received'=>'Ontvangen','assessment'=>'Beoordeling geregistreerd','development'=>'Ontwikkeling geregistreerd','review'=>'Review of integratie gemeld','attention'=>'Aandacht vereist'] as $key=>$label): ?>
<div><small><?= $h($label) ?></small><h3><?= count($groups[$key]) ?></h3></div>
<?php endforeach; ?>
</div>
<p class="sandbox-muted">Laatst geregistreerde fase; actuele CI en vrijgave zijn niet in deze telling bevestigd.</p>
<?php foreach ($groups as $group=>$items): foreach ($items as $item): ?>
<details id="opdracht-<?= $h($item['id']??'') ?>" <?= (is_string($_GET['opdracht']??null)&&$_GET['opdracht']===($item['id']??null))?'open':'' ?> style="border-top:1px solid #8794a2;padding:10px 0"><summary><?= $h($item['title']??'') ?> · <?= $h($item['module']??'') ?></summary>
<p><?= nl2br($h($item['description']??'')) ?></p>
<p class="sandbox-muted">Registratie: <?= $h($item['created']??'') ?> · Fase: <?= $h($item['phase']??'nog niet beoordeeld') ?><?php if (isset($item['external_id'])): ?> · Issue #<?= $h($item['external_id']) ?><?php endif; ?></p>
<p><a href="/office-test/instellingen/ontwikkelen/opdracht#opdracht-<?= $h($item['id']??'') ?>">Open opdracht en technisch bewijs</a></p>
<?php if (isset($item['review_decision'])): ?>
<p><strong><?= $h(['feasible'=>'Haalbaar','rejected'=>'Afgewezen','information'=>'Aanvullende informatie nodig'][$item['review_decision']]??'Onbekend') ?></strong> · <?= $h($item['review_created']??'') ?></p>
<p><?= nl2br($h($item['review_notes']??'')) ?></p>
<?php endif; ?>
<?php
$canPlan=($item['sdk_source_plan_enabled']??false)===true&&($item['phase']??null)===null&&$release!==null
    &&($item['state']??null)==='submitted'&&($item['delivery']??null)==='public-consent'
    &&isset($item['external_id'])&&(int)$item['external_id']>0&&(int)$item['external_id']!==2498;
$planCurrent=($item['plan_release']??null)===$release
    &&(int)($item['plan_review_seq']??-1)===(int)($item['review_seq']??0);
$planState=$item['plan_state']??null;
?>
<?php if ($canPlan): ?>
<div style="border-top:1px solid #8794a2;padding:12px 0">
<h3>AI-ontwikkelvoorstel</h3>
<?php if ($planCurrent&&$planState==='ready'):
    $planSeq=(string)$item['plan_seq'];
    $planToken=hash_hmac('sha256','cc-ai-plan-v2:approve-plan:'.$release.':'.$item['id'].':'.$planSeq,$operator->sessionId);
?>
<p><strong>Voorgestelde aanpak</strong> · <?= nl2br($h($item['plan_explanation']??'')) ?></p>
<p><strong>Bestand:</strong> <code><?= $h($item['plan_scope']??'') ?></code></p>
<p><strong>Voorgestelde wijziging:</strong> <?= nl2br($h($item['plan_instruction']??'')) ?></p>
<p class="sandbox-muted">Dit AI-voorstel is gebaseerd op de opdracht en geselecteerde publieke bronpassages, niet op een volledige technische haalbaarheidstoets. Controleer het voorgestelde bestand en de wijziging. Alleen de getoonde bron en instructie worden bij akkoord naar Codex gestuurd.</p>
<form method="post" action="/office-test/instellingen/ontwikkelen">
<input type="hidden" name="action" value="approve-plan"><input type="hidden" name="request_id" value="<?= $h($item['id']) ?>">
<input type="hidden" name="release" value="<?= $h($release) ?>"><input type="hidden" name="plan_seq" value="<?= $h($planSeq) ?>"><input type="hidden" name="csrf" value="<?= $h($planToken) ?>">
<button class="sandbox-button" type="submit" name="plan_ack" value="yes">Akkoord en vrijgeven voor ontwikkeling</button>
</form>
<?php elseif (in_array($planState,['queued','claimed'],true)): ?>
<p role="status"><?= $planState==='queued'?'AI-beoordeling ingepland.':'AI-beoordeling opgehaald; resultaat nog niet bevestigd.' ?> Geen bouw gestart.</p>
<?php elseif ($planCurrent&&in_array($planState,['attention','needs-review'],true)): ?>
<p role="status"><strong>Ontwikkelaar nodig.</strong> <?= $h($item['plan_explanation']??'') ?></p>
<?php else:
    $planToken=hash_hmac('sha256','cc-ai-plan-v2:request-plan:'.$release.':'.$item['id'].':0',$operator->sessionId);
?>
<p><?= $planState!==null?'De vorige beoordeling hoort niet bij deze versie of beslissing. ':'' ?>Laat AI een voorstel maken. Geen bestandsnamen of bouwinstructies zelf invullen.</p>
<p class="sandbox-muted">Met onderstaande knop geef je toestemming om uitsluitend de openbaar goedgekeurde opdrachttekst, module/type en lokaal geselecteerde passages uit toegestane publieke bronbestanden naar Codex te sturen voor beoordeling. Je geeft expliciet toestemming voor deze broncodeanalyse. Er wordt niets gebouwd of gepubliceerd.</p>
<form method="post" action="/office-test/instellingen/ontwikkelen">
<input type="hidden" name="action" value="request-plan"><input type="hidden" name="request_id" value="<?= $h($item['id']) ?>">
<input type="hidden" name="release" value="<?= $h($release) ?>"><input type="hidden" name="plan_seq" value="0"><input type="hidden" name="csrf" value="<?= $h($planToken) ?>">
<button class="sandbox-button" type="submit" name="plan_ack" value="yes">Laat AI de opdracht beoordelen</button>
</form>
<?php endif; ?>
</div>
<?php endif; ?>
<?php if (($item['phase']??null)===null): ?><details><summary>Technische beheeropties (alleen indien nodig)</summary><?php endif; ?>
<?php if (array_key_exists('review_seq',$item)&&($item['phase']??null)===null&&$release!==null):
    $seq=(string)($item['review_seq']??0);
    $token=hash_hmac('sha256','cc-request-review-v1:'.$release.':'.$item['id'].':'.$seq,$operator->sessionId);
?>
<form method="post" action="/office-test/instellingen/ontwikkelen">
<input type="hidden" name="action" value="request-review"><input type="hidden" name="request_id" value="<?= $h($item['id']) ?>">
<input type="hidden" name="release" value="<?= $h($release) ?>"><input type="hidden" name="expected" value="<?= $h($seq) ?>"><input type="hidden" name="csrf" value="<?= $h($token) ?>">
<label>Besluit <select name="decision"><option value="feasible">Haalbaar</option><option value="rejected">Afwijzen</option><option value="information">Aanvullende informatie vragen</option></select></label>
<label style="display:block;margin:10px 0">Toelichting (verplicht)<textarea name="notes" required maxlength="2000" style="display:block;width:100%;box-sizing:border-box"></textarea></label>
<button class="sandbox-button" type="submit">Besluit vastleggen</button>
<p class="sandbox-muted">Dit besluit blijft intern. Het start geen Codex-opdracht en wijzigt geen extern issue.</p>
</form>
<?php elseif (!array_key_exists('review_seq',$item)): ?><p class="sandbox-muted">Beoordelingsbediening vereist de bijgewerkte lokale ontwikkelservice.</p><?php endif; ?>
<?php if (($item['sdk_release_enabled']??false)===true&&($item['phase']??null)===null
    &&($item['review_decision']??null)==='feasible'&&($item['review_release']??null)===$release
    &&($item['state']??null)==='submitted'&&in_array($item['delivery']??null,['private','public-consent'],true)
    &&isset($item['external_id'])&&(int)$item['external_id']!==2498):
    $seq=(string)$item['review_seq'];
    $startToken=hash_hmac('sha256','cc-development-release-v1:'.$release.':'.$item['id'].':'.$seq,$operator->sessionId);
?>
<form method="post" action="/office-test/instellingen/ontwikkelen" style="border-top:1px solid #8794a2;padding:12px 0">
<input type="hidden" name="action" value="release-for-development"><input type="hidden" name="request_id" value="<?= $h($item['id']) ?>">
<input type="hidden" name="release" value="<?= $h($release) ?>"><input type="hidden" name="expected" value="<?= $h($seq) ?>"><input type="hidden" name="csrf" value="<?= $h($startToken) ?>">
<label style="display:block">Beoordeeld bronbestand (één bestaand document, CSS/JS of testbestand)<input name="scope" required maxlength="240" style="display:block;width:100%;box-sizing:border-box" placeholder="docs/voorbeeld.md"></label>
<label style="display:block;margin:10px 0">Geschoonde bouwinstructie<textarea name="instruction" required maxlength="2000" style="display:block;width:100%;box-sizing:border-box"></textarea></label>
<label><input type="checkbox" name="sdk_ack" value="yes" required> Ik heb de bron op deze versie gecontroleerd en geef expliciet toestemming om uitsluitend die bron en deze instructie aan Codex te verstrekken.</label>
<p><button class="sandbox-button" type="submit">Vrijgeven voor ontwikkeling</button></p>
<p class="sandbox-muted">De ontwikkelservice verwerkt de vrijgave afzonderlijk. Geen automatische publicatie, merge of productie. Een gewijzigde ontwikkelbasis blokkeert de bouw.</p>
</form>
<?php elseif (($item['phase']??null)==='release-queued'): ?><p role="status">Vrijgave geregistreerd · wacht op de ontwikkelservice. Dit is nog geen gestarte Codex-opdracht.</p>
<?php elseif (($item['phase']??null)==='release-claimed'): ?><p role="status">Vrijgave opgehaald · uitvoering nog niet bevestigd. Geen automatische herstart.</p>
<?php elseif (($item['phase']??null)==='built'): ?><p role="status"><strong>Lokale wijziging gereed.</strong> Wacht op gecontroleerde overdracht naar een PR.</p>
<?php elseif (($item['review_decision']??null)==='feasible'&&($item['phase']??null)===null): ?><p class="sandbox-muted">Vrijgave vereist een actuele haalbaarheidsbeoordeling, bevestigde externe overdracht en geactiveerde ontwikkelservice.</p>
<?php endif; ?>
<?php if (($item['phase']??null)===null): ?></details><?php endif; ?>
</details>
<?php endforeach; endforeach; endif; ?>
<p><a class="sandbox-button" href="/office-test/instellingen/ontwikkelen/opdracht">Opdrachtenoverzicht</a> <span class="sandbox-disabled">Codex-start · alleen via afzonderlijke, afgebakende vrijgave</span></p>
</section>
<section class="sandbox-table" id="functionele-beoordeling"><h2>Functionele beoordeling</h2>
<p class="sandbox-muted">Alleen geregistreerde beoordelingen van de actieve sandboxversie tellen mee. Dit overzicht is geen ontwikkelplanning of technische releasegoedkeuring.</p>
<?php if ($overview===null): ?>
<p role="status">Actuele beoordelingen zijn niet beschikbaar. De release of acceptatieregistratie kan niet worden bevestigd.</p>
<?php else: ?>
<div class="sandbox-kpis">
<?php foreach (['passed'=>'Goedgekeurd','failed'=>'Afgekeurd','retest'=>'Opnieuw beoordelen','pending'=>'Nog te beoordelen'] as $key=>$label): ?>
<div><small><?= $h($label) ?></small><strong><?= $h($overview['totals'][$key]) ?></strong></div>
<?php endforeach; ?>
</div>
<table><thead><tr><th>Onderdeel</th><th>Status</th><th>Beoordelingen</th><th>Actie</th></tr></thead><tbody>
<?php foreach ($overview['modules'] as $name=>$module): ?>
<tr><td><?= $h($name==='Oplevering en snagging'?'Oplevering en restpunten':$name) ?></td><td><?= $h($module['status']) ?></td>
<td><?= $h($module['counts']['passed']) ?> / <?= $h($module['total']) ?><progress value="<?= $h($module['counts']['passed']) ?>" max="<?= $h(max(1,$module['total'])) ?>"></progress></td>
<td><a href="/office-test/instellingen/ontwikkelen?module=<?= $h(rawurlencode($name)) ?>#beoordelen">Beoordelen</a></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</section>
<?php if ($selectedModule!==null&&$overview!==null&&$release!==null): ?>
<section class="sandbox-card" id="beoordelen"><h2>Beoordelen · <?= $h($selectedModule) ?></h2>
<p>Beoordeling geldt uitsluitend voor de actieve Sandboxversie. Afkeuren vereist een toelichting.</p>
<?php foreach ($catalog[$selectedModule] as $key=>$label): 
    $row=$acceptance->latest($selectedModule,$key,$release);
    $status=$row['status']??'pending';
    $csrf=hash_hmac('sha256','cc-module-acceptance-v1:'.$release.':'.$selectedModule.':'.$key,$operator->sessionId);
?>
<form method="post" action="/office-test/instellingen/ontwikkelen?module=<?= $h(rawurlencode($selectedModule)) ?>" style="border-top:1px solid #8794a2;padding:12px 0">
<h3><?= $h($label) ?></h3>
<input type="hidden" name="release" value="<?= $h($release) ?>">
<input type="hidden" name="test" value="<?= $h($key) ?>">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<label>Status <select name="status"><?php foreach (['pending'=>'Nog te testen','passed'=>'Goedgekeurd','failed'=>'Afgekeurd','retest'=>'Hertest vereist'] as $value=>$title): ?><option value="<?= $h($value) ?>"<?= $status===$value?' selected':'' ?>><?= $h($title) ?></option><?php endforeach; ?></select></label>
<label style="display:block;margin:10px 0">Toelichting<textarea name="notes" maxlength="8000" style="display:block;width:100%;box-sizing:border-box"><?= $h($row['notes']??'') ?></textarea></label>
<button class="sandbox-button" type="submit">Beoordeling opslaan</button>
</form>
<?php endforeach; ?>
<p><a href="/office-test/instellingen/acceptatie?module=<?= $h(rawurlencode($selectedModule)) ?>">Uitgebreide technische acceptatie</a></p>
</section>
<?php endif; ?>
<section class="sandbox-card" id="releasevoorbereiding"><h2>Release voorbereiden</h2>
<p>Dit overzicht hoort bij de actieve sandboxversie. Het verandert niets aan productie.</p>
<?php if ($evidence===null): ?>
<p role="status">Release-informatie ontbreekt. Publiceren is niet mogelijk.</p>
<?php else: ?>
<div class="sandbox-release-table"><table><thead><tr><th>Controle</th><th>Status</th><th>Toelichting</th></tr></thead><tbody>
<?php foreach ($evidence['gates'] as $gate): ?>
<tr><td><?= $h($gate['label']) ?></td><td><strong><?= $h(['confirmed'=>'Bevestigd','blocked'=>'Geblokkeerd','unverified'=>'Nog niet bevestigd'][$gate['status']]) ?></strong></td><td><?= $h($gate['detail']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<p><a class="sandbox-button" href="?export=release-evidence">Controleoverzicht exporteren</a></p>
<p class="sandbox-muted">Export voor beheer; geen publicatiepakket of toestemming. De actuele gegevens worden bij een volgende controle opnieuw gelezen.</p>
<?php endif; ?>
<span class="sandbox-disabled">Vrijgeven naar productie · geblokkeerd</span>
</section>
<details class="sandbox-detail"><summary>Technisch beheer en release-informatie</summary>
<p>Actieve sandboxversie: <code><?= $h($release??'Niet bevestigd') ?></code></p>
<?php if ($evidence!==null): ?><p>Controle-identiteit: <code><?= $h($evidence['evidence_sha256']) ?></code></p><?php endif; ?>
<p>Actieve productieversie, technische ontwikkelvoortgang, CI en releasehistorie: nog niet gekoppeld. Publicatie en rollback blijven geblokkeerd totdat de releaseprocedure is gecontroleerd en vrijgegeven.</p>
<a href="/office-test/instellingen/systeemdiagnostiek">Systeemdiagnostiek openen</a>
</details>
</main></body></html>
