<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeDealQuotationAcceptanceContext.php';
use Brebo\Office\Quotation\OfficeDealQuotationAcceptanceContext;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,calculation_id INTEGER,calculation_version INTEGER,version INTEGER,status TEXT,currency TEXT,amount_ex_vat_cents INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_commercial_acceptances(opportunity_id INTEGER,quotation_id INTEGER,acceptance_kind TEXT,evidence_reference TEXT,contract_amount_ex_vat_cents INTEGER,evidence_document_id INTEGER,idempotency_key TEXT);
CREATE TABLE office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,opportunity_id INTEGER,calculation_version INTEGER,cost_sha256 TEXT);
CREATE TABLE office_documents(id INTEGER,original_id INTEGER,lifecycle_status TEXT);
CREATE TABLE office_document_originals(id INTEGER,byte_size INTEGER,sha256 TEXT);
CREATE TABLE office_issued_quotation_documents(quotation_id INTEGER,quotation_version INTEGER,document_sha256 TEXT);
CREATE TABLE office_issued_quotation_deliveries(quotation_id INTEGER,quotation_version INTEGER,document_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
INSERT INTO office_quotations VALUES(30,7,9,2,1,'accepted','EUR',12500)");
$raw=json_encode(['amount_ex_vat_cents'=>12500,'currency'=>'EUR','title'=>'Issued'],JSON_THROW_ON_ERROR);
$hash=hash('sha256',$raw);
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute([$raw,$hash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(30,1,123,1,2,?)')->execute([$hash]);
$pdfHash=hash('sha256','issued-pdf');
$db->prepare('INSERT INTO office_issued_quotation_documents VALUES(30,1,?)')->execute([$pdfHash]);
$db->prepare('INSERT INTO office_issued_quotation_deliveries VALUES(30,1,?)')->execute([$pdfHash]);
$costHash=hash('sha256','unit-test cost snapshot');
$key=hash('sha256','quotation-30-v1-'.$costHash);
$db->prepare('INSERT INTO office_quotation_budget_bindings VALUES(30,1,7,2,?)')->execute([$costHash]);
$db->exec("INSERT INTO office_documents VALUES(50,51,'active')");
$db->prepare('INSERT INTO office_document_originals VALUES(51,25,?)')->execute([hash('sha256','unit-test proof')]);
$accept=$db->prepare("INSERT INTO office_commercial_acceptances VALUES(7,30,'quotation','proof-1',?,50,?)");
$accept->execute([12500,$key]);
$ctx=new OfficeDealQuotationAcceptanceContext($db);
function blocked(callable $fn): void {
    try {$fn();} catch (DomainException $ok) {return;}
    throw new RuntimeException('Expected acceptance rejection');
}
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->beginTransaction();
$result=$ctx->resolve(7,30,1,'proof-1');
if ($result['accepted_sale_cents']!==12500 || $result['currency']!=='EUR' || $result['calculation_version']!==2) throw new RuntimeException('Accepted context mismatch');
// A newer mutable quotation header must not invalidate an already issued version.
$db->exec("UPDATE office_quotations SET version=2,status='approved' WHERE id=30");
$historical=$ctx->resolve(7,30,1,'proof-1');
if ($historical['quotation_version']!==1 || $historical['accepted_sale_cents']!==12500) throw new RuntimeException('Historical issued quotation was not accepted independently of current header');
blocked(fn()=>$ctx->resolve(7,30,2,'proof-1'));
blocked(fn()=>$ctx->resolve(7,30,1,''));
blocked(fn()=>$ctx->resolve(7,30,1,'different-proof'));
$db->exec("DELETE FROM office_commercial_acceptances WHERE quotation_id=30");
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$accept->execute([12500,hash('sha256','quotation-30-v2-'.$costHash)]);
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->exec('DELETE FROM office_commercial_acceptances');
$accept->execute([12501,$key]);
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->exec("UPDATE office_commercial_acceptances SET contract_amount_ex_vat_cents=12500");
$db->exec("UPDATE office_issued_quotation_deliveries SET document_sha256='wrong'");
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->prepare('UPDATE office_issued_quotation_deliveries SET document_sha256=?')->execute([$pdfHash]);
// Mutable commercial header values must not override the immutable issued snapshot.
$db->exec("UPDATE office_quotations SET amount_ex_vat_cents=12501,currency='USD' WHERE id=30");
$historicalAfterHeaderChange=$ctx->resolve(7,30,1,'proof-1');
if ($historicalAfterHeaderChange['accepted_sale_cents']!==12500 || $historicalAfterHeaderChange['currency']!=='EUR') {
    throw new RuntimeException('Historical acceptance did not retain immutable issued commercial values');
}
$db->exec("UPDATE office_quotations SET amount_ex_vat_cents=12500,currency='EUR',calculation_version=3 WHERE id=30");
$historicalAfterCalcRevision=$ctx->resolve(7,30,1,'proof-1');
if ($historicalAfterCalcRevision['calculation_version']!==2 || $historicalAfterCalcRevision['quotation_version']!==1) {
    throw new RuntimeException('Historical acceptance did not retain the issued calculation version');
}
$db->exec("UPDATE office_quotations SET calculation_version=2 WHERE id=30");
$db->exec("UPDATE office_quotation_versions SET snapshot_json='{}' WHERE quotation_id=30");
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->prepare('UPDATE office_quotation_versions SET snapshot_json=?')->execute([$raw]);
$db->exec('DELETE FROM office_document_originals');
blocked(fn()=>$ctx->resolve(7,30,1,'proof-1'));
$db->rollBack();
echo "ISSUED_QUOTATION_ACCEPTANCE_CONTEXT=PASS\n";

require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationCosts.php';
$costDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$costDb->exec("CREATE TABLE office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,calculation_version INTEGER,draft_id INTEGER,opportunity_id INTEGER,cost_json TEXT,cost_sha256 TEXT);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,calculation_version INTEGER,series_id INTEGER);
CREATE TABLE office_calc_crm_drafts(id INTEGER,opportunity_id INTEGER,calculation_id INTEGER);
CREATE TABLE office_order_number_series(id INTEGER,calculation_id INTEGER);
CREATE TABLE calculations(id INTEGER,office_calculation_id INTEGER);
CREATE TABLE calculation_versions(id INTEGER,calculation_id INTEGER,version_no INTEGER);
INSERT INTO office_order_quotation_numbers VALUES(30,1,2,123);
INSERT INTO office_calc_crm_drafts VALUES(77,7,9);
INSERT INTO office_order_number_series VALUES(123,9);
INSERT INTO calculations VALUES(51,9);
INSERT INTO calculation_versions VALUES(121,51,2),(122,51,3)");
$costJson=json_encode(['native_calculation_id'=>51,'native_version_id'=>121,'lines'=>[
    ['line_id'=>'labour-1','cost_type'=>'labor','quantity_decimal'=>'1.2500','unit_cost_decimal'=>'42.7500']]],JSON_THROW_ON_ERROR);
$costDb->prepare('INSERT INTO office_quotation_budget_bindings VALUES(30,1,2,77,7,?,?)')->execute([$costJson,hash('sha256',$costJson)]);
$costDb->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute(['{}',hash('sha256','{}')]);
$costDb->beginTransaction();
$read=static fn()=>\Brebo\Office\Quotation\OfficeIssuedQuotationCosts::read($costDb,7,30,1);
$lines=$read();
if (count($lines)!==1 || $lines[0]['line_id']!=='labour-1' || $lines[0]['budget_decimal']!=='53.4375'
    || $lines[0]['unit_cost_cents']!==5344) throw new RuntimeException('Vastgestelde kostprijs gewijzigd.');
$costDb->exec("UPDATE office_quotation_budget_bindings SET cost_json='{}'");
blocked($read);
$costDb->rollBack();
echo "ISSUED_QUOTATION_COST_BASIS=PASS\n";

require_once __DIR__.'/OfficeTestIssuedQuotationMigrationRunnerContractTest.php';
