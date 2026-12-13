<?php
declare(strict_types=1);
// Only explicit, reviewed native test deployment. No HTTP DDL.
function materialSupplierEventsMigrate(PDO $db,string $release,bool $apply):string {
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction())throw new RuntimeException('CLI_MYSQL_REQUIRED');
    if(!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','office_material_import_test'],true))throw new RuntimeException('TEST_DATABASE_REQUIRED');
    $sql=file_get_contents($release.'/schema/office-material-supplier-events.sql');
    if(!is_string($sql)||!hash_equals('7e6ee96727978b5c5c4b9276ba438123cf2855f1',sha1('blob '.strlen($sql)."\0".$sql))||!preg_match('/^--[^\n]*\nCREATE TABLE IF NOT EXISTS office_material_supplier_events \([\s\S]*\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n$/D',$sql))throw new RuntimeException('SUPPLIER_DDL_INVALID');
    $checksum=hash('sha256',$sql);
    $id='material-supplier-events-20261213-v1';
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $q->execute(['canonical-material-catalog-20261212-v1']);
    if(!hash_equals('ce1dc45b2656f669103ab79cd21dd7d48a6b5112b00f7c6cb035ae4f8b65214b',(string)$q->fetchColumn()))throw new RuntimeException('CATALOG_NOT_VERIFIED');
    $table=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    if((int)$db->query("SELECT GET_LOCK('office_test_material_supplier_events',0)")->fetchColumn()!==1)throw new RuntimeException('SUPPLIER_LOCK_UNAVAILABLE');
    try{
        $q->execute([$id]);$previous=$q->fetchColumn();$table->execute(['office_material_supplier_events']);$present=$table->fetchColumn();
        if($previous!==false){
            if($present!=='InnoDB'||!hash_equals($checksum,(string)$previous))throw new RuntimeException('SUPPLIER_SCHEMA_MISMATCH');
            return 'ALREADY_REGISTERED';
        }
        if($present!==false)throw new RuntimeException('SUPPLIER_EXISTING_UNREGISTERED_TABLE');
        foreach(['brebo_supplier','office_crm_relations','office_crm_relation_roles','office_crm_external_identities']as$name){
            $table->execute([$name]);if($table->fetchColumn()!=='InnoDB')throw new RuntimeException('SUPPLIER_PREREQUISITE_MISSING');
        }
        if(!$apply)return 'PENDING_SUPPLIER_EVENTS';
        $db->exec($sql);
        $table->execute(['office_material_supplier_events']);if($table->fetchColumn()!=='InnoDB')throw new RuntimeException('SUPPLIER_SCHEMA_INSTALL_FAILED');
        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$id,$checksum]);
        return 'CREATED_REQUIRES_ACTIVATION';
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_material_supplier_events')");}
}
