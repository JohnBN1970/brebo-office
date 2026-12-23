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
echo "OFFICE_CRM_DEAL_CONTRACT_DOCUMENT_OK\n";
