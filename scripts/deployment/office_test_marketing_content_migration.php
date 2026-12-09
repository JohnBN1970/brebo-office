<?php
declare(strict_types=1);

/** Called only by the existing isolated installer; no accounts or flags are changed. */
function officeTestMigrateMarketingContent(PDO $db, string $candidate): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        || !in_array((string)$db->query('SELECT DATABASE()')->fetchColumn(), ['u213420663_office_test','office_marketing_content_ci'], true)) {
        throw new RuntimeException('MARKETING_MIGRATION_ENVIRONMENT_DENIED');
    }
    $file = $candidate.'/schema/20261209_marketing_content_revisions.sql';
    if (!is_file($file) || is_link($file)) throw new RuntimeException('MARKETING_MIGRATION_SOURCE_MISSING');
    $sql = file_get_contents($file);
    if (!is_string($sql) || !str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS office_marketing_content_revisions (')
        || substr_count($sql, ';') !== 1 || !str_ends_with(trim($sql), ';')) throw new RuntimeException('UNREVIEWED_MARKETING_MIGRATION');
    $id = 'marketing-content-revisions-v1';
    $hash = hash('sha256', $sql);
    $lookup = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);
    $previous = $lookup->fetchColumn();
    if ($previous !== false && !hash_equals((string)$previous, $hash)) throw new RuntimeException('MARKETING_MIGRATION_CHECKSUM_CHANGED');
    $exists = $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_marketing_content_revisions'")->fetchColumn() !== false;
    if ($exists && $previous === false) throw new RuntimeException('UNREGISTERED_MARKETING_SCHEMA');
    if (!$exists) $db->exec($sql);
    $columns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_marketing_content_revisions' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    if ($columns !== ['content_id','revision','actor_id','content_author_id','project_id','action','state','draft_json','content_hash','reviewed_revision','approved_by','note','created_at']) {
        throw new RuntimeException('MARKETING_SCHEMA_COLUMNS_UNVERIFIED');
    }
    $primary = $db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_marketing_content_revisions' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    if ($primary !== ['content_id','revision']) throw new RuntimeException('MARKETING_REVISION_KEY_UNVERIFIED');
    $insert = $db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
    $insert->execute([$id,$hash]);
    echo "OFFICE_TEST_MARKETING_CONTENT_SCHEMA_PASS\n";
}
