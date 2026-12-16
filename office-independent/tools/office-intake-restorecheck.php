<?php
declare(strict_types=1);

/**
 * Office intake isolated restore migration and verification.
 * Run on a checked-out copy of the exact PR branch, never from a deployed release.
 * This command refuses any schema other than the dedicated restore-check database.
 */
require_once dirname(__DIR__) . '/src/Intake/OfficeCanonicalIntakeSchema.php';
require_once dirname(__DIR__) . '/src/Crm/OfficeIntakeLeadLinkSchema.php';

use Brebo\Office\Intake\OfficeCanonicalIntakeSchema;
use Brebo\Office\Crm\OfficeIntakeLeadLinkSchema;

const RESTORE_DB = 'brebo_office_restorecheck_20261207';
const TABLES = [
    'office_intake_requests',
    'office_intake_request_disciplines',
    'office_intake_attribution',
    'office_intake_events',
    'office_intake_lead_links',
];
function assertGate(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
try {
    assertGate(PHP_SAPI === 'cli', 'CLI_ONLY');
    assertGate(($argv[1] ?? '') === '--isolated-restore', 'EXPLICIT_RESTORE_FLAG_REQUIRED');
    $dsn = getenv('OFFICE_RESTORE_CHECK_DSN');
    assertGate(is_string($dsn) && preg_match('/(?:^|;)dbname=brebo_office_restorecheck_20261207(?:;|$)/D', $dsn) === 1, 'RESTORE_DSN_REJECTED');
    $db = new PDO($dsn, getenv('OFFICE_RESTORE_CHECK_USER') ?: '', getenv('OFFICE_RESTORE_CHECK_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    assertGate($db->query('SELECT DATABASE()')->fetchColumn() === RESTORE_DB, 'DATABASE_SCOPE_REJECTED');
    $existing = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    $present = array_intersect(TABLES, $existing);
    assertGate(count($present) === 0 || count($present) === 5, 'PARTIAL_MIGRATION_DETECTED');
    $expectedBefore = count($present) === 0 ? 157 : 162;
    assertGate(count($existing) === $expectedBefore, 'UNEXPECTED_BASELINE_TABLE_COUNT');
    foreach (['office_crm_leads', 'office_crm_relations', 'office_buildings', 'office_operator_accounts'] as $required) {
        assertGate(in_array($required, $existing, true), 'MISSING_PARENT_' . $required);
    }
    foreach (['office_crm_leads', 'office_crm_relations', 'office_buildings'] as $parent) {
        $statement = $db->prepare('SELECT data_type, column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name=? AND column_name=?');
        $statement->execute([$parent, 'id']);
        $col = $statement->fetch(PDO::FETCH_ASSOC);
        assertGate(is_array($col) && strtolower((string)$col['data_type']) === 'bigint' && str_contains(strtolower((string)$col['column_type']), 'unsigned'), 'PARENT_KEY_INCOMPATIBLE_' . $parent);
    }
    echo "DATABASE_SCOPE=PASS\nBASELINE_TABLES={$expectedBefore}\n";
    if (count($present) === 0) {
        foreach (array_merge(OfficeCanonicalIntakeSchema::statements(), OfficeIntakeLeadLinkSchema::statements()) as $sql) {
            $db->exec($sql);
        }
        echo "MIGRATION=APPLIED\n";
    } else {
        echo "MIGRATION=ALREADY_PRESENT\n";
    }
    $after = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    assertGate(count($after) === 162 && count(array_intersect(TABLES, $after)) === 5, 'TABLE_VERIFICATION_FAILED');
    $foreignKeys = $db->query("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema=DATABASE() AND table_name IN ('office_intake_requests','office_intake_request_disciplines','office_intake_attribution','office_intake_events','office_intake_lead_links')")->fetchColumn();
    assertGate((int)$foreignKeys === 7, 'FOREIGN_KEYS_VERIFICATION_FAILED');
    $statement = $db->query("SELECT COUNT(*) FROM office_operator_accounts WHERE active=1 AND can_edit_crm=1");
    echo "ACTIVE_CRM_EDIT_OPERATORS=" . (int)$statement->fetchColumn() . "\n";
    // Exercise foreign-key enforcement without creating permanent test data.
    $db->beginTransaction();
    try {
        $db->exec("INSERT INTO office_intake_attribution (request_id,campaign_source_code) VALUES (18446744073709551614,'restorecheck')");
        throw new RuntimeException('INVALID_FOREIGN_KEY_ACCEPTED');
    } catch (PDOException $expected) {
        assertGate((string)$expected->getCode() === '23000', 'UNEXPECTED_FK_ERROR');
    } finally {
        $db->rollBack();
    }
    echo "INTAKE_TABLES=5\nFOREIGN_KEYS=7\nFOREIGN_KEY_ENFORCEMENT=PASS\nTOTAL_TABLES=162\nRESTORE_MIGRATION=PASS\n";
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'RESTORE_MIGRATION=FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
