<?php
declare(strict_types=1);

/** Opt-in through the existing Office-test installer, no web-request DDL. */
function officeTestMigrateMaterialMovements(PDO $db,string $candidate):void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test'],true))
        throw new RuntimeException('MATERIAL_MOVEMENTS_ISOLATED_DATABASE_REQUIRED');
    $file=$candidate.'/schema/office-work-budget-material-movements.sql';
    $sql=file_get_contents($file);
    if(!is_string($sql))throw new RuntimeException('MATERIAL_MOVEMENTS_SCHEMA_MISSING');
    $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/--[^\n]*/','',$sql)))));
    if(count($statements)!==1||!str_starts_with($statements[0],'CREATE TABLE IF NOT EXISTS office_work_budget_material_movements ('))
        throw new RuntimeException('MATERIAL_MOVEMENTS_UNREVIEWED_SCHEMA');
    $parent=$db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_work_budget_receipts' AND COLUMN_NAME='id'")->fetchColumn();
    $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_work_budget_receipts'")->fetchColumn();
    if(!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',strtolower((string)$parent))||strcasecmp((string)$engine,'InnoDB')!==0)
        throw new RuntimeException('MATERIAL_MOVEMENTS_RECEIPT_SCHEMA_UNVERIFIED');
    $expected=['id','receipt_id','request_key','source_sha256','kind','quantity_milli','reverses_id','note','created_by','recorded_at'];
    $q=$db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_work_budget_material_movements' ORDER BY ORDINAL_POSITION");
    $q->execute();$existing=$q->fetchAll(PDO::FETCH_COLUMN);
    if($existing!==[]&&$existing!==$expected)throw new RuntimeException('MATERIAL_MOVEMENTS_SCHEMA_MISMATCH');
    $id='work-budget-material-movements-v1';$checksum=hash('sha256',$sql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$prior=$lookup->fetchColumn();
    if($prior!==false&&(!hash_equals((string)$prior,$checksum)||$existing===[]))throw new RuntimeException('MATERIAL_MOVEMENTS_CHECKSUM_MISMATCH');
    if($existing===[])$db->exec($statements[0]);
    $q->execute();if($q->fetchAll(PDO::FETCH_COLUMN)!==$expected)throw new RuntimeException('MATERIAL_MOVEMENTS_SCHEMA_UNVERIFIED');
    $meta=$db->query("SELECT COLUMN_NAME,COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_work_budget_material_movements'")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach(['id','receipt_id','quantity_milli','reverses_id','created_by'] as $field)
        if(!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',strtolower((string)($meta[$field]??''))))throw new RuntimeException('MATERIAL_MOVEMENTS_COLUMN_TYPE');
    foreach(['request_key'=>'char(64)','source_sha256'=>'char(64)','note'=>'varchar(500)','recorded_at'=>'datetime',"kind"=>"enum('consume','return','reverse')"] as $field=>$type)
        if(strtolower((string)($meta[$field]??''))!==$type)throw new RuntimeException('MATERIAL_MOVEMENTS_COLUMN_TYPE');
    $indexes=$db->query("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_work_budget_material_movements' AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
    $unique=[];foreach($indexes as $index)$unique[$index['INDEX_NAME']][]=$index['COLUMN_NAME'];
    foreach([['id'],['request_key'],['reverses_id']] as $fields)if(!in_array($fields,$unique,true))throw new RuntimeException('MATERIAL_MOVEMENTS_UNIQUE_INDEX_MISSING');
    $keys=$db->query("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_work_budget_material_movements' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    foreach([['COLUMN_NAME'=>'receipt_id','REFERENCED_TABLE_NAME'=>'office_work_budget_receipts','REFERENCED_COLUMN_NAME'=>'id'],['COLUMN_NAME'=>'reverses_id','REFERENCED_TABLE_NAME'=>'office_work_budget_material_movements','REFERENCED_COLUMN_NAME'=>'id']] as $key)
        if(!in_array($key,$keys,true))throw new RuntimeException('MATERIAL_MOVEMENTS_FOREIGN_KEY_MISSING');
    $insert=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');$insert->execute([$id,$checksum]);
    echo "OFFICE_TEST_MATERIAL_MOVEMENTS_SCHEMA_PASS\n";
}
