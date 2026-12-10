<?php
declare(strict_types=1);

use Brebo\Office\Project\OfficeProjectmanagerRepository;

require_once __DIR__.'/../src/Project/OfficeProjectmanagerRepository.php';

// Dedicated disposable database only; never use the Office runtime DSN.
$dsn = getenv('PROJECTMANAGER_TEST_DSN');
if (!is_string($dsn) || !preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1)(?:;port=3307)?;dbname=brebo_projectmanager_ci(?:;charset=utf8mb4)?$/D', $dsn)) {
    throw new RuntimeException('Dedicated local Projectmanager CI database required.');
}
$db = new PDO($dsn, getenv('PROJECTMANAGER_TEST_USER') ?: '', getenv('PROJECTMANAGER_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_projectmanager_ci') {
    throw new RuntimeException('Wrong database.');
}
if ((int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() !== 0) {
    throw new RuntimeException('Empty disposable database required.');
}
$db->exec('CREATE TABLE office_projects (id BIGINT UNSIGNED PRIMARY KEY, code VARCHAR(32), title VARCHAR(128), status VARCHAR(32))');
$db->exec('CREATE TABLE office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY, active TINYINT NOT NULL, can_edit_crm TINYINT NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE office_project_memberships (project_id BIGINT UNSIGNED, operator_id BIGINT UNSIGNED, permission VARCHAR(16))');
$db->exec("INSERT INTO office_projects VALUES (1,'CI-1','Fictief project 1','active'),(2,'CI-2','Fictief project 2','active')");
$db->exec('INSERT INTO office_operator_accounts (id,active) VALUES (1,1),(2,1),(3,0),(4,1)');
$db->exec("INSERT INTO office_project_memberships VALUES (1,1,'manage'),(1,2,'read'),(1,3,'manage'),(2,4,'manage')");
$sql = file_get_contents(__DIR__.'/../schema/20261206_projectmanager.sql');
foreach (explode(';', $sql) as $statement) {
    if (trim($statement) !== '') $db->exec($statement);
}
$repo = new OfficeProjectmanagerRepository($db);
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function denied(callable $fn): void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Expected rejection');
}
check($repo->save(1,1,'memo','test','Fixture',['value'=>1],0) === 1,'Create revision');
check($repo->save(1,1,'memo','test','Fixture',['value'=>2],1) === 2,'Update revision');
denied(fn() => $repo->save(1,1,'memo','test','Fixture',['value'=>3],1));
denied(fn() => $repo->save(1,2,'memo','test','Fixture',[],2));
denied(fn() => $repo->list(1,3,'memo'));
denied(fn() => $repo->list(1,4,'memo'));
denied(fn() => $repo->list(1,1,'invalid'));
check(count($repo->list(1,2,'memo')) === 1,'Read membership');
check($repo->list(2,4,'memo') === [],'Project isolation');
check((int)$db->query('SELECT COUNT(*) FROM office_projectmanager_history')->fetchColumn() === 2,'History and rejected writes');
$row = $repo->list(1,1,'memo')[0];
check((int)$row['revision'] === 2 && json_decode($row['payload'],true)['value'] === 2,'Preserved revision');
check(count($repo->history(1,2,'memo','test')) === 2,'History visible to project reader');
denied(fn() => $repo->history(1,4,'memo','test'));
require_once __DIR__.'/../src/Documents/OfficeDocumentRegistry.php';
foreach (\Brebo\Office\Documents\OfficeDocumentRegistry::schema() as $statement) $db->exec($statement);
$db->exec("INSERT INTO office_document_originals (id,sha256,storage_provider,storage_key,byte_size) VALUES (1,REPEAT('0',64),'office_private','fixture-document',1)");
$db->exec("INSERT INTO office_documents (id,original_id,title,original_filename,mime_type,lifecycle_status) VALUES
 (1,1,'Document 1','fixture.txt','text/plain','active'),(2,1,'Document 2','fixture.txt','text/plain','active'),
 (3,1,'Document 3','fixture.txt','text/plain','active'),(4,1,'Document 4','fixture.txt','text/plain','archived')");
$db->exec("INSERT INTO office_document_contexts (document_id,context_type,context_id,relation_role) VALUES
 (1,'project','1','origin'),(2,'project','2','origin'),(3,'project','1','origin'),(3,'project','2','origin'),(4,'project','1','origin')");
foreach ([2,3,4] as $documentId) {
    denied(fn() => $repo->save(1,1,'contract_version','invalid-'.$documentId,'Fixture',
        ['documentId'=>$documentId,'status'=>'Concept'],0,$documentId));
}
check($repo->list(1,1,'contract_version') === [],'Rejected links leave no contracts');
check($repo->save(1,1,'contract_version','contract-1','Fixture',['documentId'=>1,'status'=>'Ondertekend'],0,1) === 1,'Contract links a project document');
denied(fn() => $repo->save(1,1,'contract_version','contract-1','Fixture',['documentId'=>1,'status'=>'Concept'],1,1));
check((int)$db->query('SELECT COUNT(*) FROM office_projectmanager_document_links WHERE project_id=1 AND document_id=1')->fetchColumn() === 1,'One persisted document link');
$db->exec('CREATE TABLE office_module_permissions (operator_id BIGINT UNSIGNED, module VARCHAR(32), permission VARCHAR(32))');
$db->exec("INSERT INTO office_module_permissions VALUES (1,'finance','read'),(1,'finance','draft_edit')");
denied(fn() => $repo->list(1,2,'contractor_term'));
$term = ['state'=>'Concept','amount'=>'100.00','reference'=>'Fictieve termijnstaat'];
$saveTerm = fn(array $payload, int $revision) => $repo->save(1,1,'contractor_term','term-1','Termijn 1',$payload,$revision);
check($saveTerm($term,0) === 1,'Register contractor term');
denied(fn() => $saveTerm(array_replace($term,['state'=>'Extern betaald']),1));
$term = array_replace($term,['state'=>'Gecontroleerd','checked'=>'90.00','checkReference'=>'CI-controle']);
check($saveTerm($term,1) === 2,'Record verified amount');
$advice = array_replace($term,['state'=>'Geadviseerd','advice'=>'90.00','adviceReference'=>'CI-advies']);
denied(fn() => $saveTerm(array_replace($advice,['advice'=>'100.00']),2));
denied(fn() => $saveTerm(array_replace($advice,['reference'=>'Overschreven bron']),2));
check($saveTerm($advice,2) === 3,'Record pay advice');
$decision = array_replace($advice,['state'=>'Akkoord opdrachtgever','decisionReference'=>'CI-besluit']);
check($saveTerm($decision,3) === 4,'Record external approval');
$paid = array_replace($decision,['state'=>'Extern betaald','paid'=>'90.00','paymentReference'=>'CI-betaalbewijs']);
check($saveTerm($paid,4) === 5,'Record payment confirmation');
$memo = ['id'=>'memo-ci-history','kind'=>'Memo','title'=>'Fixture','date'=>'2027-01-03'];
$repo->save(1,1,'restpoints','main','Dossier',[$memo],0);
$rest = ['id'=>'rest-ci-history','kind'=>'Restpunten','title'=>'Punt'];
$repo->save(1,1,'restpoints','main','Dossier',[$memo,$rest],1);
$repo->save(1,1,'restpoints','main','Dossier',[$memo,array_replace($rest,['archivedAt'=>'2027-01-03'])],2);
check(array_map('intval',array_column($repo->history(1,2,'restpoints','main','memo-ci-history'),'revision')) === [1],'Only changes to selected document');
$schedule = ['every'=>7,'first'=>'2027-03-28','time'=>'09:00','recipients'=>'test@example.invalid','dispatch'=>true];
$localMorning = new DateTimeImmutable('2027-03-28T07:01:00Z');
check(\Brebo\Office\Project\OfficeProjectmanagerReport::due($schedule,$localMorning) === ['2027-03-22','2027-03-28'],'Report due with Amsterdam DST');
check(\Brebo\Office\Project\OfficeProjectmanagerReport::due($schedule,$localMorning->modify('-2 minutes')) === null,'No report before local time');
check($repo->save(1,1,'report_schedule','main','Rapportage',$schedule,0) === 1,'Persist report schedule');
denied(fn() => $repo->save(2,4,'report_schedule','main','Rapportage',array_replace($schedule,['includeFinance'=>true]),0));
$report = \Brebo\Office\Project\OfficeProjectmanagerReport::text('Fictief project',['2027-03-22','2027-03-28'],[],[],[],
    ['depot'=>['budget'=>'125.00','deposit'=>'100.00'],'terms'=>[$paid]]);
check(str_contains($report,'Vastgelegd bouwdepot € 100,00') && str_contains($report,'Extern bevestigd betaald € 90,00'),'Optional financial report figures');

denied(fn() => $repo->save(1,1,'report_schedule','main','Rapportage',array_replace($schedule,['recipients'=>'invalid']),1));
$db->exec('UPDATE office_operator_accounts SET can_edit_crm=1 WHERE id=1');
$db->exec('CREATE TABLE office_crm_direct_project_transfers (opportunity_id BIGINT UNSIGNED, relation_id BIGINT UNSIGNED, project_id BIGINT UNSIGNED)');
$db->exec('CREATE TABLE office_calc_crm_acceptance_transfers (crm_opportunity_id BIGINT UNSIGNED, office_project_id BIGINT UNSIGNED)');
$db->exec('CREATE TABLE office_crm_opportunities (id BIGINT UNSIGNED PRIMARY KEY, relation_id BIGINT UNSIGNED)');
$db->exec('CREATE TABLE office_crm_relations (id BIGINT UNSIGNED PRIMARY KEY, display_name VARCHAR(128))');
$db->exec('CREATE TABLE office_crm_relation_contacts (relation_id BIGINT UNSIGNED, contact_id BIGINT UNSIGNED, is_primary TINYINT)');
$db->exec('CREATE TABLE office_crm_contact_people (id BIGINT UNSIGNED PRIMARY KEY, given_name VARCHAR(128), family_name VARCHAR(128), email VARCHAR(254), status VARCHAR(32))');
$db->exec('INSERT INTO office_crm_direct_project_transfers VALUES (1,1,1)');
$db->exec('INSERT INTO office_crm_opportunities VALUES (1,1)');
$db->exec("INSERT INTO office_crm_relations VALUES (1,'Fictieve VvE')");
$db->exec('INSERT INTO office_crm_relation_contacts VALUES (1,1,1)');
$db->exec("INSERT INTO office_crm_contact_people VALUES (1,'Fictieve','Contactpersoon','contact@example.invalid','active')");
$db->exec('CREATE TABLE office_operator_sessions (token_hash CHAR(64) PRIMARY KEY, operator_id BIGINT UNSIGNED, expires_at DATETIME, revoked_at DATETIME NULL)');
foreach ([1,2,4] as $operatorId) {
    $q=$db->prepare('INSERT INTO office_operator_sessions VALUES (?, ?, ?, NULL)');
    $q->execute([hash('sha256','projectmanager-ci-fictional-session-'.$operatorId),$operatorId,gmdate('Y-m-d H:i:s',time()+600)]);
}
echo "PROJECTMANAGER_STORAGE_CONTRACT=PASS\n";
