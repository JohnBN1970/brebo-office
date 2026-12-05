<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationDeliveryRegister.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationDeliveryRegister;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,version INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
CREATE TABLE office_issued_quotation_documents(quotation_id INTEGER,quotation_version INTEGER,quotation_number TEXT,snapshot_sha256 TEXT,document_reference TEXT,document_sha256 TEXT);
CREATE TABLE office_issued_quotation_deliveries(quotation_id INTEGER,quotation_version INTEGER,document_sha256 TEXT,recipient TEXT,transport_reference TEXT,PRIMARY KEY(quotation_id,quotation_version));
INSERT INTO office_quotations VALUES(30,7,1)");
$raw='{"title":"Approved"}';$hash=hash('sha256',$raw);$pdfHash=hash('sha256','pdf');
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute([$raw,$hash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(30,1,123,1,2,?)')->execute([$hash]);
$db->prepare('INSERT INTO office_issued_quotation_documents VALUES(30,1,?,?,?,?)')->execute(['O-000123-01',$hash,'pdf-1',$pdfHash]);
$service=new OfficeIssuedQuotationDeliveryRegister($db);
function expectBlocked(callable $fn): void {
    try {$fn();} catch (DomainException $ok) {return;}
    throw new RuntimeException('Expected delivery rejection');
}
expectBlocked(fn()=>$service->record(7,30,1,$pdfHash,'klant@example.nl','smtp-1'));
$db->beginTransaction();
expectBlocked(fn()=>$service->record(7,30,1,hash('sha256','other'),'klant@example.nl','smtp-1'));
expectBlocked(fn()=>$service->record(7,30,1,$pdfHash,'invalid','smtp-1'));
$first=$service->record(7,30,1,$pdfHash,'klant@example.nl','smtp-1');
$repeat=$service->record(7,30,1,$pdfHash,'klant@example.nl','smtp-1');
if ($first!==$repeat || $first['transport_reference']!=='smtp-1') throw new RuntimeException('Delivery identity mismatch');
expectBlocked(fn()=>$service->record(7,30,1,$pdfHash,'other@example.nl','smtp-2'));
$db->exec("UPDATE office_quotation_versions SET snapshot_json='{}' WHERE quotation_id=30");
expectBlocked(fn()=>$service->record(7,30,1,$pdfHash,'klant@example.nl','smtp-1'));
$db->rollBack();
echo "ISSUED_QUOTATION_DELIVERY_REGISTER=PASS\n";
