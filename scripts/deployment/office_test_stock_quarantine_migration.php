<?php
declare(strict_types=1);

/** Additive quarantine extension for the existing stock ledger. No runtime flag activation. */
function officeTestMigrateStockQuarantine(PDO $db,string $candidate,bool $apply=true):string
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['office_stock_ledger_ci','brebo_office_test','u213420663_office_test'],true))
        throw new RuntimeException('STOCK_QUARANTINE_TEST_DATABASE_REQUIRED');
    $path=$candidate.'/schema/office-stock-quarantine.sql';
    if(!is_file($path)||is_link($path))throw new RuntimeException('STOCK_QUARANTINE_SCHEMA_SOURCE_MISSING');
    $sql=file_get_contents($path);
    if(!is_string($sql)||substr_count($sql,';')!==2)throw new RuntimeException('STOCK_QUARANTINE_SCHEMA_SOURCE_INVALID');
    $statements=array_values(array_filter(array_map('trim',explode(';',$sql))));
    if(count($statements)!==2
        ||!str_starts_with($statements[0],'ALTER TABLE office_stock_positions')
        ||!str_contains($statements[0],'ADD COLUMN quarantined_milli BIGINT UNSIGNED NOT NULL DEFAULT 0')
        ||!str_contains($statements[0],'CONSTRAINT chk_stock_quarantine_balance CHECK')
        ||!str_starts_with($statements[1],'ALTER TABLE office_stock_events')
        ||!str_contains($statements[1],"'quarantine_return'")
        ||!str_contains($statements[1],"'quarantine_dispose'"))
        throw new RuntimeException('STOCK_QUARANTINE_DDL_NOT_REVIEWED');
    $checksum=hash('sha256',$sql);$id='stock-quarantine-20261223-v1';
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute(['stock-ledger-20261212-v1']);
    if(!is_string($lookup->fetchColumn()))throw new RuntimeException('STOCK_LEDGER_PARENT_NOT_REGISTERED');
    $lookup->execute([$id]);$previous=$lookup->fetchColumn();
    $column=$db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_positions' AND COLUMN_NAME='quarantined_milli'");
    $column->execute();$columnType=$column->fetchColumn();
    $event=$db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_events' AND COLUMN_NAME='event_type'");
    $event->execute();$eventType=$event->fetchColumn();
    $constraint=$db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_positions'
          AND CONSTRAINT_NAME='chk_stock_quarantine_balance' AND CONSTRAINT_TYPE='CHECK'");
    $constraint->execute();$constraintPresent=(int)$constraint->fetchColumn()===1;
    $installed=is_string($columnType)&&strtolower($columnType)==='bigint(20) unsigned'
        &&is_string($eventType)&&str_contains($eventType,'quarantine_receipt_return')
        &&str_contains($eventType,'quarantine_dispose')&&$constraintPresent;
    if($previous!==false){
        if(!hash_equals($checksum,(string)$previous)||!$installed)throw new RuntimeException('STOCK_QUARANTINE_SCHEMA_DRIFT');
        return 'ALREADY_REGISTERED';
    }
    if($columnType!==false||$installed||$constraintPresent)throw new RuntimeException('STOCK_QUARANTINE_PARTIAL_OR_UNREGISTERED_SCHEMA');
    if(!$apply)return 'PENDING_STOCK_QUARANTINE';
    if((int)$db->query("SELECT GET_LOCK('office_test_stock_quarantine_migration',0)")->fetchColumn()!==1)
        throw new RuntimeException('STOCK_QUARANTINE_MIGRATION_LOCK_UNAVAILABLE');
    try{
        foreach($statements as$statement)$db->exec($statement);
        $column->execute();$columnType=$column->fetchColumn();$event->execute();$eventType=$event->fetchColumn();
        $constraint->execute();$constraintPresent=(int)$constraint->fetchColumn()===1;
        if(!is_string($columnType)||strtolower($columnType)!=='bigint(20) unsigned'
            ||!is_string($eventType)||!str_contains($eventType,'quarantine_return')
            ||!str_contains($eventType,'quarantine_dispose')||!$constraintPresent)
            throw new RuntimeException('STOCK_QUARANTINE_SCHEMA_VERIFY_FAILED');
        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$id,$checksum]);
        return 'CREATED_REQUIRES_RUNTIME_ACTIVATION';
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_stock_quarantine_migration')");}
}
