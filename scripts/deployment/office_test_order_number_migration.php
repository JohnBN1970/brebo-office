<?php
declare(strict_types=1);

function officeTestMigrateOrderNumberSeries(PDO $db): void
{
    // Quotation identities extend the SAME numeric series as C and G. This is a
    // separate schema version: never rewrite the v1 migration checksum.
    $numberV2 = 'crm-order-number-series-quotation-v2';
    $numberV2Definition = 'quotation_id BIGINT UNSIGNED NULL UNIQUE; exactly-one C/O/G CHECK';
    $numberV2Hash = hash('sha256', $numberV2Definition);
    $lookup = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$numberV2]);
    $priorNumberV2 = $lookup->fetchColumn();
    if ($priorNumberV2 !== false && !hash_equals((string)$priorNumberV2, $numberV2Hash)) {
        throw new RuntimeException('ORDER_SERIES_V2_CHECKSUM_CHANGED');
    }
    $columnQuery = $db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_order_number_series' AND COLUMN_NAME='quotation_id'");
    $quotationColumnExists = $columnQuery->fetchColumn() !== false;
    // MariaDB allows the same CHECK name on different tables in a schema.
    $tableMatch = stripos($db->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB') !== false
        ? ' AND cc.TABLE_NAME=tc.TABLE_NAME' : '';
    $checks = $db->query("SELECT tc.CONSTRAINT_NAME, cc.CHECK_CLAUSE
        FROM information_schema.TABLE_CONSTRAINTS tc
        JOIN information_schema.CHECK_CONSTRAINTS cc
          ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME$tableMatch
        WHERE tc.TABLE_SCHEMA=DATABASE() AND tc.TABLE_NAME='office_order_number_series'
          AND tc.CONSTRAINT_TYPE='CHECK'")->fetchAll(PDO::FETCH_ASSOC);
    $checkClause = strtolower($checks[0]['CHECK_CLAUSE'] ?? '');
    if (count($checks) !== 1 || !str_contains($checkClause, 'calculation_id')
        || !str_contains($checkClause, 'direct_project_id')) {
        throw new RuntimeException('ORDER_SERIES_CHECK_REQUIRES_MANUAL_REVIEW');
    }
    $check = (string)$checks[0]['CONSTRAINT_NAME'];
    if (!preg_match('/^[A-Za-z0-9_]+$/D', $check)) {
        throw new RuntimeException('ORDER_SERIES_UNSAFE_CHECK_NAME');
    }
    if (!$quotationColumnExists) {
        // MySQL DDL is not transactional: use the isolated restore test before this
        // step. One ALTER replaces the old check and adds the third nullable source.
        $db->exec('ALTER TABLE office_order_number_series DROP CONSTRAINT `'.$check.'`,
            ADD COLUMN quotation_id BIGINT UNSIGNED NULL UNIQUE,
            ADD CONSTRAINT chk_order_number_one_source CHECK (
                (calculation_id IS NOT NULL) + (direct_project_id IS NOT NULL) +
                (quotation_id IS NOT NULL) = 1
            )');
    } elseif ($check !== 'chk_order_number_one_source' || !str_contains($checkClause, 'quotation_id')) {
        throw new RuntimeException('ORDER_SERIES_V2_PARTIAL_SCHEMA_REQUIRES_REVIEW');
    }
    $db->query('SELECT quotation_id FROM office_order_number_series LIMIT 0');
    $record = $db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
    $record->execute([$numberV2, $numberV2Hash]);
}
