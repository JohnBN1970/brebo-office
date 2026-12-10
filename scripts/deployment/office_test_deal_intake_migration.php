<?php
declare(strict_types=1);

/**
 * Registered additive schema for Deal intake on the isolated shared Office-test
 * installer. VPS deployment does not execute this function; its DB requires a
 * separately approved, audited preflight. Never set runtime flags here.
 */
function officeTestMigrateDealIntake(PDO $db, string $candidate): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        || !in_array((string)$db->query('SELECT DATABASE()')->fetchColumn(),
            ['u213420663_office_test', 'office_deal_intake_ci'], true)) {
        throw new RuntimeException('DEAL_INTAKE_MIGRATION_ENVIRONMENT_DENIED');
    }
    $source = $candidate.'/deployment/sql/office-crm-deal-intake.sql';
    if (!is_file($source) || is_link($source)) throw new RuntimeException('DEAL_INTAKE_MIGRATION_SOURCE_MISSING');
    $sql = file_get_contents($source);
    if (!is_string($sql)) throw new RuntimeException('DEAL_INTAKE_MIGRATION_SOURCE_INVALID');
    $statements = array_values(array_filter(array_map('trim', explode(';', $sql))));
    $tables = ['office_crm_deal_intake', 'office_crm_deal_intake_events'];
    if (count($statements) !== count($tables) || substr_count($sql, ';') !== 2) {
        throw new RuntimeException('DEAL_INTAKE_UNREVIEWED_MIGRATION');
    }
    foreach ($tables as $i => $table) {
        if (!str_starts_with($statements[$i], 'CREATE TABLE IF NOT EXISTS '.$table.' (')
            || !str_ends_with($statements[$i], ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) {
            throw new RuntimeException('DEAL_INTAKE_UNREVIEWED_DDL='.$table);
        }
    }
    // A foreign-key installation requires the same type/signedness as the parent.
    $parentType = $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_opportunities' AND COLUMN_NAME='id'")->fetchColumn();
    if (strtolower((string)$parentType) !== 'bigint unsigned') {
        throw new RuntimeException('DEAL_INTAKE_PARENT_UNVERIFIED');
    }
    $id = 'crm-deal-intake-v1';
    $hash = hash('sha256', $sql);
    $lookup = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);
    $previous = $lookup->fetchColumn();
    if ($previous !== false && !hash_equals((string)$previous, $hash)) {
        throw new RuntimeException('DEAL_INTAKE_MIGRATION_CHECKSUM_CHANGED');
    }
    $found = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE()
          AND TABLE_NAME IN ('office_crm_deal_intake','office_crm_deal_intake_events')")->fetchAll(PDO::FETCH_COLUMN);
    if ($previous === false && $found !== []) throw new RuntimeException('DEAL_INTAKE_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
    if ($found !== [] && count($found) !== 2) throw new RuntimeException('DEAL_INTAKE_PARTIAL_SCHEMA_REVIEW_REQUIRED');
    foreach ($statements as $statement) $db->exec($statement);
    $expected = [
        'office_crm_deal_intake'=>['opportunity_id','revision','data_json','updated_by','updated_at'],
        'office_crm_deal_intake_events'=>['id','opportunity_id','revision','actor_operator_id','reason','data_json','created_at'],
    ];
    $columns = $db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
    foreach ($expected as $table => $names) {
        $columns->execute([$table]);
        if ($columns->fetchAll(PDO::FETCH_COLUMN) !== $names) throw new RuntimeException('DEAL_INTAKE_SCHEMA_COLUMNS_UNVERIFIED='.$table);
        $fk = $db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='opportunity_id'
              AND REFERENCED_TABLE_NAME='office_crm_opportunities'");
        $fk->execute([$table]);
        if ((int)$fk->fetchColumn() !== 1) throw new RuntimeException('DEAL_INTAKE_PARENT_FK_UNVERIFIED='.$table);
    }
    $index = $db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_intake_events'
          AND INDEX_NAME='uq_deal_intake_revision' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    if ($index !== ['opportunity_id', 'revision']) throw new RuntimeException('DEAL_INTAKE_REVISION_INDEX_UNVERIFIED');
    $record = $db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
    $record->execute([$id, $hash]);
    echo "OFFICE_TEST_DEAL_INTAKE_SCHEMA_PASS\n";
}
