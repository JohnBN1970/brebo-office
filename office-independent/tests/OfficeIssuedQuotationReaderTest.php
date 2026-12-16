<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationReader.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationReader;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,version INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
INSERT INTO office_quotations VALUES(30,7,2);
INSERT INTO office_order_quotation_numbers VALUES(30,1,123,2,1,NULL)");
$old='{"title":"Oorspronkelijke offerte","sections":{"scope":"Oude scope"}}';
$new='{"title":"Nieuwe offerte","sections":{"scope":"Nieuwe scope"}}';
$insert=$db->prepare('INSERT INTO office_quotation_versions VALUES(30,?,?,?)');
$insert->execute([1,$old,hash('sha256',$old)]);
$insert->execute([2,$new,hash('sha256',$new)]);
$db->prepare('UPDATE office_order_quotation_numbers SET snapshot_sha256=?')->execute([hash('sha256',$old)]);
$reader=new OfficeIssuedQuotationReader($db);
$result=$reader->read(7,30,1);
if ($result['number']!=='O-000123-02' || $result['snapshot']['title']!=='Oorspronkelijke offerte'
    || $result['calculation_version']!==1) throw new RuntimeException('Historical snapshot mismatch');
foreach ([[8,30,1],[7,30,2]] as $args) {
    try {$reader->read(...$args);throw new RuntimeException('Unregistered or foreign quotation accepted');}
    catch (DomainException $ok) {}
}
$db->exec("UPDATE office_quotation_versions SET snapshot_json='{}' WHERE version=1");
try {$reader->read(7,30,1);throw new RuntimeException('Tampered snapshot accepted');}
catch (DomainException $ok) {}
$db->prepare('UPDATE office_quotation_versions SET snapshot_json=?,snapshot_sha256=? WHERE version=1')->execute([$new,hash('sha256',$new)]);
try {$reader->read(7,30,1);throw new RuntimeException('Rehashed replacement accepted');} catch (DomainException $ok) {}
echo "ISSUED_QUOTATION_READER=PASS\n";
