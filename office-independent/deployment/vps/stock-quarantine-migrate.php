<?php
declare(strict_types=1);

/**
 * Additive Office-test stock quarantine migration.
 * The privileged VPS installer owns backup, release identity and root execution.
 * This function is also exercised against the isolated CI stock database.
 */
function stockQuarantineMigrate(PDO $db,string $release,bool $apply):string
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
        ||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','office_stock_ledger_ci'],true)) {
        throw new RuntimeException('STOCK_QUARANTINE_TEST_DATABASE_REQUIRED');
    }

    $sql=file_get_contents($release.'/schema/office-stock-quarantine.sql');
    if(!is_string($sql)
        ||!hash_equals('0a7f2b8ba7cdb78da2f2f5a5d4dbb3ecd9412888',sha1('blob '.strlen($sql)."\0".$sql))) {
        throw new RuntimeException('STOCK_QUARANTINE_SCHEMA_SOURCE_MISMATCH');
    }

    $ledgerBytes=file_get_contents($release.'/schema/office-stock-ledger.sql');
    if(!is_string($ledgerBytes)
        ||!hash_equals('f7a7550308f027f0227cc3c430f000c44e8aa946',sha1('blob '.strlen($ledgerBytes)."\0".$ledgerBytes))) {
        throw new RuntimeException('STOCK_LEDGER_SOURCE_MISMATCH');
    }
    $ledgerChecksum=hash('sha256',$ledgerBytes);

    $statements=array_values(array_filter(array_map('trim',explode(';',$sql))));
    if(count($statements)!==2||substr_count($sql,';')!==2
        ||!str_starts_with($statements[0],'ALTER TABLE office_stock_positions')
        ||!str_contains($statements[0],'ADD COLUMN quarantined_milli BIGINT UNSIGNED NOT NULL DEFAULT 0')
        ||!str_contains($statements[0],'CONSTRAINT chk_stock_quarantine_balance CHECK')
        ||!str_starts_with($statements[1],'ALTER TABLE office_stock_events')
        ||!str_contains($statements[1],"'quarantine_return'")
        ||!str_contains($statements[1],"'quarantine_receipt_return'")
        ||!str_contains($statements[1],"'quarantine_release'")
        ||!str_contains($statements[1],"'quarantine_dispose'")) {
        throw new RuntimeException('STOCK_QUARANTINE_DDL_INVALID');
    }

    $engine=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $columns=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach([
        'office_stock_positions'=>['id','physical_milli','reserved_milli','revision'],
        'office_stock_events'=>['id','position_id','project_id','baseline_line_id','event_type','result_json'],
        'office_development_migrations'=>['migration_id','checksum'],
    ] as $table=>$required) {
        $engine->execute([$table]);
        $columns->execute([$table]);
        if($engine->fetchColumn()!=='InnoDB'
            ||array_diff($required,$columns->fetchAll(PDO::FETCH_COLUMN))!==[]) {
            throw new RuntimeException('STOCK_QUARANTINE_PREREQUISITE_MISSING');
        }
    }

    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute(['stock-ledger-20261212-v1']);
    $parent=$lookup->fetchColumn();
    if(!is_string($parent)||!hash_equals($ledgerChecksum,$parent)) {
        throw new RuntimeException('STOCK_LEDGER_NOT_VERIFIED');
    }

    $id='stock-quarantine-20261223-v1';
    $checksum=hash('sha256',$sql);
    $column=$db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_positions' AND COLUMN_NAME='quarantined_milli'");
    $constraint=$db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_positions'
          AND CONSTRAINT_NAME='chk_stock_quarantine_balance' AND CONSTRAINT_TYPE='CHECK'");
    $event=$db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_events' AND COLUMN_NAME='event_type'");

    $inspect=static function()use($column,$constraint,$event):array {
        $column->execute();$columnType=$column->fetchColumn();
        $constraint->execute();$hasConstraint=(int)$constraint->fetchColumn()===1;
        $event->execute();$eventType=$event->fetchColumn();
        $hasEvents=is_string($eventType)
            &&str_contains($eventType,'quarantine_return')
            &&str_contains($eventType,'quarantine_receipt_return')
            &&str_contains($eventType,'quarantine_release')
            &&str_contains($eventType,'quarantine_dispose');
        $hasColumn=is_string($columnType)&&strtolower($columnType)==='bigint(20) unsigned';
        return [$hasColumn,$hasConstraint,$hasEvents];
    };

    if((int)$db->query("SELECT GET_LOCK('office_test_stock_quarantine_migration',0)")->fetchColumn()!==1) {
        throw new RuntimeException('STOCK_QUARANTINE_LOCK_UNAVAILABLE');
    }
    try {
        $lookup->execute([$id]);$previous=$lookup->fetchColumn();
        [$hasColumn,$hasConstraint,$hasEvents]=$inspect();
        $installed=$hasColumn&&$hasConstraint&&$hasEvents;

        if($previous!==false) {
            if(!is_string($previous)||!hash_equals($checksum,$previous)||!$installed) {
                throw new RuntimeException('STOCK_QUARANTINE_SCHEMA_DRIFT');
            }
            return 'ALREADY_REGISTERED';
        }

        if($hasColumn||$hasConstraint||$hasEvents) {
            throw new RuntimeException('STOCK_QUARANTINE_PARTIAL_OR_UNREGISTERED_SCHEMA');
        }
        if(!$apply) return 'PENDING_STOCK_QUARANTINE';

        // MariaDB DDL auto-commits. The privileged installer must create and
        // verify a private pre-migration backup before calling with apply=true.
        foreach($statements as $ddl) $db->exec($ddl);

        [$hasColumn,$hasConstraint,$hasEvents]=$inspect();
        if(!$hasColumn||!$hasConstraint||!$hasEvents) {
            throw new RuntimeException('STOCK_QUARANTINE_SCHEMA_VERIFY_FAILED');
        }

        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')
            ->execute([$id,$checksum]);
        return 'CREATED_REQUIRES_RUNTIME_ACTIVATION';
    } finally {
        $db->query("SELECT RELEASE_LOCK('office_test_stock_quarantine_migration')");
    }
}
