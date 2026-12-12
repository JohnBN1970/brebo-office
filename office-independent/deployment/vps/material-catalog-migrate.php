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
    $present=[];
    foreach($tables as $table){$q->execute([$table]);$engine=$q->fetchColumn();if($engine!==false)$present[$table]=$engine;}
    if($present!==[])throw new RuntimeException('EXISTING_OR_PARTIAL_CATALOG_REQUIRES_RECONCILIATION');
    if(!$apply)return 'PENDING_EMPTY_TARGET';
    // The caller must take a verified backup and reconcile the original SALES source before apply.
    foreach($sql as $batch)$db->exec($batch);
    foreach($tables as $table){$q->execute([$table]);if($q->fetchColumn()!=='InnoDB')throw new RuntimeException('SCHEMA_INSTALL_INCOMPLETE');}
    return 'CREATED_REQUIRES_VERIFICATION_AND_ACTIVATION';
}
