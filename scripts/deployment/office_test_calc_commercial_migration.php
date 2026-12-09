<?php
declare(strict_types=1);

/** Called by the existing isolated installer; never reads credentials or activates a flag. */
function officeTestVerifyCalcCommercialSchema(PDO $db): void
{
    $expected = [
        'general_cost_pct'=>['decimal(10,4)','NO'],
        'risk_pct'=>['decimal(10,4)','NO'],
        'profit_pct'=>['decimal(10,4)','NO'],
        'commercial_adjustment'=>['decimal(18,4)','NO'],
        'sales_price'=>['decimal(22,8)','YES'],
    ];
    $q=$db->prepare('SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    foreach ($expected as $column=>$definition) {
        $q->execute(['calculation_versions',$column]);
        $actual=$q->fetch(PDO::FETCH_NUM);
        if ($actual!==$definition) throw new RuntimeException('CALC_COMMERCIAL_SCHEMA_MISMATCH='.$column);
    }
    $db->query('SELECT version_id,recipe_instance_id,ak_pct,risk_pct,profit_pct,updated_by,updated_at FROM office_calc_recipe_commercial_overrides LIMIT 0');
    $unique=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_calc_recipe_commercial_overrides' AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    if ($unique!==['version_id','recipe_instance_id']) throw new RuntimeException('CALC_COMMERCIAL_OVERRIDE_IDENTITY_MISMATCH');
}

function officeTestMigrateCalcCommercial(PDO $db,string $candidate): void
{
    if (PHP_SAPI!=='cli' || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
        || !in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true)) {
        throw new RuntimeException('CALC_COMMERCIAL_ISOLATED_DATABASE_REQUIRED');
    }
    $file=$candidate.'/deployment/vps/sql/office-calc-commercial-20261209.sql';
    $sql=file_get_contents($file);
    if (!is_string($sql)) throw new RuntimeException('CALC_COMMERCIAL_MIGRATION_SOURCE_MISSING');
    $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
    if (count($statements)!==2 || !str_starts_with($statements[0],'ALTER TABLE calculation_versions')
        || !str_starts_with($statements[1],'CREATE TABLE IF NOT EXISTS office_calc_recipe_commercial_overrides (')) {
        throw new RuntimeException('CALC_COMMERCIAL_MIGRATION_NOT_REGISTERED');
    }
    $id='calc-commercial-20261209-v1';$checksum=hash('sha256',$sql);
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$id]);$previous=$q->fetchColumn();
    if ($previous!==false && !hash_equals((string)$previous,$checksum)) throw new RuntimeException('CALC_COMMERCIAL_MIGRATION_CHECKSUM_CHANGED');
    if ($previous===false) {
        // DDL is additive and idempotent; accepted values and cost rows are not updated.
        foreach ($statements as $statement) $db->exec($statement);
    }
    officeTestVerifyCalcCommercialSchema($db);
    $q=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');$q->execute([$id,$checksum]);
    echo "OFFICE_TEST_CALC_COMMERCIAL_SCHEMA_PASS\n";
}
