<?php
declare(strict_types=1);

/** Called only by the existing isolated Office-test installer, not HTTP. */
function officeTestMigrateBuildingModel(PDO $db,string $candidate): void
{
    require_once $candidate.'/src/Buildings/OfficeBuildingModel.php';
    $class=\Brebo\Office\Buildings\OfficeBuildingModel::class;
    $sql=$class::schemaSql();
    if (!str_starts_with($sql,'CREATE TABLE office_building_model_revisions (')||substr_count($sql,';')!==1)
        throw new RuntimeException('UNREVIEWED_BUILDING_MODEL_DDL');
    $hash=hash('sha256',$sql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$class::MIGRATION]);$prior=$lookup->fetchColumn();
    $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_building_model_revisions'")->fetchColumn()===1;
    if ($prior!==false) {
        if (!is_string($prior)||!hash_equals($hash,$prior)||!$class::schemaReady($db)) throw new RuntimeException('BUILDING_MODEL_SCHEMA_REVIEW_REQUIRED');
        return;
    }
    if ($exists) throw new RuntimeException('UNREGISTERED_BUILDING_MODEL_SCHEMA');
    foreach (['office_buildings','office_operator_accounts'] as $parent) {
        $q=$db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='id' AND COLUMN_KEY='PRI'");
        $q->execute([$parent]);
        if (!preg_match('/^bigint(?:\\(20\\))? unsigned$/i',(string)$q->fetchColumn())) throw new RuntimeException('BUILDING_MODEL_PARENT_SCHEMA_UNVERIFIED');
    }
    $db->exec($sql);
    if (!$class::schemaReady($db,false)) throw new RuntimeException('BUILDING_MODEL_SCHEMA_INVALID');
    $db->prepare('INSERT INTO office_development_migrations (migration_id,checksum) VALUES (?,?)')->execute([$class::MIGRATION,$hash]);
    echo "OFFICE_TEST_BUILDING_MODEL_SCHEMA=VERIFIED\n";
}
