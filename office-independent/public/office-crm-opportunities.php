<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { header('Allow: GET'); http_response_code(405); exit; }
if (getenv('OFFICE_TEST_CRM_ENABLED') !== 'enabled' || getenv('OFFICE_CRM_AUTH_MODE') !== 'session_only' || getenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED') !== 'enabled') {
    http_response_code(503); exit('Deals zijn nog niet beschikbaar.');
}
$host=$_SERVER['HTTP_HOST']??'';
$allowed=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed==='' || !hash_equals($allowed,(string)$host) || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') { http_response_code(403); exit; }
try {
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    }
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
    $operator=$provider->currentOperator();
    if ($operator===null) { header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302); exit; }
    $active=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    if ($active->fetchColumn()===false) { http_response_code(403); exit('Geen CRM-toegang.'); }
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmFunnel.php';
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmFunnelViews.php';
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmOpportunityRepository.php';
    $openOnly=($_GET['scope']??'')==='open';
    if (($_GET['view']??'')==='offertes') {
        require_once dirname(__DIR__).'/src/Dashboard/OfficeCommercialKpis.php';
        $page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
        if (!is_int($page)) {http_response_code(400);exit('Ongeldige pagina.');}
        $quotes=\Brebo\Office\Dashboard\OfficeCommercialKpis::openQuotations($db,(string)$operator->operatorId,$page);
        $h=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Open offertes · CompanyControl</title><link rel="stylesheet" href="/office-test/crm/board.css"></head><body class="crm-worklist-page"><main><h1>Open offertes</h1><p><a href="/office-test/">Dashboard</a> · <a href="/office-test/crm/verkoopkansen">Alle deals</a></p>';
        if ($quotes===null) {
            echo '<p role="status">Offertebron niet beschikbaar.</p>';
        } else {
            echo '<p>'.$quotes['total'].' open offertes · één huidige versie per offerte</p>';
            if ($quotes['rows']===[]) echo '<p>Geen open offertes op deze pagina.</p>';
            else {
                echo '<table><thead><tr><th>Offerte</th><th>Deal</th><th>Status</th><th>Actie</th></tr></thead><tbody>';
                foreach ($quotes['rows'] as $row) {
                    $status=['draft'=>'Concept','approved'=>'Goedgekeurd','sent'=>'Verzonden'][$row['status']]??'Onbekend';
                    echo '<tr><td>'.$h($row['title']).'</td><td>'.$h($row['deal_title']).'</td><td>'.$h($status).'</td><td><a href="/office-test/crm/verkoopkansen/fase?id='.(int)$row['deal_id'].'&amp;tab=offertes">Open offerte</a></td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '<nav aria-label="Offertepagina">';
            if ($page>1) echo '<a href="/office-test/crm/verkoopkansen?view=offertes&amp;page='.($page-1).'">← Vorige</a> ';
            if ($page*$quotes['page_size']<$quotes['total']) echo '<a href="/office-test/crm/verkoopkansen?view=offertes&amp;page='.($page+1).'">Volgende →</a>';
            echo '</nav>';
        }
        echo '</main></body></html>';exit;
    }
    $repo=new \Brebo\Office\Crm\OfficeCrmOpportunityRepository($db);
    $items=$repo->listForViews($openOnly,(int)$operator->operatorId);
    $openCount=$openOnly?$repo->countOpen((int)$operator->operatorId):null;
} catch (Throwable $e) { http_response_code(503); exit('Deals tijdelijk niet beschikbaar.'); }
if (session_status()!==PHP_SESSION_ACTIVE) {
    session_name('BREBO_CRM_OPPORTUNITY_FORM');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) { http_response_code(503); exit('Formuliersessie niet beschikbaar.'); }
}
if (!isset($_SESSION['crm_opportunity_csrf'])) $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
$calcEnabled=$operator->canEditCrm
    && getenv('OFFICE_CALC_CRM_DRAFT_LAUNCH_ENABLED')==='enabled'
    && getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled';
$view=\Brebo\Office\Crm\OfficeCrmFunnel::normalizeView((string)($_GET['view']??'list'));
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Deals · BREBO Office</title><link rel="stylesheet" href="/office-test/crm/board.css"></head><body class="crm-worklist-page"><main><h1>Deals</h1><p><a href="/office-test/crm/verkoopkansen/nieuw">Nieuwe deal</a></p><p>Van prospect naar offerte en opdracht. Opnamen zijn optioneel.</p>';
if ($openOnly) echo '<p>'.(int)$openCount.' open deals · <a href="/office-test/crm/verkoopkansen">Alle deals</a></p>';
if ($openOnly && $openCount>count($items)) echo '<p role="status">De eerste '.count($items).' open deals worden getoond.</p>';
if (!$calcEnabled && $operator->canEditCrm) echo '<p role="status">Calculatie vanuit Deals is nog niet geactiveerd op Office-test. De Deals blijven beschikbaar; projectaanmaak wordt hierdoor niet gestart.</p>';
echo '<div class="crm-board-toolbar"><label for="crm-board-search">Zoek deals <input id="crm-board-search" type="search" placeholder="Zoek op relatie of actie" autocomplete="off"></label><label for="crm-board-stage">Fase <select id="crm-board-stage"><option value="">Alle fasen</option>'; foreach (\Brebo\Office\Crm\OfficeCrmFunnel::STAGES as $stage=>$label) echo '<option value="'.htmlspecialchars((string)$stage,ENT_QUOTES,'UTF-8').'">'.htmlspecialchars((string)$label,ENT_QUOTES,'UTF-8').'</option>'; echo '</select></label><span id="crm-board-count" aria-live="polite"></span></div>';
echo '<div id="crm-kanban-drag" data-csrf="'.htmlspecialchars((string)$_SESSION['crm_opportunity_csrf'],ENT_QUOTES,'UTF-8').'">';
echo \Brebo\Office\Crm\OfficeCrmFunnelViews::render($items,$view,'/office-test/crm/verkoopkansen',$calcEnabled,$openOnly);
echo '</div><p id="crm-drag-feedback" role="status" aria-live="polite"></p><script src="/office-test/crm/verkoopkansen/drag.js" defer></script>';
echo '</main></body></html>';
