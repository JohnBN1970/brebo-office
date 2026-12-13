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
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
if (($_SERVER['REQUEST_METHOD']??'')!=='GET') {header('Allow: GET');http_response_code(405);exit;}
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
if ($release!==null) {
    try {
        $catalog=require $src.'/Approval/office-test-module-acceptance-catalog.php';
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
<section class="sandbox-card"><h2>2. Testen en verbeteren</h2><p>Open de bestaande functionele beoordelingen. Geef akkoord of leg een opmerking vast.</p><a class="sandbox-button" href="/office-test/instellingen/acceptatie">Beoordelen</a></section>
<section class="sandbox-card"><h2>4. Innovatie</h2><p>Leg product-, materiaal-, proces- en bedrijfsverbeteringen vast en volg de beoordeling.</p><?php if (getenv('OFFICE_TEST_INNOVATION_IDEAS_ENABLED')==='enabled'): ?><a class="sandbox-button" href="/office-test/ideeenbus">Ideeënbus openen</a><?php else: ?><span class="sandbox-disabled">Ideeënbus · aansluiting nog niet geactiveerd</span><?php endif; ?></section>
<section class="sandbox-card"><h2>3. Publiceren</h2><p>Controleer wat nog nodig is om deze versie veilig vrij te geven.</p><a class="sandbox-button" href="#releasevoorbereiding">Release voorbereiden</a></section>
</div>
<section class="sandbox-table"><h2>Functionele beoordeling</h2>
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
<td><a href="/office-test/instellingen/acceptatie?module=<?= $h(rawurlencode($name)) ?>">Beoordelen</a></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</section>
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
