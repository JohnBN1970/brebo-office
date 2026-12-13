<?php
declare(strict_types=1);
// Privileged, explicit migration; never called from a web request.
function materialSupplierProfilesMigrate(PDO $db,string $release,bool $apply):string
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction())throw new RuntimeException('CLI_MYSQL_REQUIRED');
    if(!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','office_material_import_test'],true))throw new RuntimeException('TEST_DATABASE_REQUIRED');
    $sql=file_get_contents($release.'/schema/office-material-supplier-profiles.sql');
    $supplierSql=file_get_contents($release.'/schema/office-material-supplier-events.sql');
    if(!is_string($sql)||!hash_equals('f9de5adb364ecb0f82066dd92313c8a2b43f44d0',sha1('blob '.strlen($sql)."\0".$sql))
        ||!is_string($supplierSql)||!hash_equals('7e6ee96727978b5c5c4b9276ba438123cf2855f1',sha1('blob '.strlen($supplierSql)."\0".$supplierSql)))throw new RuntimeException('PROFILE_DDL_INVALID');
    $checksum=hash('sha256',$sql);$id='material-supplier-profiles-20261213-v1';
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $q->execute(['canonical-material-catalog-20261212-v1']);
    if(!hash_equals('ce1dc45b2656f669103ab79cd21dd7d48a6b5112b00f7c6cb035ae4f8b65214b',(string)$q->fetchColumn()))throw new RuntimeException('CATALOG_NOT_VERIFIED');
    $q->execute(['material-supplier-events-20261213-v1']);
    if(!hash_equals(hash('sha256',$supplierSql),(string)$q->fetchColumn()))throw new RuntimeException('SUPPLIER_EVENTS_NOT_VERIFIED');
    $table=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $name='office_material_supplier_profile_revisions';
    $verify=static function()use($db,$table,$name):bool{
        $table->execute([$name]);if($table->fetchColumn()!=='InnoDB')return false;
        $columns=$db->prepare('SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH,COLUMN_TYPE,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $columns->execute([$name]);$rows=$columns->fetchAll(PDO::FETCH_ASSOC);
        $expected=['id'=>['bigint',0],'supplier_id'=>['int',0],'relation_id'=>['bigint',0],'layout_sha256'=>['char',64],
            'revision'=>['int',0],'profile_json'=>['text',65535],'source_reference'=>['varchar',255],'source_sha256'=>['char',64],
            'archive_sha256'=>['char',64],'comparison_sha256'=>['char',64],'actor_operator_id'=>['varchar',128],
            'reason'=>['varchar',500],'created_at'=>['timestamp',0]];
        if(array_column($rows,'COLUMN_NAME')!==array_keys($expected))return false;
        foreach($rows as$row){
            [$type,$length]=$expected[$row['COLUMN_NAME']];
            if($row['DATA_TYPE']!==$type||$row['IS_NULLABLE']!=='NO'||($length!==0&&$type!=='text'&&(int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length)
                ||(in_array($type,['int','bigint'],true)&&!str_contains($row['COLUMN_TYPE'],'unsigned')))return false;
        }
        if(!str_contains($rows[0]['EXTRA'],'auto_increment'))return false;
        $indexes=$db->prepare("SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX");
        $indexes->execute([$name]);$unique=[];foreach($indexes->fetchAll(PDO::FETCH_ASSOC)as$row)$unique[$row['INDEX_NAME']][]=$row['COLUMN_NAME'];
        if(($unique['PRIMARY']??null)!==['id']||($unique['uq_material_profile_revision']??null)!==['supplier_id','layout_sha256','revision'])return false;
        $fk=$db->prepare("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME");
        $fk->execute([$name]);$links=$fk->fetchAll(PDO::FETCH_NUM);
        return $links===[['relation_id','office_crm_relations','id'],['supplier_id','brebo_supplier','id']];
    };
    if((int)$db->query("SELECT GET_LOCK('office_test_material_supplier_profiles',0)")->fetchColumn()!==1)throw new RuntimeException('PROFILE_LOCK_UNAVAILABLE');
    try{
        $q->execute([$id]);$previous=$q->fetchColumn();$table->execute([$name]);$present=$table->fetchColumn();
        if($previous!==false){
            if(!hash_equals($checksum,(string)$previous)||!$verify())throw new RuntimeException('PROFILE_SCHEMA_MISMATCH');
            return 'ALREADY_REGISTERED';
        }
        if($present!==false)throw new RuntimeException('PROFILE_EXISTING_UNREGISTERED_TABLE');
        foreach(['brebo_supplier','office_material_supplier_events','office_crm_relations']as$dependency){
            $table->execute([$dependency]);if($table->fetchColumn()!=='InnoDB')throw new RuntimeException('PROFILE_PREREQUISITE_MISSING');
        }
        if(!$apply)return 'PENDING_SUPPLIER_PROFILES';
        $db->exec($sql);if(!$verify())throw new RuntimeException('PROFILE_SCHEMA_INSTALL_FAILED');
        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$id,$checksum]);
        return 'CREATED_REQUIRES_ACTIVATION';
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_material_supplier_profiles')");}
}
