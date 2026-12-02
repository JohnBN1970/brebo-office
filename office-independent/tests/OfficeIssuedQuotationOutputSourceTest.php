<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationOutputSource.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationOutputSource;

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,version INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
INSERT INTO office_quotations VALUES(30,7,2)");
$original=json_encode(['title'=>'Approved scope','amount_ex_vat_cents'=>12500,'currency'=>'EUR'],JSON_THROW_ON_ERROR);
$hash=hash('sha256',$original);
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute([$original,$hash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(30,1,123,1,2,?)')->execute([$hash]);
$source=new OfficeIssuedQuotationOutputSource($db);
$document=$source->render(7,30,1,static function(array $input): array {
    return ['number'=>$input['document_number'],'version'=>$input['quotation_version'],
        'title'=>$input['snapshot']['title'],'sha256'=>$input['snapshot_sha256']];
});
if ($document!==['number'=>'O-000123-01','version'=>1,'title'=>'Approved scope','sha256'=>$hash]) {
    throw new RuntimeException('Output source did not preserve issued identity');
}
$new=json_encode(['title'=>'Changed draft'],JSON_THROW_ON_ERROR);
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,2,?,?)')->execute([$new,hash('sha256',$new)]);
if ($source->read(7,30,1)['snapshot']['title']!=='Approved scope') {
    throw new RuntimeException('Mutable draft changed historical output');
}
foreach ([[8,30,1],[7,30,2]] as $identity) {
    try {$source->read(...$identity);throw new RuntimeException('Unregistered source accepted');}
    catch (DomainException $ok) {}
}
$db->exec("UPDATE office_quotation_versions SET snapshot_json='{}' WHERE quotation_id=30 AND version=1");
try {$source->read(7,30,1);throw new RuntimeException('Tampered output accepted');}
catch (DomainException $ok) {}
echo "ISSUED_QUOTATION_OUTPUT_SOURCE=PASS\n";
