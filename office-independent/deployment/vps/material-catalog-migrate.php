<?php
declare(strict_types=1);
// Root-owned reviewed copy only; SQL is pinned, not executable release PHP.
function materialCatalogMigrate(PDO $db,string $release,bool $apply):string {
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction())throw new RuntimeException('CLI_MYSQL_REQUIRED');
    if(!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','office_material_import_test'],true))throw new RuntimeException('TEST_DATABASE_REQUIRED');
    $files=[
        'schema/office-canonical-material-catalog.sql'=>'d80c9a73669d49a1a3c9af6587dd295bf06effca',
        'deployment/hostinger/sql/material-import-review-ledger.sql'=>'e7c727697c8e3811d956b521ed41e49d1544768a',
    ];
    $sql=[];
    foreach($files as $file=>$hash){
        $bytes=file_get_contents($release.'/'.$file);
        if(!is_string($bytes)||!hash_equals($hash,sha1('blob '.strlen($bytes)."\0".$bytes)))throw new RuntimeException('SCHEMA_SOURCE_MISMATCH');
        $sql[]=$bytes;
    }
    $tables=['brebo_supplier','brebo_catalog_import','brebo_article','brebo_supplier_article','brebo_article_price','brebo_material_import_reviews'];
    $q=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $migrationId='canonical-material-catalog-20261212-v1';
    $checksum=hash('sha256',implode("\n",$sql));
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$migrationId]);$previous=$lookup->fetchColumn();
    $present=[];
    foreach($tables as $table){$q->execute([$table]);$engine=$q->fetchColumn();if($engine!==false)$present[$table]=$engine;}
    if($previous!==false&&!hash_equals((string)$previous,$checksum))throw new RuntimeException('CATALOG_CHECKSUM_CHANGED');
    if($present!==[]||$previous!==false)throw new RuntimeException('EXISTING_OR_PARTIAL_CATALOG_REQUIRES_RECONCILIATION');
    if(!$apply)return 'PENDING_EMPTY_TARGET';
    // The caller must take a verified backup and reconcile the original SALES source before apply.
    if((int)$db->query("SELECT GET_LOCK('office_test_canonical_material_catalog',0)")->fetchColumn()!==1)throw new RuntimeException('CATALOG_LOCK_UNAVAILABLE');
    try {
    $lookup->execute([$migrationId]);if($lookup->fetchColumn()!==false)throw new RuntimeException('CATALOG_ALREADY_REGISTERED');
    foreach($tables as $table){$q->execute([$table]);if($q->fetchColumn()!==false)throw new RuntimeException('CATALOG_CHANGED_SINCE_PLAN');}
    foreach($sql as $batch){
        // Pinned DDL contains line comments with semicolons; strip those before splitting.
        $ddl=preg_replace('/^--[^\r\n]*$/m','',$batch);
        if(!is_string($ddl))throw new RuntimeException('CATALOG_DDL_PARSE_FAILED');
        foreach(array_filter(array_map('trim',explode(';',$ddl))) as $statement){
            if(!preg_match('/^CREATE TABLE IF NOT EXISTS brebo_[a-z_]+ \\(/D',$statement))throw new RuntimeException('CATALOG_UNEXPECTED_DDL');
            $db->exec($statement);
        }
    }
    foreach($tables as $table){$q->execute([$table]);if($q->fetchColumn()!=='InnoDB')throw new RuntimeException('SCHEMA_INSTALL_INCOMPLETE');}
    $record=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
    $record->execute([$migrationId,$checksum]);
    return 'CREATED_REQUIRES_VERIFICATION_AND_ACTIVATION';
    } finally {$db->query("SELECT RELEASE_LOCK('office_test_canonical_material_catalog')");}
}
