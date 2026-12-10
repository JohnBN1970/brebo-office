<?php
declare(strict_types=1);

// Isolated real-MySQL regression for Deal-owned intake. Never use live Office DB.
require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealIntake.php';
require_once dirname(__DIR__, 2).'/scripts/deployment/office_test_deal_intake_migration.php';
use Brebo\Office\Crm\OfficeCrmDealIntake;

$dsn = (string)(getenv('DEAL_INTAKE_TEST_DSN') ?: '');
if (!str_contains($dsn, 'dbname=office_deal_intake_ci;')
    || !str_contains($dsn, 'host=127.0.0.1;')) {
    throw new RuntimeException('ISOLATED_DEAL_INTAKE_DB_REQUIRED');
}
$db = new PDO($dsn, (string)getenv('DEAL_INTAKE_TEST_USER'), (string)getenv('DEAL_INTAKE_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES=>false,
]);
$db->exec("CREATE TABLE office_crm_opportunities (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 status VARCHAR(16) NOT NULL DEFAULT 'open'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE office_development_migrations (
 migration_id VARCHAR(190) PRIMARY KEY,
 checksum CHAR(64) NOT NULL,
 applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB");
$sourceRoot = dirname(__DIR__);
officeTestMigrateDealIntake($db, $sourceRoot);
officeTestMigrateDealIntake($db, $sourceRoot); // checksum-guarded idempotence
$db->exec("INSERT INTO office_crm_opportunities (id,status) VALUES (10,'open'),(20,'open')");
$service = new OfficeCrmDealIntake($db);
$assert = static function(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('DEAL_INTAKE_ASSERT: '.$message);
};
$assert($service->load(10) === ['revision'=>0,'data'=>[]], 'new Deal must be empty');
$revision = $service->save(10, 4, 0, [
    'scope'=>'Kozijnen vervangen', 'materials'=>'Hout', 'uncertainties'=>'Maatvoering ontbreekt',
], 'Aanvulling na klantgesprek');
$assert($revision === 1, 'initial revision');
$loaded = $service->load(10);
$assert($loaded['revision'] === 1 && $loaded['data']['materials'] === 'Hout', 'persisted fields');
$assert($service->load(20) === ['revision'=>0,'data'=>[]], 'no cross-Deal leakage');
$assert($service->save(10, 6, 1, ['materials'=>'Aluminium', 'uncertainties'=>''], 'Materiaal bevestigd') === 2, 'next revision');
$assert($service->load(10)['data']['scope'] === 'Kozijnen vervangen', 'untouched fields kept');
$assert($service->load(10)['data']['uncertainties'] === '', 'explicit empty field retained');
$expectFailure = static function(callable $run, string $reason) use ($assert): void {
    try { $run(); } catch (DomainException $e) { return; }
    $assert(false, $reason);
};
$expectFailure(static fn()=> $service->save(10, 5, 1, ['scope'=>'Stale'], 'Test'), 'stale revision must fail');
$expectFailure(static fn()=> $service->save(10, 5, 2, ['unknown'=>'Not allowed'], 'Test'), 'unknown field must fail');
$expectFailure(static fn()=> $service->save(10, 5, 2, ['scope'=>'Unchanged'], ''), 'reason required');
$db->exec("UPDATE office_crm_opportunities SET status='closed' WHERE id=10");
$expectFailure(static fn()=> $service->save(10, 5, 2, ['scope'=>'Closed'], 'Test'), 'closed Deal must fail');
$assert($service->load(10)['revision'] === 2, 'failed writes must not advance revision');
$events = $db->query('SELECT revision, actor_operator_id, reason FROM office_crm_deal_intake_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$assert(count($events) === 2 && (int)$events[0]['revision'] === 1 && (int)$events[1]['actor_operator_id'] === 6,
    'immutable author and revision audit');
$source = file_get_contents($sourceRoot.'/public/office-crm-opportunity-transition.php');
foreach (['save_deal_intake','OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED', "item['status']!=='open'",'hash_equals', 'intake_reason'] as $token) {
    $assert(str_contains($source, $token), 'controller gate: '.$token);
}
echo "CRM_DEAL_INTAKE_MYSQL_AND_HTTP_CONTRACTS_PASS\n";
