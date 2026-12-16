<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationStoredAttachmentVerifier.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationStoredAttachmentVerifier;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_mail_outbound_deliveries(id INTEGER PRIMARY KEY,status TEXT,transport_reference TEXT); CREATE TABLE office_mail_quotation_attachment_evidence(mail_delivery_id INTEGER PRIMARY KEY,document_sha256 TEXT,transport_reference TEXT)");
$verifier=new OfficeIssuedQuotationStoredAttachmentVerifier($db);
if ($verifier->verify(10,hash('sha256','pdf'))!==false) {
    throw new RuntimeException('Unproven PDF attachment accepted');
}
try {$verifier->verify(10,'wrong');throw new RuntimeException('Malformed attachment hash accepted');}
catch (DomainException $ok) {}
$sha=hash('sha256','pdf');
$db->prepare("INSERT INTO office_mail_outbound_deliveries VALUES(10,'accepted','postfix:abc')")->execute();
$db->prepare('INSERT INTO office_mail_quotation_attachment_evidence VALUES(10,?,?)')->execute([$sha,'postfix:abc']);
if (!$verifier->verify(10,$sha)) throw new RuntimeException('Matching attachment evidence rejected');
$db->exec("UPDATE office_mail_outbound_deliveries SET status='unknown' WHERE id=10");
if ($verifier->verify(10,$sha)) throw new RuntimeException('Unaccepted transport evidence trusted');
echo "ISSUED_QUOTATION_ATTACHMENT_FAIL_CLOSED=PASS\n";
