<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\OfficeNavigation;
use Brebo\Office\Marketing\OfficeMarketingAvailability;
use Brebo\Office\Marketing\OfficeMarketingLayout;
use Brebo\Office\Marketing\OfficeMarketingWorkspaceReadModel;
use Brebo\Office\Marketing\OfficeMarketingWorkspaceView;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET'); http_response_code(405); exit;
}
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAvailability.php';
if (!OfficeMarketingAvailability::enabled()) {
    http_response_code(503); exit('Marketing is niet beschikbaar.');
}
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
$allowed = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed === '' || !hash_equals($allowed, $host)
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403); exit;
}
try {
    foreach (['OfficeMount.php', 'OfficeNavigation.php', 'WebsiteCrmOperatorContext.php',
        'WebsiteCrmOperatorSessionProviderInterface.php', 'WebsiteOfficeCrmSessionRepository.php',
        'WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    }
    foreach (['OfficeMarketingWorkspaceReadModel.php', 'OfficeMarketingWorkspaceView.php', 'OfficeMarketingLayout.php'] as $file) {
        require_once dirname(__DIR__).'/src/Marketing/'.$file;
    }
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $provider->currentOperator();
    if ($operator === null) {
        header('Location: '.OfficeMount::route('inloggen'), true, 302); exit;
    }
    // Same company-wide CRM read access as the existing lead workspace.
    // Writes remain in their existing controllers and recheck permissions there.
    $active = $db->prepare('SELECT can_edit_crm FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    $canEdit = $active->fetchColumn();
    if ($canEdit === false) { http_response_code(403); exit('Geen CRM-toegang.'); }

    $textFilter = static function (string $name, int $maxLength): ?string {
        if (!array_key_exists($name, $_GET) || $_GET[$name] === '') return null;
        if (!is_string($_GET[$name]) || !mb_check_encoding($_GET[$name], 'UTF-8')
            || mb_strlen($_GET[$name], 'UTF-8') > $maxLength
            || preg_match('/[\x00-\x1f\x7f]/', $_GET[$name])) {
            throw new InvalidArgumentException('Ongeldig filter.');
        }
        return $_GET[$name];
    };
    $rawYear = $textFilter('jaar', 4);
    $year = $rawYear === null
        ? (int)(new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y')
        : filter_var($rawYear, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 9998]]);
    if (!is_int($year)) throw new InvalidArgumentException('Ongeldig jaar.');
    $sourceCode = $textFilter('bron', 64);
    $campaign = $textFilter('campagne', 255);
    $sourceId = null;
    if ($sourceCode !== null) {
        $source = $db->prepare('SELECT id,code FROM office_crm_lead_sources WHERE code=?');
        $source->execute([$sourceCode]);
        $selectedSource = $source->fetch(PDO::FETCH_ASSOC);
        if ($selectedSource === false) throw new InvalidArgumentException('Onbekende bron.');
        $sourceId = (int)$selectedSource['id'];
        $sourceCode = (string)$selectedSource['code'];
    }
    $data = (new OfficeMarketingWorkspaceReadModel($db))->snapshot(
        $year, $sourceId, $campaign, OfficeMarketingAvailability::intakeAttributionReady()
    );
    $data['filters']['source_code'] = $sourceCode;
    $options = [
        'url' => static function (string $path, array $query = []): string {
            if (!preg_match('~^[a-z0-9/-]*$~D', $path)) throw new InvalidArgumentException('Ongeldige werkplekroute.');
            return OfficeMount::basePath().'/'.ltrim($path, '/')
                .($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        },
        'can_create_lead' => getenv('OFFICE_CRM_LEADS_WRITE_ENABLED') === 'enabled',
        'can_link_intake' => (int)$canEdit === 1 && OfficeMarketingAvailability::intakeLinkReady(),
        // The existing Deal detail route also requires its write feature gate
        // for GET. Keep that boundary until the Deal controller is separated.
        'deals_available' => getenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED') === 'enabled'
            && getenv('OFFICE_CRM_OPPORTUNITIES_WRITE_ENABLED') === 'enabled',
        'documents_available' => OfficeNavigation::routeAvailable('/office-test/documenten'),
        'projects_available' => getenv('OFFICE_NATIVE_PROJECTS_ENABLED') === 'enabled'
            && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') === 'enabled',
    ];
} catch (InvalidArgumentException $error) {
    http_response_code(400); exit('Controleer de gekozen filters.');
} catch (Throwable $error) {
    error_log('OFFICE_MARKETING_READ_FAILURE class='.get_class($error));
    http_response_code(503); exit('Marketinggegevens zijn tijdelijk niet beschikbaar.');
}
$h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Marketing | CompanyControl</title>
<link rel="stylesheet" href="<?= $h(OfficeMount::basePath().OfficeMarketingLayout::assetPath('office-marketing.css')) ?>">
</head><body><?= OfficeMarketingWorkspaceView::render($data, $options) ?></body></html>
