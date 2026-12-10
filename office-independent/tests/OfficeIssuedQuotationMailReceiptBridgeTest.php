<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationMailReceiptBridge.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationMailReceiptBridge;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,version INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
CREATE TABLE office_issued_quotation_documents(quotation_id INTEGER,quotation_version INTEGER,quotation_number TEXT,snapshot_sha256 TEXT,document_reference TEXT,document_sha256 TEXT);
CREATE TABLE office_issued_quotation_deliveries(quotation_id INTEGER,quotation_version INTEGER,document_sha256 TEXT,recipient TEXT,transport_reference TEXT,PRIMARY KEY(quotation_id,quotation_version));
CREATE TABLE office_mail_outbound_deliveries(id INTEGER PRIMARY KEY,recipient TEXT,status TEXT,transport_reference TEXT);
INSERT INTO office_quotations VALUES(30,7,1);
INSERT INTO office_mail_outbound_deliveries VALUES(10,'klant@example.nl','reserved',NULL)");
$raw='{"title":"Approved"}';$hash=hash('sha256',$raw);$pdfHash=hash('sha256','pdf');
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute([$raw,$hash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(30,1,123,1,2,?)')->execute([$hash]);
$db->prepare('INSERT INTO office_issued_quotation_documents VALUES(30,1,?,?,?,?)')->execute(['O-000123-01',$hash,'pdf-1',$pdfHash]);
$bridge=new OfficeIssuedQuotationMailReceiptBridge($db);
function mailBlocked(callable $fn): void {
    try {$fn();} catch (DomainException $ok) {return;}
    throw new RuntimeException('Expected mail bridge rejection');
}
$attest=static fn(PDO $db,int $deliveryId,string $sha): bool => $deliveryId===10 && $sha===hash('sha256','pdf');
mailBlocked(fn()=>$bridge->register(7,30,1,10,$pdfHash,$attest));
$db->beginTransaction();
mailBlocked(fn()=>$bridge->register(7,30,1,10,$pdfHash,$attest));
$db->exec("UPDATE office_mail_outbound_deliveries SET status='accepted',transport_reference='smtp-10' WHERE id=10");
mailBlocked(fn()=>$bridge->register(7,30,1,10,$pdfHash,static fn():bool=>false));
mailBlocked(fn()=>$bridge->register(7,30,1,10,hash('sha256','wrong'),$attest));
$sent=$bridge->register(7,30,1,10,$pdfHash,$attest);
if ($sent['recipient']!=='klant@example.nl' || $sent['transport_reference']!=='smtp-10') throw new RuntimeException('Mail receipt mismatch');
if ($bridge->register(7,30,1,10,$pdfHash,$attest)!==$sent) throw new RuntimeException('Repeated mail receipt mismatch');
$db->rollBack();
echo "ISSUED_QUOTATION_MAIL_RECEIPT_BRIDGE=PASS\n";
