<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeDealQuotationAcceptanceContext.php';
use Brebo\Office\Quotation\OfficeDealQuotationAcceptanceContext;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,calculation_id INTEGER,calculation_version INTEGER,version INTEGER,status TEXT,currency TEXT,amount_ex_vat_cents INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
INSERT INTO office_quotations VALUES(30,7,9,2,1,'accepted','EUR',12500)");
$raw=json_encode(['amount_ex_vat_cents'=>12500,'currency'=>'EUR','title'=>'Issued'],JSON_THROW_ON_ERROR);
$hash=hash('sha256',$raw);
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute([$raw,$hash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(30,1,123,1,2,?)')->execute([$hash]);
$ctx=new OfficeDealQuotationAcceptanceContext($db);
function blocked(callable $fn): void {
    try {$fn();} catch (DomainException $ok) {return;}
    throw new RuntimeException('Expected acceptance rejection');
}
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->beginTransaction();
$result=$ctx->resolve(7,30,1,'proof-1');
if ($result['accepted_sale_cents']!==12500 || $result['currency']!=='EUR' || $result['calculation_version']!==2) throw new RuntimeException('Accepted context mismatch');
blocked(fn()=>$ctx->resolve(7,30,2,'proof-1'));
blocked(fn()=>$ctx->resolve(7,30,1,''));
$db->exec("UPDATE office_quotations SET amount_ex_vat_cents=12501 WHERE id=30");
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->exec("UPDATE office_quotations SET amount_ex_vat_cents=12500,currency='USD' WHERE id=30");
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->exec("UPDATE office_quotations SET currency='EUR',calculation_version=3 WHERE id=30");
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->exec("UPDATE office_quotations SET calculation_version=2 WHERE id=30");
$db->exec("UPDATE office_quotation_versions SET snapshot_json='{}' WHERE quotation_id=30");
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->rollBack();
echo "ISSUED_QUOTATION_ACCEPTANCE_CONTEXT=PASS\n";
