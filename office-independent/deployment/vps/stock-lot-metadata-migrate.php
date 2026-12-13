<?php
declare(strict_types=1);
// Explicit additive migration only. No HTTP, production, or flag activation.
function stockLotMetadataMigrate(PDO $db,string $release,bool $apply):string
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','office_stock_ledger_ci'],true))
        throw new RuntimeException('LOT_METADATA_TEST_DATABASE_REQUIRED');
    $sql=file_get_contents($release.'/schema/office-stock-lot-metadata.sql');
    if(!is_string($sql)||!hash_equals('e64dc38aecd5ee587b039b616b46e23013a3b4f2',sha1('blob '.strlen($sql)."\0".$sql)))throw new RuntimeException('LOT_METADATA_SCHEMA_SOURCE_MISMATCH');
    $oldBytes=file_get_contents($release.'/schema/office-stock-ledger.sql');
    if(!is_string($oldBytes)||!hash_equals('f7a7550308f027f0227cc3c430f000c44e8aa946',sha1('blob '.strlen($oldBytes)."\0".$oldBytes)))throw new RuntimeException('STOCK_LEDGER_SOURCE_MISMATCH');
    $old=hash('sha256',$oldBytes);
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $q->execute(['stock-ledger-20261212-v1']);$registered=$q->fetchColumn();
    if(!is_string($old)||!is_string($registered)||!hash_equals($old,$registered))throw new RuntimeException('STOCK_LEDGER_NOT_VERIFIED');
    $tables=[
        'office_stock_lot_policy_events'=>['catalogue_article_id','revision','article_key','position_id','method','actor_id','reason','created_at'],
        'office_stock_lot_evidence_events'=>['receipt_id','revision','position_id','article_key','receipt_quantity_milli','receipt_received_at','single_lot','lot_code','expiry_kind','expires_on','quality_state','evidence_ref','actor_id','reason','created_at'],
    ];
    $statements=array_values(array_filter(array_map('trim',explode(';',$sql))));
    if(count($statements)!==2||substr_count($sql,';')!==2)throw new RuntimeException('LOT_METADATA_DDL_INVALID');
    foreach(array_keys($tables)as$i=>$name)if(!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$name.' (')
        ||!str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'))throw new RuntimeException('LOT_METADATA_DDL_INVALID');
    $engine=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $cols=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $index=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
    $fk=$db->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? AND REFERENCED_TABLE_NAME=? AND REFERENCED_COLUMN_NAME=?');
    foreach(['office_stock_positions'=>['id','article_key','catalogue_article_id'],'office_stock_receipt_allocations'=>['receipt_id','position_id'],'office_work_budget_receipts'=>['id','received_at','quantity_milli']]as$name=>$fields){
        $engine->execute([$name]);$cols->execute([$name]);
        if($engine->fetchColumn()!=='InnoDB'||array_diff($fields,$cols->fetchAll(PDO::FETCH_COLUMN))!==[])throw new RuntimeException('LOT_METADATA_PREREQUISITE_MISSING');
    }
    $id='stock-lot-metadata-20261213-v1';$checksum=hash('sha256',$sql);
    if((int)$db->query("SELECT GET_LOCK('office_test_stock_lot_metadata_migration',0)")->fetchColumn()!==1)throw new RuntimeException('LOT_METADATA_LOCK_UNAVAILABLE');
    try{
        $q->execute([$id]);$previous=$q->fetchColumn();$present=0;
        foreach($tables as$name=>$fields){$engine->execute([$name]);if($engine->fetchColumn()!==false)++$present;}
        if(($previous===false&&$present!==0)||($previous!==false&&($present!==2||!hash_equals($checksum,(string)$previous))))
            throw new RuntimeException('LOT_METADATA_PARTIAL_OR_DRIFT');
        if($previous===false&&!$apply)return 'PENDING_LOT_METADATA';
        if($previous===false)foreach($statements as$ddl)$db->exec($ddl);
        foreach($tables as$name=>$fields){
            $engine->execute([$name]);$cols->execute([$name]);$index->execute([$name]);
            if($engine->fetchColumn()!=='InnoDB'||$cols->fetchAll(PDO::FETCH_COLUMN)!==$fields
                ||$index->fetchAll(PDO::FETCH_COLUMN)!==array_slice($fields,0,2))throw new RuntimeException('LOT_METADATA_SCHEMA_UNVERIFIED');
        }
        foreach([
            ['office_stock_lot_policy_events','position_id','office_stock_positions','id'],
            ['office_stock_lot_evidence_events','position_id','office_stock_positions','id'],
            ['office_stock_lot_evidence_events','receipt_id','office_stock_receipt_allocations','receipt_id'],
        ]as$args){$fk->execute($args);if((int)$fk->fetchColumn()!==1)throw new RuntimeException('LOT_METADATA_FK_UNVERIFIED');}
        if($previous!==false)return 'ALREADY_REGISTERED';
        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$id,$checksum]);
        return 'CREATED_REQUIRES_ACTIVATION';
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_stock_lot_metadata_migration')");}
}
