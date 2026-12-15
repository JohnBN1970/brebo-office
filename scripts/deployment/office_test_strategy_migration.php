<?php
declare(strict_types=1);
/** Registered additive migration; explicit isolated database only. No account or flag changes. */
function officeTestMigrateStrategy(PDO $db,string $candidate): void
{
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||!in_array((string)$db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test','office_strategy_ci'],true))throw new RuntimeException('STRATEGY_MIGRATION_ENVIRONMENT_DENIED');
    $file=$candidate.'/schema/20261214_strategy_revisions.sql';
    if(!is_file($file)||is_link($file))throw new RuntimeException('STRATEGY_MIGRATION_SOURCE_MISSING');
    $ddl=file_get_contents($file);
    if(!is_string($ddl)||!str_starts_with($ddl,'CREATE TABLE IF NOT EXISTS office_strategy_revisions (')||substr_count($ddl,';')!==1||!str_ends_with(trim($ddl),';'))throw new RuntimeException('UNREVIEWED_STRATEGY_DDL');
    require_once $candidate.'/src/Strategy/OfficeStrategy.php';
    $id='strategy-revisions-v1';$checksum=hash('sha256',$ddl);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$lookup->execute([$id]);$previous=$lookup->fetchColumn();
    $exists=$db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_strategy_revisions'")->fetchColumn()!==false;
    if(($exists&&$previous===false)||(!$exists&&$previous!==false)||($previous!==false&&!hash_equals((string)$previous,$checksum)))throw new RuntimeException('STRATEGY_SCHEMA_CONFLICT');
    if(!$exists)$db->exec($ddl);
    $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_strategy_revisions' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    $pk=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_strategy_revisions' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    if($columns!==\Brebo\Office\Strategy\OfficeStrategy::COLUMNS||$pk!==['dossier_id','revision']||!\Brebo\Office\Strategy\OfficeStrategy::ready($db))throw new RuntimeException('STRATEGY_SCHEMA_UNVERIFIED');
    $db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$id,$checksum]);
    echo "OFFICE_TEST_STRATEGY_SCHEMA_PASS\n";
}
