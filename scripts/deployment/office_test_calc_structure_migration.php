<?php
declare(strict_types=1);

/** Existing installer entry point only; never loads secrets or activates flags. */
function officeTestVerifyCalcStructureSchema(PDO $db): void
{
    $q=$db->prepare('SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $q->execute(['office_calc_version_headings','parent_heading_id']);
    $definition=$q->fetch(PDO::FETCH_NUM);
    if(!is_array($definition)||!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',$definition[0])||$definition[1]!=='YES')throw new RuntimeException('CALC_STRUCTURE_PARENT_SCHEMA_MISMATCH');
    $db->query('SELECT h.id,h.version_id,h.code_system,h.heading_code,h.title,h.sort_order,h.parent_heading_id,l.calculation_line_id FROM office_calc_version_headings h LEFT JOIN office_calc_heading_line_links l ON l.heading_id=h.id LIMIT 0');
    if($db->query('SELECT 1 FROM office_calc_version_headings h LEFT JOIN office_calc_version_headings p ON p.id=h.parent_heading_id WHERE h.parent_heading_id IS NOT NULL AND (p.id IS NULL OR p.version_id<>h.version_id) LIMIT 1')->fetchColumn())throw new RuntimeException('CALC_STRUCTURE_PARENT_IDENTITY_MISMATCH');
}

function officeTestMigrateCalcStructure(PDO $db,string $candidate): void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true))throw new RuntimeException('CALC_STRUCTURE_ISOLATED_DATABASE_REQUIRED');
    $base=file_get_contents($candidate.'/deployment/hostinger/sql/office-calc-version-headings.sql');
    $extension=file_get_contents($candidate.'/deployment/vps/sql/office-calc-structure-20261209.sql');
    if(!is_string($base)||!is_string($extension))throw new RuntimeException('CALC_STRUCTURE_MIGRATION_SOURCE_MISSING');
    $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$base."\n".$extension)))));
    if(count($statements)!==3||!str_starts_with($statements[0],'CREATE TABLE IF NOT EXISTS office_calc_version_headings (')||!str_starts_with($statements[1],'CREATE TABLE IF NOT EXISTS office_calc_heading_line_links (')||!str_starts_with($statements[2],'ALTER TABLE office_calc_version_headings'))throw new RuntimeException('CALC_STRUCTURE_MIGRATION_NOT_REGISTERED');
    $id='calc-structure-20261209-v1';$checksum=hash('sha256',$base."\n".$extension);
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$id]);$previous=$q->fetchColumn();
    if($previous!==false&&!hash_equals((string)$previous,$checksum))throw new RuntimeException('CALC_STRUCTURE_MIGRATION_CHECKSUM_CHANGED');
    if($previous===false)foreach($statements as $statement)$db->exec($statement);
    officeTestVerifyCalcStructureSchema($db);
    $q=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');$q->execute([$id,$checksum]);
    echo "OFFICE_TEST_CALC_STRUCTURE_SCHEMA_PASS\n";
}
