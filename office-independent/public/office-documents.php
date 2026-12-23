<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\OfficeNavigation;
use Brebo\Office\Project\OfficeNativeProjectAccess;

// Navigation into existing authorized dossiers; no second document store.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET'); http_response_code(405); exit;
}
if (getenv('OFFICE_BASE_PATH') !== '/office-test') {
    http_response_code(404); exit;
}
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowedHost) || $allowedHost === ''
    || !hash_equals($allowedHost, (string)($_SERVER['HTTP_HOST'] ?? ''))
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403); exit;
}
try {
    foreach (['OfficeMount.php', 'OfficeNavigation.php', 'WebsiteCrmOperatorContext.php',
        'WebsiteCrmOperatorSessionProviderInterface.php', 'WebsiteOfficeCrmSessionRepository.php',
        'WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    }
    require_once dirname(__DIR__).'/src/Project/OfficeNativeProjectAccess.php';
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $operator = (new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
    ))->currentOperator();
    if ($operator === null) {
        header('Location: '.OfficeMount::route('inloggen'), true, 302); exit;
    }
    $positiveId = static function (string $key): ?int {
        if (!array_key_exists($key, $_GET) || $_GET[$key] === '') return null;
        $id = filter_var($_GET[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($id)) throw new InvalidArgumentException('Ongeldige dossierselectie.');
        return $id;
    };
    $projectId = $positiveId('project_id');
    $buildingId = $positiveId('building_id');
    $opportunityId = $positiveId('opportunity_id');
    $query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if (strlen($query) > 120 || (isset($_GET['q']) && !is_string($_GET['q']))) {
        throw new InvalidArgumentException('Ongeldige zoekopdracht.');
    }
    $reportView = ($_GET['view'] ?? '') === 'reports';
    $managerView = ($_GET['view'] ?? '') === 'projectmanager';
    $newDocument = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/office-test/documenten/nieuw';
    $unconnectedContext = null;
    foreach (['organization_id', 'contact_id', 'person_id', 'brebo_id'] as $key) {
        if (array_key_exists($key, $_GET)) {
            if (!is_string($_GET[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/D', $_GET[$key])) {
                throw new InvalidArgumentException('Ongeldige dossierselectie.');
            }
            $unconnectedContext = $key;
        }
    }
    $crmDeal = null;
    $crmContract = [];
    $crmCanWrite = false;
    $documentsCsrf = null;
    $documentsNotice = null;
    if ($opportunityId !== null) {
        if ($unconnectedContext !== null) {
            http_response_code(404); exit('CRM-deal niet beschikbaar.');
        }
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmDocumentContextAccess.php';
        require_once dirname(__DIR__).'/src/Crm/OfficeDealContract.php';
        $documentAccess = new \Brebo\Office\Crm\OfficeCrmDocumentContextAccess($db);
        $documentAccess->contextsForOpportunity(
            (int)$operator->operatorId,$opportunityId,'read'
        );

        try {
            $documentAccess->contextsForOpportunity(
                (int)$operator->operatorId,$opportunityId,'upload'
            );
            $crmCanWrite = true;
        } catch (\RuntimeException $denied) {
            $crmCanWrite = false;
        }
        $dealQuery=$db->prepare('SELECT o.id,o.title,o.stage,o.status,o.revision,o.relation_id,o.currency,r.display_name AS relation_name
            FROM office_crm_opportunities o JOIN office_crm_relations r ON r.id=o.relation_id WHERE o.id=? LIMIT 1');
        $dealQuery->execute([$opportunityId]);
        $crmDeal=$dealQuery->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($crmDeal===null) { http_response_code(404); exit('CRM-deal niet gevonden.'); }
        if (session_status()!==PHP_SESSION_ACTIVE) {
            session_name('BREBO_DOCUMENTS_FORM');
            session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/documenten','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
            if (!session_start()) { http_response_code(503); exit('Documentensessie niet beschikbaar.'); }
        }
        if (!isset($_SESSION['documents_csrf'])) $_SESSION['documents_csrf']=bin2hex(random_bytes(32));
        $documentsCsrf=(string)$_SESSION['documents_csrf'];
        $documentsNotice=is_string($_SESSION['documents_notice']??null)?$_SESSION['documents_notice']:null;
        $documentsExtractedText=is_string($_SESSION['documents_extracted_text']??null)?$_SESSION['documents_extracted_text']:null;
        unset($_SESSION['documents_notice'],$_SESSION['documents_extracted_text']);
        $crmContract=(new \Brebo\Office\Crm\OfficeDealContract($db))->latest($opportunityId);
    }
    $nativeReady = getenv('OFFICE_NATIVE_PROJECTS_ENABLED') === 'enabled'
        && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') === 'enabled';
    $project = null;
    $building = null;
    $projects = [];
    $linkedBuildings = [];
    if ($nativeReady && $unconnectedContext === null && $opportunityId === null) {
        $access = new OfficeNativeProjectAccess($db);
        if ($projectId !== null) {
            if (!$access->canRead($operator->operatorId, $projectId)) {
                http_response_code(404); exit('Project niet gevonden.');
            }
            $statement = $db->prepare('SELECT id, code, title FROM office_projects WHERE id = ?');
            $statement->execute([$projectId]);
            $project = $statement->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($project === null) { http_response_code(404); exit('Project niet gevonden.'); }
        }
        if ($buildingId !== null) {
            // The same membership/register boundaries as the building dossier.
            $grant = getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED') === 'enabled'
                ? " OR EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=:grant_actor)" : '';
            $statement = $db->prepare("SELECT b.id,b.building_name,b.street_address,b.city
                FROM office_buildings b WHERE b.id=:building AND b.active=1 AND (
                EXISTS (SELECT 1 FROM office_project_buildings pb
                    JOIN office_project_memberships m ON m.project_id=pb.project_id
                    WHERE pb.building_id=b.id AND m.operator_id=:actor AND m.permission IN ('read','manage'))".$grant.')');
            $args = [':building' => $buildingId, ':actor' => $operator->operatorId];
            if ($grant !== '') $args[':grant_actor'] = $operator->operatorId;
            $statement->execute($args);
            $building = $statement->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($building === null) { http_response_code(404); exit('Gebouw niet gevonden.'); }
            if ($projectId !== null) {
                $link = $db->prepare('SELECT 1 FROM office_project_buildings WHERE project_id=? AND building_id=?');
                $link->execute([$projectId, $buildingId]);
                if (!$link->fetchColumn()) { http_response_code(404); exit('Dossier niet gevonden.'); }
            }
        }
        if ($project !== null) {
            $statement = $db->prepare('SELECT DISTINCT b.id,b.building_name,b.street_address,b.city
                FROM office_buildings b JOIN office_project_buildings pb ON pb.building_id=b.id
                WHERE pb.project_id=? ORDER BY b.building_name,b.id');
            $statement->execute([$projectId]);
            $linkedBuildings = $statement->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $sql = "SELECT DISTINCT p.id,p.code,p.title FROM office_projects p
                JOIN office_project_memberships m ON m.project_id=p.id
                JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                WHERE m.operator_id=:actor AND m.permission IN ('read','manage')";
            $args = [':actor' => $operator->operatorId];
            if ($buildingId !== null) {
                $sql .= ' AND EXISTS (SELECT 1 FROM office_project_buildings pb WHERE pb.project_id=p.id AND pb.building_id=:building)';
                $args[':building'] = $buildingId;
            }
            if ($query !== '') {
                $sql .= " AND (p.title LIKE :title OR p.code LIKE :code)";
                $args[':title'] = '%'.$query.'%';
                $args[':code'] = '%'.$query.'%';
            }
            $statement = $db->prepare($sql.' ORDER BY p.title,p.id LIMIT 100');
            $statement->execute($args);
            $projects = $statement->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (InvalidArgumentException $error) {
    http_response_code(400); exit($error->getMessage());
} catch (Throwable $error) {
    error_log('Office documents: '.get_class($error));
    http_response_code(503); exit('Documenten tijdelijk niet beschikbaar.');
}
$e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$reportReady = OfficeNavigation::reportStudioVisible();
$managerReady = OfficeNavigation::projectManagerVisible();
if ($managerView && (!$nativeReady || !$managerReady)) {
    http_response_code(404); exit('Projectmanager is nog niet beschikbaar.');
}
if ($managerView && $unconnectedContext !== null) {
    http_response_code(400); exit('Kies een project voor Projectmanager.');
}
// Reuse the authorized project picker; the real editor rechecks its own ACL.
$managerUrl = static fn(int $id): string => '/office-test/projecten/projectmanager?id='.$id;
if ($managerView && $project !== null) {
    header('Location: '.$managerUrl($projectId), true, 302); exit;
}
$title = $managerView ? 'Projectmanager' : ($reportView ? 'Rapportages' : 'Documenten');
$scope = $managerView ? ['view' => 'projectmanager'] : ($reportView ? ['view' => 'reports'] : []);
if ($buildingId !== null) $scope['building_id'] = $buildingId;
$documentUrl = static fn(int $id): string => OfficeMount::route('documenten', $scope + ['project_id' => $id]);
$reportUrl = static fn(int $id): string => '/office-test/rapportagestudio?context=project&id='.$id;
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $e($title) ?> · CompanyControl</title>
<link rel="stylesheet" href="/office-test/assets/office-documents.css"></head>
<body class="office-documents"><main>
<nav class="document-breadcrumbs" aria-label="Dossierlocatie">
<a href="/office-test/">Mijn werkplek</a>
<?php if ($building !== null): ?><a href="/office-test/gebouwen?id=<?= (int)$building['id'] ?>"><?= $e($building['building_name']) ?></a><?php endif ?>
<?php if ($project !== null): ?><a href="<?= $e(OfficeMount::route('projecten/detail', ['id' => $projectId])) ?>"><?= $e($project['title']) ?></a><?php endif ?>
<span aria-current="page"><?= $e($title) ?></span>
</nav>
<header><h1><?= $e($title) ?></h1>
<p><?= $managerView ? 'Kies een toegankelijk project om Projectmanager te openen.' : ($project !== null ? 'Documenten, rapportages en bijlagen bij dit project.' : 'Open het juiste dossier om documenten en rapportages te bekijken of aan te maken.') ?></p></header>
<?php if ($unconnectedContext !== null): ?>
<section role="status"><h2>Documenten bij dit onderdeel</h2>
<p>Documenten aanmaken voor <?= $unconnectedContext === 'person_id' ? 'medewerkers' : 'relaties en de organisatie' ?> is nog niet aangesloten. Er is niets opgeslagen.</p>
<p><a href="<?= $unconnectedContext === 'person_id' ? '/office-test/personeel/medewerkers' : '/office-test/crm/relaties' ?>">Terug naar het onderdeel</a></p></section>
<?php elseif ($crmDeal !== null): ?>
<section class="document-context">
<h2><?= $e($crmDeal['title']) ?></h2>
<p class="document-muted">Deal #<?= (int)$crmDeal['id'] ?> · <?= $e($crmDeal['relation_name']) ?> · <?= $e($crmDeal['stage']) ?></p>
<p>Contracten worden uitsluitend via Documenten geregistreerd. Het document wordt gekoppeld aan deze deal en de opdrachtgever.</p>
<?php if ($documentsNotice !== null): ?><p role="status"><?= $e($documentsNotice) ?></p><?php endif ?>
<?php if (!empty($documentsExtractedText)): ?>
<details class="document-extraction-review" open>
<summary>Uitgelezen contracttekst controleren</summary>
<p>Dit is de tekst die de herkenningsdienst uit de PDF heeft teruggegeven. Controleer de voorgestelde velden aan de hand van de oorspronkelijke overeenkomst.</p>
<textarea rows="16" readonly aria-label="Uitgelezen contracttekst"><?= $e($documentsExtractedText) ?></textarea>
</details>
<?php endif ?>
<?php if (!empty($crmContract['confirmed'])): ?>
<p role="status">De contractregistratie is bevestigd. Fase: gegund.</p>
<?php elseif (!$crmCanWrite): ?>
<p role="status">U heeft uitsluitend leesrechten voor deze contractregistratie.</p>
<?php else: ?>
<form method="post" enctype="multipart/form-data" action="/office-test/documenten/crm-overeenkomst" class="document-search">
<input type="hidden" name="csrf" value="<?= $e($documentsCsrf) ?>">
<input type="hidden" name="action" value="save_draft">
<input type="hidden" name="opportunity_id" value="<?= (int)$crmDeal['id'] ?>">
<input type="hidden" name="revision" value="<?= (int)$crmDeal['revision'] ?>">
<label>Overeenkomst (PDF)<input type="file" name="agreement_pdf" accept="application/pdf" required></label>
<label>Contractnummer<input name="reference" maxlength="100" value="<?= $e($crmContract['reference'] ?? '') ?>"></label>
<label>Contractbedrag exclusief btw<input name="amount" inputmode="decimal" maxlength="18" value="<?= $e($crmContract['amount'] ?? '') ?>" required></label>
<label>Contractdatum<input type="date" name="date" value="<?= $e($crmContract['date'] ?? '') ?>" required></label>
<label>Startdatum<input type="date" name="start" value="<?= $e($crmContract['start'] ?? '') ?>"></label>
<label>Einddatum<input type="date" name="end" value="<?= $e($crmContract['end'] ?? '') ?>"></label>
<label>Contractvoorwaarden<textarea name="terms" maxlength="2000"><?= $e($crmContract['terms'] ?? '') ?></textarea></label>
<button type="submit">Overeenkomst opslaan in Documenten</button>
</form>
<?php if (!empty($crmContract['document'])): ?>
<section><h3>Contract bevestigen</h3>
<p>Document #<?= (int)$crmContract['document'] ?> is geregistreerd en gekoppeld. Controleer de gegevens voordat de deal wordt gegund.</p>
<form method="post" action="/office-test/documenten/crm-overeenkomst" class="document-search">
<input type="hidden" name="csrf" value="<?= $e($documentsCsrf) ?>">
<input type="hidden" name="action" value="confirm_contract">
<input type="hidden" name="opportunity_id" value="<?= (int)$crmDeal['id'] ?>">
<input type="hidden" name="revision" value="<?= (int)$crmDeal['revision'] ?>">
<input type="hidden" name="reference" value="<?= $e($crmContract['reference'] ?? '') ?>">
<input type="hidden" name="amount" value="<?= $e($crmContract['amount'] ?? '') ?>">
<input type="hidden" name="date" value="<?= $e($crmContract['date'] ?? '') ?>">
<input type="hidden" name="start" value="<?= $e($crmContract['start'] ?? '') ?>">
<input type="hidden" name="end" value="<?= $e($crmContract['end'] ?? '') ?>">
<input type="hidden" name="terms" value="<?= $e($crmContract['terms'] ?? '') ?>">
<input type="hidden" name="confirmed" value="1">
<button type="submit">Contract bevestigen en deal gunnen</button>
</form>
</section>
<?php endif ?>
<?php endif ?>
</section>
<p><a href="/office-test/crm/verkoopkansen/fase?id=<?= (int)$crmDeal['id'] ?>">Terug naar deal</a></p>
<?php elseif (!$nativeReady): ?>
<section role="status"><p>Projectdossiers zijn nog niet beschikbaar.</p></section>
<?php elseif ($project !== null): ?>
<section class="document-context"><h2><?= $e($project['title']) ?></h2>
<p class="document-muted">Project <?= $e($project['code']) ?></p>
<?php if ($linkedBuildings !== []): ?>
<ul class="document-building-links" aria-label="Gebouwen bij dit project">
<?php foreach ($linkedBuildings as $linkedBuilding): ?>
<li><a href="/office-test/gebouwen?id=<?= (int)$linkedBuilding['id'] ?>"><?= $e($linkedBuilding['building_name']) ?></a><span><?= $e(trim($linkedBuilding['street_address'].' '.$linkedBuilding['city'])) ?></span></li>
<?php endforeach ?></ul>
<?php else: ?><p class="document-muted">Nog geen gebouw gekoppeld. Gebouwen beheren kan vanuit het projectdossier.</p><?php endif ?>
</section>
<div class="document-destinations">
<section><h2>Rapportages</h2>
<?php if ($reportReady): ?>
<p>Rapporten bekijken, een sjabloon kiezen en een nieuwe rapportage maken in Rapportagestudio.</p>
<a class="document-action" href="<?= $e($reportUrl($projectId)) ?>"><?= $newDocument ? 'Rapportage maken of openen' : 'Rapportages openen' ?></a>
<?php else: ?><p role="status">Rapportagestudio is voor deze omgeving nog niet beschikbaar.</p><?php endif ?>
</section>
<section><h2>Projectdossier</h2><p>Werkvoorbereiding, werkbegroting, planning en uitvoering in hetzelfde dossier.</p>
<a class="document-action" href="<?= $e(OfficeMount::route('projecten/detail', ['id' => $projectId, 'tab'=>'dossier'])) ?>">Projectdossier openen</a></section>
<?php if ($managerReady): ?>
<section><h2>Projectbegeleiding</h2><p>Vergaderingen, offertechecks, toezicht, oplevering en de bijbehorende bestanden.</p>
<a class="document-action" href="/office-test/projecten/projectmanager?id=<?= (int)$projectId ?>">Projectmanager openen</a></section>
<?php endif ?>
</div>
<p><a href="<?= $e(OfficeMount::route('documenten', $scope)) ?>">Ander project kiezen</a></p>
<?php else: ?>
<section><h2><?= $building !== null ? 'Projecten bij '.$e($building['building_name']) : 'Kies het project' ?></h2>
<form method="get" action="/office-test/documenten" class="document-search">
<?php foreach ($scope as $name => $value): ?><input type="hidden" name="<?= $e($name) ?>" value="<?= $e($value) ?>"><?php endforeach ?>
<label>Zoek op projectnaam of code<input type="search" name="q" maxlength="120" value="<?= $e($query) ?>"></label>
<button type="submit">Zoeken</button>
<?php if ($query !== ''): ?><a href="<?= $e(OfficeMount::route('documenten', $scope)) ?>">Zoekopdracht wissen</a><?php endif ?>
</form>
<?php if ($projects === []): ?>
<p role="status"><?= $query !== '' ? 'Geen toegankelijke projecten gevonden voor deze zoekopdracht.' : ($building !== null ? 'Aan dit gebouw zijn nog geen projecten gekoppeld die je kunt openen.' : 'Er zijn nog geen projecten die je kunt openen.') ?></p>
<?php else: ?>
<div class="document-table"><table><thead><tr><th>Project</th><th>Code</th><th>Openen</th></tr></thead><tbody>
<?php foreach ($projects as $row): ?>
<tr><td><a href="<?= $e($managerView ? $managerUrl((int)$row['id']) : $documentUrl((int)$row['id'])) ?>"><?= $e($row['title']) ?></a></td><td><?= $e($row['code']) ?></td>
<td><?php if ($managerView): ?><a href="<?= $e($managerUrl((int)$row['id'])) ?>">Projectmanager openen</a><?php else: ?><a href="<?= $e($documentUrl((int)$row['id'])) ?>">Dossierdocumenten</a><?php if ($reportReady): ?> · <a href="<?= $e($reportUrl((int)$row['id'])) ?>">Rapportages</a><?php endif ?><?php endif ?></td></tr>
<?php endforeach ?></tbody></table></div>
<?php if (count($projects) === 100): ?><p class="document-muted">De eerste 100 projecten worden getoond. Verfijn de zoekopdracht om een ander project te vinden.</p><?php endif ?>
<?php endif ?>
</section>
<?php endif ?>
</main></body></html>
