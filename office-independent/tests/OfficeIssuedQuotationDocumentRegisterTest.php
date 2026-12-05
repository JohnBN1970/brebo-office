<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationDocumentRegister.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationDocumentRegister;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,version INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
CREATE TABLE office_issued_quotation_documents(quotation_id INTEGER,quotation_version INTEGER,quotation_number TEXT,snapshot_sha256 TEXT,document_reference TEXT,document_sha256 TEXT,PRIMARY KEY(quotation_id,quotation_version));
INSERT INTO office_quotations VALUES(30,7,1)");
$raw='{"title":"Approved"}';$hash=hash('sha256',$raw);
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute([$raw,$hash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(30,1,123,1,2,?)')->execute([$hash]);
$register=new OfficeIssuedQuotationDocumentRegister($db);
try {$register->record(7,30,1,'file-1',hash('sha256','pdf'));throw new RuntimeException('Missing transaction accepted');}
catch (DomainException $ok) {}
$db->beginTransaction();
$first=$register->record(7,30,1,'file-1',hash('sha256','pdf'));
$repeat=$register->record(7,30,1,'file-1',hash('sha256','pdf'));
if ($first!==$repeat || $first['number']!=='O-000123-01') throw new RuntimeException('Idempotent document identity failed');
try {$register->record(7,30,1,'file-2',hash('sha256','different'));throw new RuntimeException('Changed output accepted');}
catch (DomainException $ok) {}
try {$register->record(7,30,1,'file-1','not-a-hash');throw new RuntimeException('Invalid hash accepted');}
catch (DomainException $ok) {}
$db->exec("UPDATE office_quotation_versions SET snapshot_json='{}' WHERE quotation_id=30");
try {$register->record(7,30,1,'file-1',hash('sha256','pdf'));throw new RuntimeException('Tampered snapshot accepted');}
catch (DomainException $ok) {}
$db->rollBack();
echo "ISSUED_QUOTATION_DOCUMENT_REGISTER=PASS\n";
