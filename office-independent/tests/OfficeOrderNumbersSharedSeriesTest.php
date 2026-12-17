<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Crm/OfficeOrderNumbers.php';
use Brebo\Office\Crm\OfficeOrderNumbers as N;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER UNIQUE,direct_project_id INTEGER UNIQUE);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT,PRIMARY KEY(quotation_id,quotation_version),UNIQUE(series_id,offer_revision));
CREATE TABLE office_calc_crm_drafts(id INTEGER,calculation_id INTEGER,opportunity_id INTEGER);
CREATE TABLE calculations(id INTEGER,office_calculation_id INTEGER);
CREATE TABLE calculation_versions(id INTEGER,calculation_id INTEGER,version_no INTEGER,status TEXT);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,draft_id INTEGER,opportunity_id INTEGER,calculation_version INTEGER,cost_json TEXT,cost_sha256 TEXT);
INSERT INTO office_order_number_series VALUES(123,456,NULL);
INSERT INTO office_calc_crm_drafts VALUES(12,456,7);
INSERT INTO calculations VALUES(55,456);
INSERT INTO calculation_versions VALUES(21,55,1,'draft'),(22,55,2,'external_history');
INSERT INTO office_quotation_versions VALUES(30,1,'{}',NULL),(31,1,'{}',NULL)");
$db->prepare('UPDATE office_quotation_versions SET snapshot_sha256=?')->execute([hash('sha256','{}')]);
$db->beginTransaction();
$json='{"native_calculation_id":55,"native_version_id":21}';
foreach ([30,31] as $id) {
    $db->prepare('INSERT INTO office_quotation_budget_bindings VALUES(?,1,12,7,1,?,?)')->execute([$id,$json,hash('sha256',$json)]);
}
if (N::calculation($db,12)!=='C-000123-01' || N::reserveQuotation($db,30,1,7)!=='O-000123-01'
    || N::reserveQuotation($db,31,1,7)!=='O-000123-02' || N::reserveQuotation($db,30,1,7)!=='O-000123-01'
    || N::quotation($db,30,2)!==null) throw new RuntimeException('Onjuiste offerteketen');
try {N::reserveQuotation($db,30,1,8);throw new RuntimeException('Verkeerde Deal toegestaan');} catch (DomainException $ok) {}
$db->commit();
echo "ORDER_CHAIN_SERIES=PASS\n";

$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER,version INTEGER);
CREATE TABLE office_deal_accepted_quotation_basis(transfer_id INTEGER,quotation_id INTEGER,quotation_version INTEGER,calculation_id INTEGER,calculation_version INTEGER);
CREATE TABLE office_calc_crm_acceptance_transfers(id INTEGER,crm_opportunity_id INTEGER,office_project_id INTEGER);
INSERT INTO office_quotations VALUES(30,7,2),(31,7,3);
INSERT INTO office_deal_accepted_quotation_basis VALUES(9,31,1,456,1);
INSERT INTO office_calc_crm_acceptance_transfers VALUES(9,7,88)");
$old=N::findQuotation($db,'O-000123-02',7);
if (!$old || (int)$old['quotation_id']!==31 || (int)$old['quotation_version']!==1
    || $old['calculation_number']!=='C-000123-01' || (int)$old['office_project_id']!==88
    || N::findQuotation($db,'O-000123-02',8)!==null
    || N::findQuotation($db,'O-000123-03',7)!==null
    || N::findQuotation($db,'O-000123-2',7)!==null) {
    throw new RuntimeException('Historical quotation lookup failed');
}
$unaccepted=N::findQuotation($db,'O-000123-01',7);
if (!$unaccepted || $unaccepted['office_project_id']!==null) throw new RuntimeException('Incorrect award attribution');
echo "ORDER_CHAIN_HISTORICAL_LOOKUP=PASS\n";
