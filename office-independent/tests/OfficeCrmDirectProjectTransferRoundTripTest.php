<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Crm/OfficeCrmDirectProjectTransfer.php';
use Brebo\Office\Crm\OfficeCrmDirectProjectTransfer;

if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) {
    throw new RuntimeException('SQLite PDO driver required for direct transfer test');
}
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys=ON');
$db->exec("CREATE TABLE office_crm_opportunities (id INTEGER PRIMARY KEY,relation_id INTEGER,title TEXT,stage TEXT,status TEXT)");
$db->exec("CREATE TABLE office_projects (id INTEGER PRIMARY KEY,title TEXT,status TEXT)");
$db->exec("CREATE TABLE office_crm_direct_project_transfers (opportunity_id INTEGER PRIMARY KEY,project_id INTEGER UNIQUE,relation_id INTEGER)");
$db->exec("CREATE TABLE office_calc_crm_acceptance_transfers (crm_opportunity_id INTEGER,office_project_id INTEGER)");
$db->exec("INSERT INTO office_crm_opportunities VALUES (1,5,'Directe opdracht','won','closed'),(2,5,'Nog niet gegund','proposal','open')");
$db->exec(<<<'SQL'
CREATE TABLE office_project_contracts (
    id INTEGER PRIMARY KEY, office_project_id INTEGER, contract_number TEXT, client_name TEXT,
    contract_amount TEXT, currency TEXT, status TEXT, signed_at TEXT, created_at TEXT
);
CREATE TABLE office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER UNIQUE,direct_project_id INTEGER UNIQUE);
CREATE TABLE office_quotations(id INTEGER,opportunity_id INTEGER,status TEXT);
CREATE TABLE office_calc_crm_drafts(id INTEGER,opportunity_id INTEGER);
CREATE TABLE office_commercial_acceptances(opportunity_id INTEGER UNIQUE,quotation_id INTEGER,acceptance_kind TEXT,evidence_document_id INTEGER,evidence_reference TEXT,accepted_by_operator_id INTEGER,accepted_at TEXT,contract_amount_ex_vat_cents INTEGER,idempotency_key TEXT UNIQUE);
CREATE TABLE office_documents(id INTEGER,original_id INTEGER,lifecycle_status TEXT);
CREATE TABLE office_document_originals(id INTEGER,sha256 TEXT,byte_size INTEGER);
CREATE TABLE office_document_contexts(document_id INTEGER,context_type TEXT,context_id TEXT,relation_role TEXT);
INSERT INTO office_documents VALUES(20,21,'active');
INSERT INTO office_document_originals VALUES(21,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',100);
INSERT INTO office_document_contexts VALUES(20,'organization','5','contractual');
INSERT INTO office_commercial_acceptances VALUES(1,NULL,'direct_order',20,NULL,7,CURRENT_TIMESTAMP,12500,'direct-1');
SQL
);
$service=new OfficeCrmDirectProjectTransfer($db);
$calls=0;
$create=static function(PDO $connection,array $opportunity) use (&$calls):int {
    $calls++;
    $stmt=$connection->prepare("INSERT INTO office_projects (title,status) VALUES (?,'preparation')");
    $stmt->execute([$opportunity['title']]);
    return (int)$connection->lastInsertId();
};
putenv('OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED=enabled');
$id=$service->transfer(1,$create);
if ($id<1 || $service->transfer(1,$create)!==$id || $calls!==1) {
    throw new RuntimeException('Direct transfer is not idempotent');
}
$contracts=$db->query('SELECT office_project_id,contract_number,contract_amount,status FROM office_project_contracts')->fetchAll(PDO::FETCH_ASSOC);
if (count($contracts)!==1 || (int)$contracts[0]['office_project_id']!==$id
    || $contracts[0]['contract_number']!=='G-000001-01' || $contracts[0]['contract_amount']!=='125.00'
    || $contracts[0]['status']!=='accepted') {
    throw new RuntimeException('Direct transfer did not release an exact Finance contract');
}
putenv('OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED');
$denied=false;
try { $service->transfer(2,$create); } catch (DomainException $e) { $denied=true; }
if (!$denied || $calls!==1) throw new RuntimeException('Unaccepted opportunity created a project');
$db->prepare('DELETE FROM office_projects WHERE id=?')->execute([$id]);
$denied=false;
try { $service->transfer(1,$create); } catch (DomainException $e) { $denied=true; }
if (!$denied || $calls!==1) throw new RuntimeException('Orphaned transfer was accepted');
echo "CRM_DIRECT_PROJECT_TRANSFER_ROUNDTRIP=PASS\n";
