<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); http_response_code(405); exit;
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
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    }
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $operator = (new WebsiteOfficeCrmCookieSessionProvider(
        new WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
    ))->currentOperator();
    if ($operator === null) {
        header('Location: '.OfficeMount::route('inloggen'), true, 302); exit;
    }
    if (!$operator->canEditCrm) { http_response_code(403); exit('CRM-schrijfrecht vereist.'); }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('BREBO_DOCUMENTS_FORM');
        session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/documenten','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
        if (!session_start()) { http_response_code(503); exit('Documentensessie niet beschikbaar.'); }
    }
    $csrf = $_POST['csrf'] ?? null;
    if (!is_string($csrf) || !is_string($_SESSION['documents_csrf'] ?? null)
        || !hash_equals($_SESSION['documents_csrf'], $csrf)) {
        http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }

    $dealId = filter_var($_POST['opportunity_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!is_int($dealId)) { http_response_code(400); exit('Ongeldige deal.'); }
    $dealQuery = $db->prepare('SELECT id,title,description,stage,status,revision,relation_id,currency FROM office_crm_opportunities WHERE id=? LIMIT 1');
    $dealQuery->execute([$dealId]);
    $deal = $dealQuery->fetch(PDO::FETCH_ASSOC);
    if (!$deal) { http_response_code(404); exit('Deal niet gevonden.'); }

    require_once dirname(__DIR__).'/src/Crm/OfficeCrmDocumentContextAccess.php';
    require_once dirname(__DIR__).'/src/Crm/OfficeDealContract.php';
    require_once dirname(__DIR__).'/src/Documents/OfficePrivateFileStorage.php';
    require_once dirname(__DIR__).'/src/Documents/OfficeDocumentRegistry.php';
    require_once dirname(__DIR__).'/src/Documents/OfficeDocumentAccessGate.php';
    require_once dirname(__DIR__).'/src/Documents/OfficeDocumentTypes.php';
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealContractDocument.php';
    require_once dirname(__DIR__).'/src/Materials/MaterialManagedExtraction.php';

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $actor = (int)$operator->operatorId;
    $contracts = new \Brebo\Office\Crm\OfficeDealContract($db);
    if ($action === 'save_draft') {
        $contexts = (new \Brebo\Office\Crm\OfficeCrmDocumentContextAccess($db))
            ->contextsForOpportunity($actor, $dealId, 'upload');
        $canAccess = static function(string $actorId,string $type,string $contextId,string $requestedAction) use ($actor,$contexts): bool {
            if ($actorId !== (string)$actor || $requestedAction !== 'upload') return false;
            foreach ($contexts as $context) {
                if ($context['context_type'] === $type && $context['context_id'] === $contextId) return true;
            }
            return false;
        };
        $storage = new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT'));
        $registry = new \Brebo\Office\Documents\OfficeDocumentRegistry($db);
        $upload = $_FILES['agreement_pdf'] ?? [];
        $temporaryPath = $upload['tmp_name'] ?? null;
        $filename = is_string($upload['name'] ?? null) ? basename(str_replace('\\', '/', $upload['name'])) : '';
        $bytes = is_string($temporaryPath) && is_uploaded_file($temporaryPath) ? file_get_contents($temporaryPath) : false;
        $proposal = is_string($bytes)
            ? \Brebo\Office\Crm\OfficeCrmDealContractDocument::recognizedFieldsFromBytes(
                $bytes, 'application/pdf', $filename, \Brebo\Office\Materials\MaterialManagedExtraction::fromEnvironment()
            )
            : ['status'=>'unavailable','fields'=>[]];
        $draftPost = $_POST;
        foreach (($proposal['fields'] ?? []) as $field => $value) {
            if (in_array($field, ['reference','amount','date','start','end'], true)
                && (!isset($draftPost[$field]) || !is_string($draftPost[$field]) || trim($draftPost[$field]) === '')) {
                $draftPost[$field] = $value;
            }
        }
        $db->beginTransaction();
        try {
            $documentId = (new \Brebo\Office\Crm\OfficeCrmDealContractDocument($db,$storage,$registry))
                ->registerAgreement($actor,$dealId,$upload,$canAccess);
            $contracts->save($deal,$actor,$draftPost,null,false,$documentId);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
        $_SESSION['documents_extracted_text'] = is_string($proposal['text'] ?? null) ? $proposal['text'] : '';
        $_SESSION['documents_notice'] = ($proposal['status'] ?? '') === 'proposal'
            ? (count($proposal['fields'] ?? []) > 0
                ? 'Overeenkomst opgeslagen. Herkende gegevens zijn als voorstel ingevuld; controleer deze vóór bevestiging.'
                : 'PDF is uitgelezen, maar contractvelden konden niet automatisch worden herkend. De uitgelezen tekst staat hieronder ter controle.')
            : 'PDF-herkenning was niet beschikbaar; controleer de PDF en vul de gegevens handmatig aan.';
    } elseif ($action === 'confirm_contract') {
        $latest = $contracts->latest($dealId);
        $documentId = filter_var($latest['document'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!is_int($documentId)) { http_response_code(409); exit('Registreer eerst de overeenkomst via Documenten.'); }
        $data = $contracts->save($deal,$actor,$_POST,null,true,$documentId);
        $notice = 'Contract bevestigd en deal gegund.';
        if (getenv('OFFICE_TEST_CRM_DIRECT_PROJECT_TRANSFER_ENABLED') === 'enabled'
            && getenv('OFFICE_TEST_CRM_DIRECT_PROJECT_TRANSFER_SCHEMA_VERIFIED') === 'enabled'
            && !str_contains((string)$deal['description'],'PLANBOARD_V25_FICTITIOUS')) {
            try {
                $projectId = (new \Brebo\Office\Crm\OfficeCrmDirectProjectAcceptance($db))
                    ->transferForOperator($actor,$dealId,$documentId,$data['amount']);
                $notice .= ' Projectoverdracht geregistreerd: '.$projectId.'.';
            } catch (Throwable $handoffError) {
                $notice .= ' Projectoverdracht niet automatisch uitgevoerd; bestaande Calc-/offerteoverdracht controleren.';
            }
        }
        $_SESSION['documents_notice'] = $notice;
    } else {
        http_response_code(400); exit('Onbekende documentactie.');
    }
    $_SESSION['documents_csrf'] = bin2hex(random_bytes(32));
    header('Location: '.OfficeMount::route('documenten',['opportunity_id'=>$dealId]), true, 303);
    exit;
} catch (InvalidArgumentException $error) {
    http_response_code(400); exit('Ongeldige documentinvoer.');
} catch (DomainException $error) {
    http_response_code(409); exit('Contract niet verwerkt. Controleer dealrevisie, documentkoppeling en contractgegevens.');
} catch (Throwable $error) {
    error_log('Office CRM agreement document: '.get_class($error));
    http_response_code(503); exit('Contractdocument tijdelijk niet beschikbaar.');
}
