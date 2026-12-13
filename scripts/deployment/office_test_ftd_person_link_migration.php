<?php
declare(strict_types=1);

/** Opt-in test-only, additive identity link. No personnel or authorization mutation. */
function officeTestMigrateFtdPersonLinks(PDO $db,string $candidate):void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),
            ['brebo_office_test','u213420663_office_test','office_ftd_person_ci'],true))
        throw new RuntimeException('FTD_PERSON_TEST_DATABASE_REQUIRED');
    $parents=['office_person_id'=>'office_inzet_people','linked_by_operator_id'=>'office_operator_accounts','review_project_id'=>'office_projects'];
    $parent=$db->prepare("SELECT c.COLUMN_TYPE,t.ENGINE FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
        WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? AND c.COLUMN_NAME='id'");
    foreach($parents as $table){
        $parent->execute([$table]);$r=$parent->fetch(PDO::FETCH_ASSOC);
        if(!$r||!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',strtolower($r['COLUMN_TYPE']))
            ||strcasecmp($r['ENGINE'],'InnoDB')!==0)throw new RuntimeException('FTD_PERSON_PARENT_UNVERIFIED');
    }
    $path=$candidate.'/schema/office-ftd-person-links.sql';
    if(!is_file($path)||is_link($path))throw new RuntimeException('FTD_PERSON_SCHEMA_MISSING');
    $sql=file_get_contents($path);
    if(!is_string($sql)||substr_count($sql,';')!==1||!str_starts_with($sql,'CREATE TABLE IF NOT EXISTS office_ftd_person_links (')
        ||!str_ends_with(trim($sql),') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'))
        throw new RuntimeException('FTD_PERSON_UNREVIEWED_DDL');
    $id='ftd-person-links-20261212-v1';$checksum=hash('sha256',$sql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$existing=$lookup->fetchColumn();
    $engine=static fn()=>$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_ftd_person_links'")->fetchColumn();
    if(($existing===false)!==($engine()===false)||($existing!==false&&!hash_equals((string)$existing,$checksum)))
        throw new RuntimeException('FTD_PERSON_SCHEMA_OR_CHECKSUM_REVIEW_REQUIRED');
    if($existing===false)$db->exec($sql);
    if(strcasecmp((string)$engine(),'InnoDB')!==0)throw new RuntimeException('FTD_PERSON_ENGINE_UNVERIFIED');
    $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_ftd_person_links' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    if($columns!==['source_instance','source_id','source_generation','office_person_id','review_project_id',
        'source_sha256','linked_by_operator_id','reason','linked_at'])throw new RuntimeException('FTD_PERSON_COLUMNS_UNVERIFIED');
    $pk=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_ftd_person_links' AND INDEX_NAME=? AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
    foreach(['PRIMARY'=>['source_instance','source_id','source_generation'],'uq_ftd_person_target'=>['office_person_id']] as $name=>$key){
        $pk->execute([$name]);
        if($pk->fetchAll(PDO::FETCH_COLUMN)!==$key)throw new RuntimeException('FTD_PERSON_KEY_UNVERIFIED');
    }
    $fk=$db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_ftd_person_links' AND COLUMN_NAME=? AND REFERENCED_TABLE_NAME=? AND REFERENCED_COLUMN_NAME='id'");
    foreach($parents as $column=>$table){
        $fk->execute([$column,$table]);
        if((int)$fk->fetchColumn()!==1)throw new RuntimeException('FTD_PERSON_FOREIGN_KEY_UNVERIFIED');
    }
    if($existing===false){
        $add=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
        $add->execute([$id,$checksum]);
    }
    echo "OFFICE_TEST_FTD_PERSON_LINK_SCHEMA_PASS\n";
}
