<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Crm/OfficeCrmDocumentContextAccess.php';

use Brebo\Office\Crm\OfficeCrmDocumentContextAccess;

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE office_operator_accounts (id INTEGER PRIMARY KEY, active INTEGER NOT NULL, can_edit_crm INTEGER NOT NULL)');
$db->exec('CREATE TABLE office_crm_relations (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE office_crm_opportunities (id INTEGER PRIMARY KEY, relation_id INTEGER NOT NULL, status TEXT NOT NULL, stage TEXT NOT NULL)');
$db->exec("INSERT INTO office_operator_accounts VALUES (1,1,1),(2,1,0),(3,0,1)");
$db->exec('INSERT INTO office_crm_relations VALUES (20),(21)');
$db->exec("INSERT INTO office_crm_opportunities VALUES (23,20,'open','prospect'),(24,21,'closed','won')");
$access = new OfficeCrmDocumentContextAccess($db);
$expected = [
    ['context_type' => 'opportunity', 'context_id' => '23'],
    ['context_type' => 'organization', 'context_id' => '20'],
];

$db->exec("CREATE TABLE office_module_permissions (
    operator_id INTEGER NOT NULL,
    module TEXT NOT NULL,
    permission TEXT NOT NULL,
    PRIMARY KEY(operator_id,module,permission)
)");
$db->exec("INSERT INTO office_module_permissions
    SELECT id,'crm','read_all'
    FROM office_operator_accounts WHERE active=1");
$db->exec("INSERT INTO office_module_permissions
    SELECT id,'crm','edit'
    FROM office_operator_accounts
    WHERE active=1 AND can_edit_crm=1");

if ($access->contextsForOpportunity(1, 23, 'upload') !== $expected) {
    throw new RuntimeException('authorized CRM deal contexts mismatch');
}
if ($access->contextsForOpportunity(1, 23, 'read') !== $expected) {
    throw new RuntimeException('readable CRM deal contexts mismatch');
}
foreach ([[2,23,'upload'],[3,23,'read'],[1,24,'upload'],[1,999,'read'],[1,23,'delete']] as [$actor,$deal,$action]) {
    try {
        $access->contextsForOpportunity($actor,$deal,$action);
        throw new LogicException('unexpected_crm_document_context_grant');
    } catch (RuntimeException $error) {
        if ($error instanceof LogicException || $error->getMessage() !== 'crm_document_context_denied') {
            throw $error;
        }
    }
}
echo "OFFICE_CRM_DOCUMENT_CONTEXT_ACCESS_OK\n";
