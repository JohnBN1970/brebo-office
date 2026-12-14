<?php
declare(strict_types=1);

/** Opt-in test-only registered migration; never run from a web request. */
function officeTestMigrateFtdHoursSnapshots(PDO $db,string $candidate): void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),
            ['u213420663_office_test','brebo_office_test','office_ftd_hours_ci'],true))
        throw new RuntimeException('FTD_SNAPSHOT_ISOLATED_DATABASE_REQUIRED');
    $path=$candidate.'/schema/office-ftd-hours-snapshots.sql';
    if(!is_file($path)||is_link($path))throw new RuntimeException('FTD_SNAPSHOT_SCHEMA_MISSING');
    $sql=file_get_contents($path);
    if(!is_string($sql))throw new RuntimeException('FTD_SNAPSHOT_SCHEMA_MISSING');
    $statements=array_values(array_filter(array_map('trim',explode(';',$sql))));
    $tables=[
        'office_ftd_hours_streams'=>['source_instance','iso_year','iso_week','scope_sha256','mapping_sha256',
            'latest_revision','source_watermark','last_received_at','review_required'],
        'office_ftd_hours_snapshots'=>['source_instance','iso_year','iso_week','revision_no','content_sha256',
            'raw_sha256','source_at','received_at','review_required','raw_envelope'],
    ];
    if(count($statements)!==2)throw new RuntimeException('FTD_SNAPSHOT_UNREVIEWED_DDL');
    foreach(array_keys($tables) as $i=>$table)
        if(!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$table.' (')
            ||!str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'))
            throw new RuntimeException('FTD_SNAPSHOT_UNREVIEWED_DDL');
    $id='ftd-hours-snapshots-20261212-v1';$checksum=hash('sha256',$sql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$existing=$lookup->fetchColumn();
    $info=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $engines=[];
    foreach($tables as $table=>$columns){$info->execute([$table]);$engines[$table]=$info->fetchColumn();}
    if($existing===false){
        if(count(array_filter($engines,static fn($e)=>$e!==false))!==0)
            throw new RuntimeException('FTD_SNAPSHOT_UNREGISTERED_OR_PARTIAL_SCHEMA');
        foreach($statements as $statement)$db->exec($statement);
    }elseif(!hash_equals((string)$existing,$checksum)||in_array(false,$engines,true)){
        throw new RuntimeException('FTD_SNAPSHOT_SCHEMA_OR_CHECKSUM_REVIEW_REQUIRED');
    }
    $columns=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $pk=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
    foreach($tables as $table=>$expected){
        $info->execute([$table]);
        if(strcasecmp((string)$info->fetchColumn(),'InnoDB')!==0)throw new RuntimeException('FTD_SNAPSHOT_ENGINE_UNVERIFIED');
        $columns->execute([$table]);
        if($columns->fetchAll(PDO::FETCH_COLUMN)!==$expected)throw new RuntimeException('FTD_SNAPSHOT_COLUMNS_UNVERIFIED');
        $pk->execute([$table]);$key=['source_instance','iso_year','iso_week'];
        if($table==='office_ftd_hours_snapshots')$key[]='revision_no';
        if($pk->fetchAll(PDO::FETCH_COLUMN)!==$key)throw new RuntimeException('FTD_SNAPSHOT_PRIMARY_KEY_UNVERIFIED');
    }
    $fk=$db->query("SELECT COLUMN_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_ftd_hours_snapshots'
        AND CONSTRAINT_NAME='fk_ftd_hours_stream' AND REFERENCED_TABLE_NAME='office_ftd_hours_streams'
        ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
    if($fk!==[['source_instance','source_instance'],['iso_year','iso_year'],['iso_week','iso_week']])
        throw new RuntimeException('FTD_SNAPSHOT_FOREIGN_KEY_UNVERIFIED');
    $blob=$db->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_ftd_hours_snapshots' AND COLUMN_NAME='raw_envelope'")->fetchColumn();
    if($blob!=='longblob')throw new RuntimeException('FTD_SNAPSHOT_EVIDENCE_TYPE_UNVERIFIED');
    if($existing===false){
        $save=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
        $save->execute([$id,$checksum]);
    }
    echo "OFFICE_TEST_FTD_HOURS_SNAPSHOT_SCHEMA_PASS\n";
}
