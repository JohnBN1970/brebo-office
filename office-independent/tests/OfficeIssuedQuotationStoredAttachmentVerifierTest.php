<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationStoredAttachmentVerifier.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationStoredAttachmentVerifier;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$verifier=new OfficeIssuedQuotationStoredAttachmentVerifier($db);
if ($verifier->verify(10,hash('sha256','pdf'))!==false) {
    throw new RuntimeException('Unproven PDF attachment accepted');
}
try {$verifier->verify(10,'wrong');throw new RuntimeException('Malformed attachment hash accepted');}
catch (DomainException $ok) {}
echo "ISSUED_QUOTATION_ATTACHMENT_FAIL_CLOSED=PASS\n";
