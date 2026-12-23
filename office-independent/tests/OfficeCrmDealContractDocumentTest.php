<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Documents/OfficeDocumentTypes.php';
require_once dirname(__DIR__) . '/src/Crm/OfficeDealContract.php';
require_once dirname(__DIR__) . '/src/Crm/OfficeCrmDealContractDocument.php';

use Brebo\Office\Crm\OfficeCrmDealContractDocument;
use Brebo\Office\Documents\OfficeDocumentTypes;

if (!OfficeDocumentTypes::isAllowedInContext('overeenkomst', 'crm')) {
    throw new RuntimeException('CRM agreement type must remain available');
}
$proposal = OfficeCrmDealContractDocument::recognizedFields(
    "Contractnummer: BREBO-23-2026\nOpdrachtsom: EUR 125000,00 excl. btw"
);
if (($proposal['reference'] ?? null) !== 'BREBO-23-2026'
    || ($proposal['amount'] ?? null) !== '125000,00') {
    throw new RuntimeException('agreement recognition proposal mismatch');
}
try {
    OfficeCrmDealContractDocument::recognizedFields(str_repeat('x', 2_000_001));
    throw new LogicException('oversized extracted text accepted');
} catch (RuntimeException $error) {
    if ($error instanceof LogicException || $error->getMessage() !== 'crm_agreement_text_too_large') {
        throw $error;
    }
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_documents (id INTEGER PRIMARY KEY, lifecycle_status TEXT NOT NULL)');
$db->exec('CREATE TABLE office_document_contexts (document_id INTEGER NOT NULL, context_type TEXT NOT NULL, context_id TEXT NOT NULL, relation_role TEXT NOT NULL)');
$db->exec("INSERT INTO office_documents VALUES (7,'active'),(8,'archived')");
$db->exec("INSERT INTO office_document_contexts VALUES (7,'opportunity','23','contractual'),(7,'organization','20','contractual'),(8,'opportunity','23','contractual'),(8,'organization','20','contractual')");
$contract = new \Brebo\Office\Crm\OfficeDealContract($db);
$contextCount=(int)$db->query("SELECT COUNT(*) FROM office_document_contexts WHERE document_id=7 AND context_type IN ('opportunity','organization') AND relation_role='contractual'")->fetchColumn();
if ($contextCount !== 2) throw new RuntimeException('contract_document_fixture_context_count='.$contextCount);
$contract->requireRegisteredDocument(7, 23, 20);
foreach ([[7,24,20],[7,23,21],[8,23,20],[99,23,20]] as [$document,$deal,$relation]) {
    try {
        $contract->requireRegisteredDocument($document,$deal,$relation);
        throw new RuntimeException('document-context mismatch accepted');
    } catch (DomainException $error) {
    }
}

$page = file_get_contents(dirname(__DIR__) . '/public/office-documents.php');
$handler = file_get_contents(dirname(__DIR__) . '/public/office-crm-agreement-document.php');
if (!is_string($page) || !str_contains($page, "name=\"agreement_pdf\"")
    || !str_contains($page, 'name="opportunity_id"')
    || !str_contains($page, 'value="confirm_contract"')
    || !str_contains($page, 'Uitgelezen contracttekst controleren')
    || !str_contains($page, '$documentsExtractedText')) {
    throw new RuntimeException('central Documents agreement UI contract missing');
}
if (!is_string($handler) || !str_contains($handler, "REQUEST_METHOD") 
    || !str_contains($handler, 'hash_equals($_SESSION[\'documents_csrf\']')
    || !str_contains($handler, 'registerAgreement')
    || !str_contains($handler, 'confirm_contract')) {
    throw new RuntimeException('central Documents agreement handler guard missing');
}

$extractor = static fn(string $bytes,string $mime,string $filename):array => [
    'status'=>'extracted',
    'text'=>"Contractnr.: BREBO-23-2026\nOpdrachtsom: EUR 125000,00 excl. btw\nContractdatum: 23-12-2026\nStartdatum: 01-01-2027\nEinddatum: 31-12-2027",
    'extractor'=>'fixture',
];
$fromPdf = OfficeCrmDealContractDocument::recognizedFieldsFromBytes('%PDF-fixture','application/pdf','deal-23.pdf',$extractor);
if ($fromPdf['status'] !== 'proposal'
    || ($fromPdf['fields']['reference'] ?? null) !== 'BREBO-23-2026'
    || ($fromPdf['fields']['amount'] ?? null) !== '125000,00'
    || ($fromPdf['fields']['date'] ?? null) !== '2026-12-23'
    || ($fromPdf['fields']['start'] ?? null) !== '2027-01-01'
    || ($fromPdf['fields']['end'] ?? null) !== '2027-12-31'
    || $fromPdf['extractor'] !== 'fixture'
    || !str_contains($fromPdf['text'] ?? '', 'Contractdatum: 23-12-2026')) {
    throw new RuntimeException('managed PDF recognition proposal mismatch');
}
$unavailable = OfficeCrmDealContractDocument::recognizedFieldsFromBytes('%PDF-fixture','application/pdf','deal-23.pdf',
    static fn():array => ['status'=>'provider_unavailable']);
if ($unavailable !== ['status'=>'unavailable','fields'=>[]]) {
    throw new RuntimeException('unavailable extraction must not invent contract values');
}
putenv('BREBO_DOCUMENT_EXTRACTION_ENDPOINT');
putenv('DOCUMENT_EXTRACTION_TOKEN');
$notConfigured = OfficeCrmDealContractDocument::recognizedFieldsFromBytes('%PDF-fixture','application/pdf','deal-23.pdf',null);
if ($notConfigured['status'] !== 'not_configured' && $notConfigured['status'] !== 'unavailable') {
    throw new RuntimeException('unconfigured extraction status mismatch');
}
echo "OFFICE_CRM_DEAL_CONTRACT_DOCUMENT_OK\n";
