<?php
declare(strict_types=1);

/** Additive registered installer only. No seeds, HTTP DDL or flag activation. */
function officeTestMigrateCalcUnits(PDO $db,string $candidate):void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true))
        throw new RuntimeException('CALC_UNITS_ISOLATED_DATABASE_REQUIRED');
    $file=$candidate.'/schema/office-calc-unit-catalog.sql';
    $sql=file_get_contents($file);
    if(!is_string($sql))throw new RuntimeException('CALC_UNITS_SCHEMA_SOURCE_MISSING');
    $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
    if(count($statements)!==1||!str_starts_with($statements[0],'CREATE TABLE IF NOT EXISTS office_calc_unit_revisions ('))
        throw new RuntimeException('CALC_UNITS_UNREVIEWED_SCHEMA');
    $table='office_calc_unit_revisions';
    $columns=$db->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $columns->execute([$table]);$existing=$columns->fetchAll(PDO::FETCH_ASSOC);
    $verify=static function()use($db,$table,$columns):void{
        $columns->execute([$table]);$rows=$columns->fetchAll(PDO::FETCH_ASSOC);
        $expected=['unit_code'=>'varchar(32)','revision'=>'int unsigned','label'=>'varchar(100)','active'=>'tinyint unsigned',
            'created_by'=>'bigint unsigned','reason'=>'varchar(255)','created_at'=>'datetime'];
        $actual=[];
        foreach($rows as $row){
            if($row['IS_NULLABLE']!=='NO')throw new RuntimeException('CALC_UNITS_NULLABLE_COLUMN');
            $actual[$row['COLUMN_NAME']]=preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE']));
            if($row['COLUMN_NAME']==='unit_code'&&$row['COLLATION_NAME']!=='ascii_bin')throw new RuntimeException('CALC_UNITS_CODE_COLLATION');
        }
        if($actual!==$expected)throw new RuntimeException('CALC_UNITS_COLUMN_MISMATCH');
        $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_calc_unit_revisions'")->fetchColumn();
        if(strcasecmp((string)$engine,'InnoDB')!==0)throw new RuntimeException('CALC_UNITS_ENGINE');
        $indexes=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_calc_unit_revisions' AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        if($indexes!==['unit_code','revision'])throw new RuntimeException('CALC_UNITS_PRIMARY_KEY');
        $fk=$db->query("SELECT k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
            ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
            WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME='office_calc_unit_revisions' AND k.COLUMN_NAME='created_by'")->fetchAll(PDO::FETCH_ASSOC);
        if(count($fk)!==1||$fk[0]['REFERENCED_TABLE_NAME']!=='office_operator_accounts'||$fk[0]['REFERENCED_COLUMN_NAME']!=='id'
            ||!in_array($fk[0]['DELETE_RULE'],['RESTRICT','NO ACTION'],true))throw new RuntimeException('CALC_UNITS_ACTOR_FOREIGN_KEY');
    };
    $id='calc-unit-catalog-20261212-v1';$checksum=hash('sha256',$sql);
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$id]);$prior=$q->fetchColumn();
    if($prior!==false&&(!hash_equals((string)$prior,$checksum)||$existing===[]))throw new RuntimeException('CALC_UNITS_MIGRATION_CHECKSUM_MISMATCH');
    if($existing!==[])$verify();else{$db->exec($statements[0]);$verify();}
    $q=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');$q->execute([$id,$checksum]);
    echo "OFFICE_TEST_CALC_UNIT_CATALOG_SCHEMA_PASS\n";
}
