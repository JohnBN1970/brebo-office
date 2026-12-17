<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Marketing\OfficeMarketingAccess;
use Brebo\Office\Marketing\OfficeMarketingAvailability;
use Brebo\Office\Marketing\OfficeMarketingContentDraft;
use Brebo\Office\Marketing\OfficeMarketingContentPrompt;
use Brebo\Office\Marketing\OfficeMarketingContentStore;
use Brebo\Office\Marketing\OfficeMarketingContentView;
use Brebo\Office\Marketing\OfficeMarketingLayout;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAvailability.php';
if (!OfficeMarketingAvailability::enabled()) { http_response_code(503); exit('Marketing is niet beschikbaar.'); }
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
$allowed = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed === '' || !hash_equals($allowed, $host)
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') { http_response_code(403); exit; }
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$routes = [
    '/office-test/marketing/content'=>'content', '/office-test/marketing/content/nieuw'=>'editor',
    '/office-test/marketing/content/bewerken'=>'editor', '/office-test/marketing/campagnes'=>'campaigns',
    '/office-test/marketing/websiteprojecten'=>'projects', '/office-test/marketing/12build'=>'twelvebuild',
    '/office-test/marketing/monitoring'=>'monitoring',
];
if (!is_string($path) || !isset($routes[$path])) { http_response_code(404); exit; }
$section = $routes[$path];
if ($section === 'content' && ($_GET['view'] ?? null) === 'jaarplan') $section = 'plan';
if ($method === 'POST' && !in_array($section, ['editor','monitoring','twelvebuild'], true)) { header('Allow: GET'); http_response_code(405); exit; }
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 160000) { http_response_code(413); exit('Het formulier is te groot.'); }

try {
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once dirname(__DIR__).'/src/Intake/'.$file;
    foreach (['OfficeMarketingAccess.php','OfficeMarketingLayout.php','OfficeMarketingContentDraft.php',
        'OfficeMarketingContentPrompt.php','OfficeMarketingContentPreview.php','OfficeMarketingContentStore.php',
        'OfficeMarketingContentView.php'] as $file) require_once dirname(__DIR__).'/src/Marketing/'.$file;
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $provider->currentOperator();
    if ($operator === null) { header('Location: '.OfficeMount::route('inloggen'), true, 302); exit; }
    // Same active-account read boundary as the existing Marketing/CRM workspace.
    // Own-input previews and the fixed public-site check do not persist business
    // records. Private content/review/AI additionally require explicit grants below.
    $active = $db->prepare('SELECT can_edit_crm FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    $canEditCrm = $active->fetchColumn();
    if ($canEditCrm === false) { http_response_code(403); exit('Geen Marketing-toegang.'); }
    $actor = (string)$operator->operatorId;
    $access = new OfficeMarketingAccess($db);
    $store = new OfficeMarketingContentStore($db, $access->allows(...));
    $storageReady = OfficeMarketingAvailability::contentStorageReady($db);
    $canRead = $access->allows($actor, 'read');
    $canEdit = $access->allows($actor, 'edit');
    $canReview = $access->allows($actor, 'review');
    if ($section === 'plan' && !$canRead) { http_response_code(403); exit('Geen toegang tot interne jaarplannen.'); }
    $url = static function (string $route, array $query = []): string {
        if (!preg_match('~^[a-z0-9/-]*$~D', $route)) throw new InvalidArgumentException('Ongeldige route.');
        return OfficeMount::basePath().'/'.ltrim($route, '/').($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    };
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('COMPANYCONTROL_MARKETING');
        session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/marketing','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
        if (!session_start()) throw new RuntimeException('marketing_session_unavailable');
    }
    if (($_SESSION['marketing_actor'] ?? null) !== $actor) {
        session_regenerate_id(true);
        $_SESSION = ['marketing_actor'=>$actor];
    }
    if (!is_string($_SESSION['marketing_csrf'] ?? null)) $_SESSION['marketing_csrf'] = bin2hex(random_bytes(32));
    $csrf = $_SESSION['marketing_csrf'];
    if ($method === 'POST' && (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf']))) {
        http_response_code(403); exit('Ongeldige formulierbeveiliging. Herlaad het formulier.');
    }
    $options = ['url'=>$url,'csrf'=>$csrf,'actor'=>$actor,'storage_ready'=>$storageReady,
        'can_read'=>$canRead,'can_edit'=>$canEdit,'can_review'=>$canReview,'projects'=>$access->projects($actor)];
    $content = '';
    if ($section === 'twelvebuild') {
        foreach (['OfficeMarketingTwelveBuildReadModel.php','OfficeMarketingTwelveBuildView.php','OfficeMarketingTwelveBuildSyncProjection.php','OfficeMarketingTwelveBuildRelationCandidates.php'] as $file) require_once dirname(__DIR__).'/src/Marketing/'.$file;
        require_once dirname(__DIR__).'/src/Integrations/TwelveBuild/OfficeTwelveBuildReviewHandoff.php';
        require_once dirname(__DIR__).'/src/Intake/OfficeDisciplineCatalog.php';
        if (array_key_exists('aanvraag', $_GET)) {
            if ($method !== 'GET') { header('Allow: GET'); http_response_code(405); exit; }
            if (!$canRead) { http_response_code(403); exit('Geen toegang tot deze 12Build-aanvraag.'); }
            $externalId = $_GET['aanvraag'];
            if (!is_string($externalId) || !preg_match('/^[1-9][0-9]{0,127}$/D', $externalId)) {
                http_response_code(400); exit('Ongeldige aanvraagreferentie.');
            }
            $detail = (new \Brebo\Office\Marketing\OfficeMarketingTwelveBuildSyncProjection($db))
                ->detail($externalId, getenv('OFFICE_TWELVEBUILD_SYNC_SCHEMA_VERIFIED') === 'enabled');
            if ($detail['state'] === 'unavailable') { http_response_code(503); exit('12Build-aanvraag tijdelijk niet beschikbaar.'); }
            if ($detail['state'] === 'not_found') { http_response_code(404); exit('12Build-aanvraag niet gevonden.'); }
            $detail['linked_lead'] = (new \Brebo\Office\Marketing\OfficeMarketingTwelveBuildSyncProjection($db))
                ->autoLeadId($externalId, getenv('OFFICE_TWELVEBUILD_AUTO_LEADS_SCHEMA_VERIFIED') === 'enabled');
            $detail['lead_url'] = is_int($detail['linked_lead']) ? $url('crm/aanvragen/detail', ['id'=>$detail['linked_lead']]) : null;
            require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildDetails.php';
            $detail['source_detail'] = (new \Brebo\Office\Marketing\OfficeMarketingTwelveBuildDetails($db))
                ->snapshot($detail['row'], getenv('OFFICE_TWELVEBUILD_DETAILS_SCHEMA_VERIFIED') === 'enabled');
            $fileReady = getenv('OFFICE_TWELVEBUILD_FILE_DOWNLOAD_ENABLED') === 'enabled'
                && ($detail['source_detail']['state'] ?? null) === 'available' && $detail['cohort'] !== 'history';
            if ($fileReady) {
                require_once dirname(__DIR__).'/src/Integrations/TwelveBuild/TwelveBuildDocumentSelection.php';
                $detail['source_detail']['file_url'] = static fn(array $doc):string => $url('marketing/12build', [
                    'aanvraag'=>$externalId,'bestand'=>$doc['id'],'type'=>$doc['type'],
                ]);
            }
            if (array_key_exists('bestand', $_GET)) {
                if (!$fileReady) { http_response_code(503); exit('Bestandsinzage nog niet beschikbaar.'); }
                $fileId=$_GET['bestand'];$fileType=$_GET['type']??null;
                if(!is_string($fileId)||!is_string($fileType)
                    ||!\Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection::validId($fileId)
                    ||!\Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection::validType($fileType)){
                    http_response_code(400);exit('Ongeldige bestandsreferentie.');
                }
                $doc=\Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection::find($detail['source_detail']['payload'],$fileType,$fileId);
                if($doc===null){http_response_code(404);exit('Bestand niet gevonden bij deze aanvraag.');}
                require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildFileGateway.php';
                session_write_close();
                try {
                    $file=(new \Brebo\Office\Marketing\OfficeMarketingTwelveBuildFileGateway())->fetch($detail['row'],$doc);
                    if(!$access->allows($actor,'read')){fclose($file['stream']);http_response_code(403);exit('Geen toegang tot dit bestand.');}
                } catch (Throwable) { http_response_code(503);exit('Het bronbestand kon niet veilig worden opgehaald.'); }
                \Brebo\Office\Marketing\OfficeMarketingTwelveBuildFileGateway::emit($file);exit;
            }
            $content = \Brebo\Office\Marketing\OfficeMarketingTwelveBuildSyncProjection::renderDetail($detail, $url('marketing/12build'));
            $title = '12Build-aanvraag';
            $intro = 'Uitsluitend raadplegen. De bron blijft 12Build.';
        } else {
        $handoffAllowed = $canRead && $canReview && (int)$canEditCrm===1 && $operator->canEditCrm
            && getenv('OFFICE_TEST_TWELVEBUILD_AUTO_LEADS_ENABLED') !== 'enabled'
            && \Brebo\Office\Integrations\TwelveBuild\OfficeTwelveBuildReviewHandoff::enabled();
        if ($method==='POST') {
            if (!$handoffAllowed) { http_response_code(403); exit('Geen vrijgegeven beoordelings- en CRM-bewerkrecht.'); }
            if (($_POST['action']??null)!=='review_twelvebuild' || !is_string($_POST['external_id']??null)
                || !is_string($_POST['fingerprint']??null) || !is_array($_POST['disciplines']??null)
                || ($_POST['confirmed']??null)!=='yes') { http_response_code(400); exit('Controleer de bronaanvraag en beoordeling.'); }
            try {
                $intakeId=(new \Brebo\Office\Integrations\TwelveBuild\OfficeTwelveBuildReviewHandoff($db))
                    ->register($operator,$_POST['external_id'],$_POST['fingerprint'],$_POST['disciplines'],true);
            } catch (DomainException) {
                http_response_code(409); exit('Beoordeling geweigerd. Herlaad de actuele aanvraag en controleer de bestaande registratie.');
            }
            $_SESSION['marketing_csrf']=bin2hex(random_bytes(32));
            header('Location: '.$url('crm/aanvragen/intake-koppelen',['intake_id'=>$intakeId]),true,303); exit;
        }
        $snapshot = (new \Brebo\Office\Marketing\OfficeMarketingTwelveBuildReadModel($db))->snapshot(OfficeMarketingAvailability::intakeAttributionReady());
        // Provider staging contains external business data: explicit Marketing read grant required.
        // Never query the staging tables from an unauthorized or unverified runtime.
        $providerSync = $canRead
            ? (new \Brebo\Office\Marketing\OfficeMarketingTwelveBuildSyncProjection($db))->snapshot(
                getenv('OFFICE_TWELVEBUILD_SYNC_SCHEMA_VERIFIED') === 'enabled'
            ) : null;
        if (($providerSync['state'] ?? null) === 'synced') {
            $providerSync['relation_candidates'] = (new \Brebo\Office\Marketing\OfficeMarketingTwelveBuildRelationCandidates($db))
                ->forGroups($providerSync['groups'], getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED') === 'enabled');
            // Filter only the existing authorized, bounded snapshot; no additional provider query.
            $search=$_GET['zoeken']??'';
            $cohort=$_GET['groep']??'all';
            $providerSync['filter']=[
                'url'=>$url('marketing/12build'),
                'search'=>is_string($search)&&mb_check_encoding($search,'UTF-8')?mb_substr(trim($search),0,120,'UTF-8'):'',
                'cohort'=>is_string($cohort)&&in_array($cohort,['all','recent','archive','history'],true)?$cohort:'all',
            ];
        }
        if ($handoffAllowed && ($providerSync['state']??null)==='synced') {
            $catalog=\Brebo\Office\Intake\OfficeDisciplineCatalog::labels();
            $providerSync['handoff']=['csrf'=>$csrf,'url'=>$url('marketing/12build'),
                'disciplines'=>array_intersect_key($catalog,array_flip(\Brebo\Office\Intake\OfficeDisciplineCatalog::active()))];
        }
        $content = \Brebo\Office\Marketing\OfficeMarketingTwelveBuildView::render($snapshot, $options + [
            'provider_sync' => $providerSync,
            'can_link_intake'=>(int)$canEditCrm === 1 && OfficeMarketingAvailability::intakeLinkReady(),
        ]);
        $title = '12Build';
        $intro = 'Marketing beheert dit acquisitiekanaal. Ontvangen aanvragen worden beoordeeld en gecontroleerd aan CRM gekoppeld.';
        }
    } elseif ($section === 'monitoring') {
        foreach (['OfficeMarketingWebsiteMonitor.php','OfficeMarketingMonitoringView.php'] as $file) require_once dirname(__DIR__).'/src/Marketing/'.$file;
        $error = '';
        if ($method === 'POST') {
            if (($_POST['action'] ?? '') !== 'check') { http_response_code(400); exit('Ongeldige controleopdracht.'); }
            if ((int)($_SESSION['marketing_monitor_attempt'] ?? 0) > time() - 30) {
                http_response_code(429); $error = 'Wacht dertig seconden voordat je opnieuw controleert.';
            } else {
                $_SESSION['marketing_monitor_attempt'] = time();
                $_SESSION['marketing_monitor'] = (new \Brebo\Office\Marketing\OfficeMarketingWebsiteMonitor())->check();
            }
        }
        $content = \Brebo\Office\Marketing\OfficeMarketingMonitoringView::render($_SESSION['marketing_monitor'] ?? null, $options + ['error'=>$error]);
        $title = 'Websitecontrole';
        $intro = 'Controleer bereikbaarheid en de zichtbare SEO-basis van brebobv.nl. De controle heeft een eigen meetmoment.';
    } elseif ($section === 'editor') {
        $saved = null;
        $error = ''; $message = ''; $prompt = ''; $proposal = ''; $history = []; $revisionConflict = false;
        $id = bin2hex(random_bytes(16));
        $draft = OfficeMarketingContentDraft::validate([]);
        if ($path === '/office-test/marketing/content/bewerken') {
            if (!is_string($_GET['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $_GET['id'])) { http_response_code(400); exit('Ongeldig concept.'); }
            if (!$storageReady) { http_response_code(503); exit('Centrale conceptopslag is nog niet beschikbaar.'); }
            $id = $_GET['id'];
            $saved = $store->read($actor, $id);
            if ($saved === null) { http_response_code(404); exit('Concept niet gevonden.'); }
            $draft = $saved['draft'];
        } elseif ($method === 'GET') {
            $type = $_GET['type'] ?? 'website';
            if (!is_string($type) || !isset(OfficeMarketingContentView::TYPES[$type])) { http_response_code(400); exit('Ongeldig soort content.'); }
            if ($type === 'annual_plan' && !$canRead) { http_response_code(403); exit('Geen toegang tot interne jaarplannen.'); }
            if (isset($_GET['bron'])) {
                if (!$storageReady || !is_string($_GET['bron']) || !is_string($_GET['revisie'] ?? null)) throw new InvalidArgumentException('Ongeldige bronrevisie.');
                $source = $store->read($actor, $_GET['bron']);
                if ($source === null || $source['state'] !== 'approved' || (string)$source['revision'] !== $_GET['revisie']) {
                    http_response_code(409); exit('De gekozen bronrevisie is niet meer de huidige goedgekeurde inhoud.');
                }
                if ($type === 'annual_plan' || $source['draft']['content_type'] === 'annual_plan') { http_response_code(403); exit('Een intern jaarplan mag niet als publicatiebron worden hergebruikt.'); }
                $draft = $source['draft'];
                // Keep bounded source facts intact; a valid 20k-character article
                // must not be copied into the shorter 12k source-facts field.
                $draft['source_facts'] = $source['draft']['source_facts'];
                $draft['source_reference'] = 'CompanyControl Marketing '.$source['content_id'].' revisie '.$source['revision'].' SHA256 '.$source['content_hash'];
                $draft['title'] = $source['draft']['title'];
                $draft['scheduled_at'] = ''; $draft['start_date'] = ''; $draft['end_date'] = '';
                $message = 'De goedgekeurde bron is overgenomen als nieuw concept. Beoordeel de tekst opnieuw voor het gekozen kanaal.';
            }
            $draft['content_type'] = $type;
            if ($type === 'annual_plan') $draft = OfficeMarketingContentDraft::validate($draft);
            if (isset($_GET['project'])) {
                $project = filter_var($_GET['project'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if (!is_int($project) || !$access->canReadProject($actor, $project)) { http_response_code(403); exit('Geen toegang tot dit project.'); }
                $draft['project_id'] = $project;
            }
        }
        if ($method === 'POST') {
            $action = $_POST['action'] ?? '';
            if (!is_string($action) || !in_array($action, ['preview','prompt','export','import','save','ai','submit','approve','return','archive'], true)) throw new InvalidArgumentException('Ongeldige actie.');
            $postId = $_POST['content_id'] ?? '';
            $expected = filter_var($_POST['expected_revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
            if (!is_string($postId) || !preg_match('/^[a-f0-9]{32}$/D', $postId) || !is_int($expected)
                || ($saved !== null && !hash_equals($id, $postId))) throw new InvalidArgumentException('Ongeldige conceptrevisie.');
            $id = $postId;
            try {
                $savedPlan = ($saved['draft']['content_type'] ?? '') === 'annual_plan';
                $postedPlan = ($_POST['content_type'] ?? '') === 'annual_plan';
                if (($savedPlan || $postedPlan) && !$canRead) throw new DomainException('marketing_access_denied');
                if ($saved !== null && !in_array($action,['submit','approve','return','archive'],true) && $savedPlan !== $postedPlan) {
                    throw new DomainException('marketing_access_denied');
                }
                if (($savedPlan || $postedPlan) && in_array($action,['ai','prompt'],true)) throw new DomainException('marketing_access_denied');
                if (in_array($action, ['submit','approve','return','archive'], true)) {
                    if (!$storageReady || $saved === null) throw new RuntimeException('marketing_storage_unavailable');
                    if ($saved['revision'] !== $expected) throw new RuntimeException('marketing_revision_conflict');
                    if (!is_string($_POST['review_hash'] ?? null) || !hash_equals($saved['content_hash'], $_POST['review_hash'])) {
                        throw new InvalidArgumentException('De getoonde inhoud hoort niet bij deze beoordeling. Open de opgeslagen revisie opnieuw.');
                    }
                    $store->transition($actor, $id, $expected, $action, is_string($_POST['note'] ?? null) ? $_POST['note'] : '');
                    header('Location: '.$url('marketing/content/bewerken', ['id'=>$id]), true, 303); exit;
                }
                if ($action === 'import') {
                    if ($saved !== null || $expected !== 0) throw new InvalidArgumentException('Importeer als nieuw concept.');
                    $upload = $_FILES['draft_file'] ?? null;
                    if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK || (int)($upload['size'] ?? 0) > 140000
                        || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) throw new InvalidArgumentException('Kies een geldig CompanyControl-conceptbestand van maximaal 140 kB.');
                    try { $import = json_decode((string)file_get_contents($upload['tmp_name']), true, 32, JSON_THROW_ON_ERROR); }
                    catch (JsonException) { throw new InvalidArgumentException('Het bestand bevat geen geldig CompanyControl-concept.'); }
                    if (!is_array($import) || ($import['format'] ?? '') !== 'companycontrol-marketing-draft-v1' || !is_array($import['draft'] ?? null)) throw new InvalidArgumentException('Het bestand is geen CompanyControl-marketingconcept.');
                    if (($import['draft']['content_type'] ?? '') === 'annual_plan' && !$canRead) throw new DomainException('marketing_access_denied');
                    $draft = OfficeMarketingContentDraft::validate($import['draft']);
                    $message = 'Het bestand is geopend als nieuw, onopgeslagen concept. Goedkeuringen en publicatiestatus worden niet geïmporteerd.';
                } else $draft = OfficeMarketingContentDraft::validate($_POST);
                if ($draft['project_id'] !== null && !$access->canReadProject($actor, $draft['project_id'])) throw new DomainException('marketing_access_denied');
                // Preview/prompt must not silently give old text a fresh save or
                // review token. Download remains an export of one's own input.
                if ($saved !== null && $saved['revision'] !== $expected && $action !== 'export') throw new RuntimeException('marketing_revision_conflict');
                if ($action === 'save') {
                    if (!$storageReady) throw new RuntimeException('marketing_storage_unavailable');
                    $store->save($actor, $id, $expected, $draft);
                    header('Location: '.$url('marketing/content/bewerken', ['id'=>$id]), true, 303); exit;
                }
                if ($action === 'export') {
                    header('Content-Type: application/json; charset=utf-8');
                    header('Content-Disposition: attachment; filename="CompanyControl-marketing-concept.json"');
                    echo json_encode(['format'=>'companycontrol-marketing-draft-v1','exported_at'=>gmdate('c'),
                        'status'=>'concept','published'=>false,'draft'=>$draft], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                    exit;
                }
                if ($action === 'prompt') $prompt = OfficeMarketingContentPrompt::build($draft);
                if ($action === 'ai') {
                    if (!OfficeMarketingAvailability::aiReady() || !$access->allows($actor, 'ai', $draft['project_id'])
                        || !$access->allows($actor, 'edit', $draft['project_id'])) throw new DomainException('marketing_ai_unavailable');
                    if (($_POST['ai_context_confirmed'] ?? '') !== 'yes') throw new InvalidArgumentException('Bevestig welke feiten voor het AI-voorstel mogen worden gebruikt.');
                    require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAiClient.php';
                    $proposal = (new \Brebo\Office\Marketing\OfficeMarketingAiClient())->propose($actor, $draft)['text'];
                }
                if ($action === 'preview') $message = 'Voorbeeld en tekstcontrole bijgewerkt. De invoer is nog niet opgeslagen.';
            } catch (InvalidArgumentException $exception) {
                http_response_code(422);
                $error = $exception->getMessage();
                if (in_array($action, ['preview','prompt','export','save','ai'], true)) $draft = OfficeMarketingContentDraft::formValues($_POST);
            } catch (DomainException $exception) {
                http_response_code(403);
                $error = $exception->getMessage() === 'marketing_ai_unavailable'
                    ? 'De AI-koppeling of het vereiste Marketingrecht is nog niet beschikbaar.' : 'Deze actie is niet toegestaan voor dit marketingdossier.';
            } catch (RuntimeException $exception) {
                $code = $exception->getMessage();
                $revisionConflict = $code === 'marketing_revision_conflict';
                http_response_code($code === 'marketing_revision_conflict' ? 409 : 422);
                $error = match ($code) {
                    'marketing_revision_conflict'=>'Dit concept is intussen gewijzigd. De ingevoerde tekst is behouden. Download deze en heropen de laatste revisie voordat je opnieuw opslaat.',
                    'marketing_storage_unavailable'=>'Centrale opslag is nog niet beschikbaar. Download het concept om de invoer te bewaren.',
                    'marketing_self_review_denied'=>'De auteur kan de eigen tekst niet goedkeuren. Een andere bevoegde beoordelaar is nodig.',
                    'marketing_review_incomplete'=>'Vul de aangegeven onderdelen aan voordat deze inhoud beoordeeld kan worden.',
                    'marketing_review_note_required'=>'Geef een toelichting bij het terugsturen naar de redactie.',
                    'marketing_content_locked'=>'Dit concept is ter beoordeling of gearchiveerd. Bewerk eerst een vrijgegeven concept.',
                    default=>'De actie is niet bevestigd. De tekst is behouden; probeer opnieuw nadat de koppeling is gecontroleerd.',
                };
            }
        }
        if (($draft['content_type'] ?? '') === 'annual_plan' && !$canRead) { http_response_code(403); exit('Geen toegang tot interne jaarplannen.'); }
        if (is_int($draft['project_id']) && !$access->canReadProject($actor, $draft['project_id'])) { http_response_code(403); exit('Geen toegang tot dit project.'); }
        if ($saved !== null) $history = $store->history($actor, $id);
        $draftJson = json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hasUnsavedChanges = $saved !== null && (!is_string($draftJson) || !hash_equals($saved['content_hash'], hash('sha256', $draftJson)));
        $section = match ($draft['content_type']) { 'google_ads','social'=>'campaigns', 'website_project'=>'projects', 'annual_plan'=>'plan', default=>'content' };
        $projectContext = is_int($draft['project_id']) ? $draft['project_id'] : null;
        $planResults=null;
        if($section==='plan' && $saved!==null && $saved['state']==='approved' && !$hasUnsavedChanges && !$revisionConflict && $canRead) {
            require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAnnualPlanResults.php';
            $planResults=(new \Brebo\Office\Marketing\OfficeMarketingAnnualPlanResults($db))->measure($saved['draft'],
                OfficeMarketingAvailability::intakeAttributionReady(),getenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED')==='enabled');
        }
        $content = OfficeMarketingContentView::editor($draft, $options + [
            'plan_results'=>$planResults,
            'saved'=>$saved,'content_id'=>$id,'action_url'=>$url(ltrim(substr($path, strlen('/office-test/')), '/'), $saved === null ? [] : ['id'=>$id]),
            'can_save'=>$storageReady && $canEdit && !$revisionConflict, 'ai_ready'=>OfficeMarketingAvailability::aiReady() && $access->allows($actor, 'ai', $projectContext) && $canEdit && !$revisionConflict,
            'expected_revision'=>$expected ?? ($saved['revision'] ?? 0),'revision_conflict'=>$revisionConflict,'has_unsaved_changes'=>$hasUnsavedChanges,
            'error'=>$error,'message'=>$message,'prompt'=>$prompt,'proposal'=>$proposal,'history'=>$history,
        ]);
        $title = $section === 'plan' ? 'Intern marketingjaarplan' : 'Marketingredactie';
        $intro = $section === 'plan' ? 'Beheer strategie, begroting en planning. Uitsluitend intern.' : 'Schrijf, controleer en bekijk content voor website, zoekmachines, Google Ads en social media.';
    } else {
        $data = $storageReady && $canRead ? $store->catalogue($actor,$section==='plan'?'plan':'public') : ['items'=>[],'limited'=>false];
        $content = OfficeMarketingContentView::catalogue($data, $options + ['section'=>$section]);
        [$title, $intro] = match ($section) {
            'plan'=>['Marketingjaarplannen','Beheer interne strategie, doelen, begroting en campagnekalender per merk en jaar.'],
            'campaigns'=>['Campagnes & social', 'Werk campagnes en berichten uit vanuit dezelfde goedgekeurde inhoud.'],
            'projects'=>['Websiteprojecten', 'Marketing beheert de openbare presentatie van bestaande Office-projecten.'],
            default=>['Content & SEO', 'Beheer webteksten, vindbaarheid en herbruikbare content in één redactie.'],
        };
    }
} catch (DomainException) {
    http_response_code(403); exit('Geen toegang tot dit marketingdossier.');
} catch (InvalidArgumentException) {
    http_response_code(400); exit('Controleer de gekozen velden of het conceptnummer.');
} catch (Throwable $exception) {
    error_log('OFFICE_MARKETING_WORKSPACE_FAILURE class='.get_class($exception));
    http_response_code(503); exit('De Marketingwerkplek is tijdelijk niet beschikbaar.');
}
header('Content-Type: text/html; charset=utf-8');
$h = OfficeMarketingLayout::h(...);
?><!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $h($title) ?> | CompanyControl</title><link rel="stylesheet" href="<?= $h(OfficeMount::basePath().OfficeMarketingLayout::assetPath('office-marketing.css')) ?>">
<script src="<?= $h(OfficeMount::basePath().OfficeMarketingLayout::assetPath('office-marketing-editor.js')) ?>" defer></script></head><body><?= OfficeMarketingLayout::page($section, $title, $intro, $content, $url) ?></body></html>
