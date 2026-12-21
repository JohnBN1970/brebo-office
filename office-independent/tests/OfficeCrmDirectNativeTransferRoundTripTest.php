<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Crm/OfficeCrmDirectProjectAcceptance.php';
use Brebo\Office\Crm\OfficeCrmDirectProjectAcceptance;

$db=new PDO('sqlite::memory:',null,null,[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES=>false,
]);
$db->exec('PRAGMA foreign_keys=ON');
$db->exec(<<<'SQL'
CREATE TABLE office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER UNIQUE,direct_project_id INTEGER UNIQUE);
CREATE TABLE office_quotations(id INTEGER,opportunity_id INTEGER,status TEXT);
CREATE TABLE office_calc_crm_drafts(id INTEGER,opportunity_id INTEGER);
CREATE TABLE office_commercial_acceptances(opportunity_id INTEGER UNIQUE,quotation_id INTEGER,acceptance_kind TEXT,evidence_document_id INTEGER,evidence_reference TEXT,accepted_by_operator_id INTEGER,accepted_at TEXT,contract_amount_ex_vat_cents INTEGER,idempotency_key TEXT UNIQUE);
CREATE TABLE office_documents(id INTEGER,original_id INTEGER,lifecycle_status TEXT);
CREATE TABLE office_document_originals(id INTEGER,sha256 TEXT,byte_size INTEGER);
CREATE TABLE office_document_contexts(document_id INTEGER,context_type TEXT,context_id TEXT,relation_role TEXT);
INSERT INTO office_documents VALUES(1,21,'active'),(20,21,'active');
INSERT INTO office_document_originals VALUES(21,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',100);
INSERT INTO office_document_contexts VALUES(1,'organization','5','contractual'),(20,'organization','5','contractual');
CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);
CREATE TABLE office_crm_relations(id INTEGER PRIMARY KEY);
CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,relation_id INTEGER,title TEXT,stage TEXT,status TEXT);
CREATE TABLE office_projects(id INTEGER PRIMARY KEY AUTOINCREMENT,title TEXT NOT NULL,status TEXT NOT NULL);
CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT);
CREATE TABLE office_calc_crm_acceptance_transfers(crm_opportunity_id INTEGER,office_project_id INTEGER);
CREATE TABLE office_crm_direct_project_transfers(
    opportunity_id INTEGER PRIMARY KEY,
    project_id INTEGER UNIQUE NOT NULL,
    relation_id INTEGER NOT NULL,
    FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id),
    FOREIGN KEY (project_id) REFERENCES office_projects(id),
    FOREIGN KEY (relation_id) REFERENCES office_crm_relations(id)
);
INSERT INTO office_operator_accounts VALUES (7,1,1),(8,0,1),(9,1,0);
INSERT INTO office_module_permissions VALUES (7,'projects','create'),(8,'projects','create'),(9,'projects','create');
INSERT INTO office_crm_relations VALUES (5);
INSERT INTO office_crm_opportunities VALUES
    (101,5,'FICTIEF direct gegund','won','closed'),
    (102,5,'FICTIEF niet gegund','prospect','open'),
    (103,5,'FICTIEF via calc gegund','won','closed'),
    (104,5,'FICTIEF zonder bevoegdheid','won','closed');
INSERT INTO office_calc_crm_acceptance_transfers VALUES (103,77);
SQL
);
$accept=new OfficeCrmDirectProjectAcceptance($db);
foreach (['01'=>1,'00020'=>20,'010'=>10,'1'=>1] as $input=>$expected) {
    if (OfficeCrmDirectProjectAcceptance::documentIdFromForm((string)$input)!==$expected) {
        throw new RuntimeException('Decimal document ID normalization failed');
    }
}
foreach ([null,[],0,'0','000','','-1','+1','1.0','1e0','1 2','0x1','9999999999999999999999999'] as $input) {
    if (OfficeCrmDirectProjectAcceptance::documentIdFromForm($input)!==null) {
        throw new RuntimeException('Invalid document ID accepted');
    }
}
foreach (['125000','125000,00','125000.00','1500,25'] as $priceInput) {
    if (OfficeCrmDirectProjectAcceptance::priceFromForm($priceInput)!==$priceInput) throw new RuntimeException('Valid decimal price rejected');
}
foreach ([null,[], '', '1.000,00','-1','1e6','1,123','1234567890123'] as $priceInput) {
    if (OfficeCrmDirectProjectAcceptance::priceFromForm($priceInput)!==null) throw new RuntimeException('Invalid price accepted');
}

function expectReject(callable $f,string $label): void {
    try { $f(); } catch (DomainException|RuntimeException|PDOException $e) { return; }
    throw new RuntimeException('Expected direct transfer rejection: '.$label);
}
expectReject(fn()=>$accept->transferForOperator(7,102),'not won');
expectReject(fn()=>$accept->transferForOperator(7,103),'existing calculation transfer');
expectReject(fn()=>$accept->transferForOperator(8,104),'inactive operator');
expectReject(fn()=>$accept->transferForOperator(99,104),'unprivileged operator');
expectReject(fn()=>$accept->transferForOperator(7,101),'missing acceptance');
expectReject(fn()=>$accept->transferForOperator(7,101,999,'1500,25'),'missing document');
expectReject(fn()=>$accept->transferForOperator(9,101,20,'1500,25'),'no CRM write permission');
$db->exec("INSERT INTO office_quotations VALUES(1,101,'sent')");
expectReject(fn()=>$accept->transferForOperator(7,101,20,'1500,25'),'issued quotation');
$db->exec('DELETE FROM office_quotations');
if ((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()!==0) throw new RuntimeException('Rejected evidence persisted');
expectReject(fn()=>$accept->transferUploadedForOperator(7,101,['error'=>UPLOAD_ERR_NO_FILE],'1500,25'),'no uploaded file');
expectReject(fn()=>$accept->transferUploadedForOperator(7,101,['error'=>UPLOAD_ERR_OK,'tmp_name'=>__FILE__,'name'=>'test.pdf'],'1500,25'),'not a genuine HTTP upload');
$first=$accept->transferForOperator(7,101,OfficeCrmDirectProjectAcceptance::documentIdFromForm('01'),OfficeCrmDirectProjectAcceptance::priceFromForm('1500,25'));
if ((int)$db->query('SELECT evidence_document_id FROM office_commercial_acceptances')->fetchColumn()!==1) throw new RuntimeException('Incorrect normalized evidence document ID');
if ((int)$db->query('SELECT contract_amount_ex_vat_cents FROM office_commercial_acceptances')->fetchColumn()!==150025) throw new RuntimeException('Incorrect direct order value');
if (\Brebo\Office\Crm\OfficeOrderNumbers::directAward($db,$first)!=='G-000001-01') throw new RuntimeException('Gunningsnummer ontbreekt');
$second=$accept->transferForOperator(7,101);
expectReject(fn()=>$accept->transferForOperator(9,101),'authorized creator cannot view other project');
$db->exec("INSERT INTO office_project_memberships VALUES ({$first},9,'read')");
if ($accept->transferForOperator(9,101)!==$first) throw new RuntimeException('Read-only member cannot access idempotent handoff');
$db->exec("DELETE FROM office_project_memberships WHERE operator_id=9");
$db->exec("DELETE FROM office_project_memberships WHERE operator_id=7");
expectReject(fn()=>$accept->transferForOperator(7,101),'creator membership revoked');
$db->exec("INSERT INTO office_project_memberships VALUES ({$first},7,'manage')");
if ($accept->transferForOperator(7,101)!==$first) throw new RuntimeException('Restored creator access was not honored');
$db->exec('INSERT INTO office_calc_crm_acceptance_transfers VALUES (101,77)');
expectReject(fn()=>$accept->transferForOperator(7,101),'conflicting Calc mapping on repeat');
$db->exec('DELETE FROM office_calc_crm_acceptance_transfers WHERE crm_opportunity_id=101');
expectReject(fn()=>$accept->transferForOperator(8,101),'idempotent request by inactive actor');
expectReject(fn()=>$accept->transferForOperator(99,101),'idempotent request by unprivileged actor');
if ($first!==$second || $first<1) throw new RuntimeException('Direct transfer is not idempotent');
if ((int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()!==1) throw new RuntimeException('Duplicate project created');
$project=$db->query('SELECT status FROM office_projects')->fetchColumn();
if ($project!=='preparation') throw new RuntimeException('Direct project incorrectly started execution');
if ((int)$db->query('SELECT COUNT(*) FROM office_project_memberships')->fetchColumn()!==1) throw new RuntimeException('Creator project access not persisted');
if ((int)$db->query('SELECT COUNT(*) FROM office_crm_direct_project_transfers')->fetchColumn()!==1) throw new RuntimeException('Mapping was not persisted');
$db->exec("INSERT INTO office_crm_opportunities VALUES (105,5,'FICTIEF hele euro opdracht','won','closed')");
$integerProject=$accept->transferForOperator(7,105,OfficeCrmDirectProjectAcceptance::documentIdFromForm('00020'),OfficeCrmDirectProjectAcceptance::priceFromForm('125000'));
$integerProof=$db->query('SELECT evidence_document_id,contract_amount_ex_vat_cents FROM office_commercial_acceptances WHERE opportunity_id=105')->fetch(PDO::FETCH_ASSOC);
if ($integerProject===$first || (int)$integerProof['evidence_document_id']!==20 || (int)$integerProof['contract_amount_ex_vat_cents']!==12500000) throw new RuntimeException('Incorrect whole-euro direct project acceptance');
$db->exec("INSERT INTO office_crm_opportunities VALUES (106,5,'FICTIEF handmatige opdracht','won','closed'),(107,5,'FICTIEF niet bevestigde opdracht','won','closed'),(108,5,'FICTIEF andere relatie','won','closed')");
expectReject(fn()=>$accept->transferManuallyConfirmedForOperator(7,102,'1250'),'manual: not won');
expectReject(fn()=>$accept->transferManuallyConfirmedForOperator(7,103,'1250'),'manual: existing calc transfer');
expectReject(fn()=>$accept->transferManuallyConfirmedForOperator(9,106,'1250'),'manual: no CRM write');
expectReject(fn()=>$accept->transferManuallyConfirmedForOperator(8,106,'1250'),'manual: inactive operator');
expectReject(fn()=>$accept->transferManuallyConfirmedForOperator(7,106,'1e6'),'manual: invalid amount');
$db->exec("INSERT INTO office_quotations VALUES(2,106,'accepted')");
expectReject(fn()=>$accept->transferManuallyConfirmedForOperator(7,106,'1250'),'manual: issued quotation');
$db->exec('DELETE FROM office_quotations');
expectReject(fn()=>$accept->transferForOperator(7,106),'manual: absent confirmation');
$manualProject=$accept->transferManuallyConfirmedForOperator(7,106,'1250,25');
$manualProof=$db->query('SELECT * FROM office_commercial_acceptances WHERE opportunity_id=106')->fetch(PDO::FETCH_ASSOC);
if ($manualProof['evidence_document_id']!==null
    || $manualProof['evidence_reference']!==\Brebo\Office\Crm\OfficeCrmDirectProjectTransfer::MANUAL_CONFIRMATION
    || (int)$manualProof['contract_amount_ex_vat_cents']!==125025
    || (int)$manualProof['accepted_by_operator_id']!==7 || !$manualProof['accepted_at']) {
    throw new RuntimeException('Manual acceptance not auditable');
}
if ($accept->transferManuallyConfirmedForOperator(7,106,'9999')!==$manualProject
    || (int)$db->query('SELECT contract_amount_ex_vat_cents FROM office_commercial_acceptances WHERE opportunity_id=106')->fetchColumn()!==125025) {
    throw new RuntimeException('Manual transfer should not duplicate or change the contract amount');
}
$db->exec("INSERT INTO office_commercial_acceptances (opportunity_id,acceptance_kind,evidence_reference,accepted_by_operator_id,accepted_at,contract_amount_ex_vat_cents,idempotency_key) VALUES(107,'direct_order','arbitrary reference',7,CURRENT_TIMESTAMP,12500,'invalid-proof')");
expectReject(fn()=>$accept->transferForOperator(7,107),'arbitrary reference not manual confirmation');
$db->exec("INSERT INTO office_document_contexts VALUES(20,'organization','6','contractual')");
expectReject(fn()=>$accept->transferForOperator(7,108,20,'1250'),'document with conflicting context');
echo "CRM_DIRECT_NATIVE_TRANSFER_ROUNDTRIP=PASS\n";

require_once dirname(__DIR__).'/src/Crm/OfficeDealContract.php';
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_CRM_DEAL_MUTATION_HISTORY_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_AWARD_HISTORY_SCHEMA_VERIFIED=disabled');
putenv('OFFICE_CRM_DEAL_EVALUATION_SCHEMA_VERIFIED=disabled');
$db->exec("ALTER TABLE office_crm_opportunities ADD COLUMN revision INTEGER DEFAULT 1;
CREATE TABLE office_crm_deal_mutation_history(opportunity_id INTEGER,actor_id INTEGER,data_version INTEGER,field_code TEXT,old_value TEXT,new_value TEXT,source TEXT);
CREATE TABLE office_crm_opportunity_stage_events(opportunity_id INTEGER,actor_operator_id INTEGER,old_stage TEXT,new_stage TEXT);");
$contract=new \Brebo\Office\Crm\OfficeDealContract($db);
$op=['id'=>102,'revision'=>1,'relation_id'=>5,'stage'=>'prospect','currency'=>'EUR'];
$fields=['amount'=>'1245,75','date'=>'2026-12-01','revision'=>'1'];
expectReject(fn()=>$contract->save($op,7,$fields,null,true),'contract requires confirmation');
expectReject(fn()=>$contract->save($op,9,$fields,null,false),'CRM write');
$contract->save($op,7,$fields,null,false);
if($db->query('SELECT stage FROM office_crm_opportunities WHERE id=102')->fetchColumn()!=='prospect')throw new RuntimeException('Draft changed stage');
$fields['confirmed']='1';
expectReject(fn()=>$contract->save($op,7,$fields,null,true),'stale deal');
$op['revision']=2;$fields['revision']='2';
$contract->save($op,7,$fields,null,true);
if($db->query('SELECT stage FROM office_crm_opportunities WHERE id=102')->fetchColumn()!=='won'||!$contract->latest(102)['confirmed'])throw new RuntimeException('Award failed');
$stageWriter=new \Brebo\Office\Crm\OfficeCrmOpportunityRepository($db);
if(!$stageWriter->transition(102,'won','opportunity',7,null,'won',3)||!$contract->latest(102)['confirmed'])throw new RuntimeException('Reopen lost contract');
if(($contract::recognize('Opdrachtsom EUR 1.245,75 excl. btw')['amount']??null)!=='1245,75')throw new RuntimeException('Mail amount');
if($contract::recognize('Opdrachtsom EUR 123 incl. btw')!==[])throw new RuntimeException('Ambiguous amount');
echo "DEAL_CONTRACT_PHASE_PASS\n";
