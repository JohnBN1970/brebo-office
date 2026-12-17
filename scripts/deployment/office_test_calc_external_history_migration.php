<?php
declare(strict_types=1);

/** Opt-in through the existing isolated Office-test installer only. No flags or data. */
function officeTestMigrateCalcExternalHistory(PDO $db,string $candidate):void
{
    if (PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),
            ['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true)) {
        throw new RuntimeException('CALC_EXTERNAL_HISTORY_ISOLATED_DATABASE_REQUIRED');
    }
    require_once $candidate.'/src/Calculation/OfficeCalcExternalHistoryStore.php';
    $ddl=\Brebo\Office\Calculation\OfficeCalcExternalHistoryStore::SCHEMA;
    $table='office_calc_external_version_sources';
    $id='calc-external-history-20261217-v1';
    $checksum=hash('sha256',$ddl);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$previous=$lookup->fetchColumn();
    $exists=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $exists->execute([$table]);$engine=$exists->fetchColumn();
    if (($previous!==false&&!hash_equals((string)$previous,$checksum))
        || (($previous===false)!==($engine===false))) {
        throw new RuntimeException('CALC_EXTERNAL_HISTORY_SCHEMA_REQUIRES_REVIEW');
    }

    // Reuse the already verified canonical Calc, labor and commercial parents.
    // Do not install or alter any of those tables here.
    $columns=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach ([
        'calculations'=>['id','office_calculation_id','status'],
        'calculation_versions'=>['id','calculation_id','version_no','status','direct_cost','sales_price'],
        'calculation_lines'=>['id','version_id','quantity','labour_unit_cost','material_unit_cost','equipment_unit_cost',
            'subcontracting_unit_cost','other_unit_cost','source_details','calc_labor_norm','calc_labor_hours',
            'calc_labor_hourly_rate','calc_labor_driver'],
        'office_operator_accounts'=>['id'],
    ] as $parent=>$required) {
        $columns->execute([$parent]);
        if (array_diff($required,$columns->fetchAll(PDO::FETCH_COLUMN))) throw new RuntimeException('CALC_EXTERNAL_HISTORY_PARENT_SCHEMA_UNVERIFIED');
    }

    if ($engine===false) $db->exec($ddl);
    $exists->execute([$table]);
    if ($exists->fetchColumn()!=='InnoDB') throw new RuntimeException('CALC_EXTERNAL_HISTORY_ENGINE_UNVERIFIED');
    $q=$db->prepare('SELECT COLUMN_NAME,DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH,COLLATION_NAME
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $q->execute([$table]);$actual=$q->fetchAll(PDO::FETCH_ASSOC);
    $expected=[
        'version_id'=>['bigint',null],'calculation_id'=>['bigint',null],
        'source_sha256'=>['char',64],'source_manifest_sha256'=>['char',64],
        'modified_at_utc'=>['varchar',27],'modified_origin'=>['varchar',24],
        'mapping_version'=>['varchar',64],'review_sha256'=>['char',64],
        'commercial_json'=>['longtext',null],'commercial_sha256'=>['char',64],
        'reviewed_by'=>['bigint',null],'confirmed_by'=>['bigint',null],
        'confirmed_at'=>['datetime',null],'confirmed_rows_sha256'=>['char',64],'created_at'=>['datetime',null],
    ];
    if (array_column($actual,'COLUMN_NAME')!==array_keys($expected)) throw new RuntimeException('CALC_EXTERNAL_HISTORY_COLUMNS_UNVERIFIED');
    foreach ($actual as $col) {
        [$type,$length]=$expected[$col['COLUMN_NAME']];
        $nullable=in_array($col['COLUMN_NAME'],['confirmed_by','confirmed_at','confirmed_rows_sha256'],true);
        if ($col['DATA_TYPE']!==$type||$col['IS_NULLABLE']!==($nullable?'YES':'NO')
            ||($length!==null&&(int)$col['CHARACTER_MAXIMUM_LENGTH']!==$length)
            ||($type==='bigint'&&!str_contains(strtolower($col['COLUMN_TYPE']),'unsigned'))
            ||(in_array($col['COLUMN_NAME'],['source_sha256','source_manifest_sha256','review_sha256','commercial_sha256','modified_at_utc','confirmed_rows_sha256'],true)
                &&$col['COLLATION_NAME']!=='ascii_bin')) throw new RuntimeException('CALC_EXTERNAL_HISTORY_COLUMN_TYPE_UNVERIFIED');
    }
    $q=$db->prepare('SELECT INDEX_NAME,NON_UNIQUE,COLUMN_NAME,SUB_PART FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $q->execute([$table]);$indexes=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $indexes[$row['INDEX_NAME']]['unique']=(int)$row['NON_UNIQUE']===0;
        $indexes[$row['INDEX_NAME']]['columns'][]=$row['SUB_PART']===null?$row['COLUMN_NAME']:null;
    }
    foreach ([
        'PRIMARY'=>['unique'=>true,'columns'=>['version_id']],
        'uq_external_calc_source'=>['unique'=>true,'columns'=>['calculation_id','source_sha256']],
        'ix_external_calc_date'=>['unique'=>false,'columns'=>['calculation_id','modified_at_utc']],
    ] as $key=>$index) if (($indexes[$key]??null)!==$index) throw new RuntimeException('CALC_EXTERNAL_HISTORY_INDEX_UNVERIFIED');
    $q=$db->prepare('SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME,REFERENCED_TABLE_SCHEMA
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME');
    $q->execute([$table]);$fks=$q->fetchAll(PDO::FETCH_ASSOC);
    $database=$db->query('SELECT DATABASE()')->fetchColumn();
    $wanted=['calculation_id'=>'calculations','confirmed_by'=>'office_operator_accounts','reviewed_by'=>'office_operator_accounts','version_id'=>'calculation_versions'];
    if (array_column($fks,'COLUMN_NAME')!==array_keys($wanted)) throw new RuntimeException('CALC_EXTERNAL_HISTORY_FK_UNVERIFIED');
    foreach ($fks as $fk) if ($fk['REFERENCED_TABLE_NAME']!==$wanted[$fk['COLUMN_NAME']]
        ||$fk['REFERENCED_COLUMN_NAME']!=='id'||$fk['REFERENCED_TABLE_SCHEMA']!==$database)
        throw new RuntimeException('CALC_EXTERNAL_HISTORY_FK_UNVERIFIED');
    if ($previous===false) {
        $q=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
        $q->execute([$id,$checksum]);
    }
    echo "OFFICE_TEST_CALC_EXTERNAL_HISTORY_SCHEMA_PASS\n";
}

