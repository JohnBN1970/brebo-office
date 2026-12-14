<?php
declare(strict_types=1);

/** Opt-in test-only registered migration; never called from a web request. */
function officeTestMigrateFtdProjectLinks(PDO $db,string $candidate): void
{
    if(PHP_SAPI!=='cli' || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql' || $db->inTransaction()
        || !in_array($db->query('SELECT DATABASE()')->fetchColumn(),
            ['u213420663_office_test','brebo_office_test','office_ftd_project_ci'],true)) {
        throw new RuntimeException('FTD_LINK_ISOLATED_DATABASE_REQUIRED');
    }
    foreach(['office_projects','office_operator_accounts'] as $parent) {
        $q=$db->prepare("SELECT c.COLUMN_TYPE,t.ENGINE FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? AND c.COLUMN_NAME='id'");
        $q->execute([$parent]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row || !preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',strtolower($row['COLUMN_TYPE']))
            || strcasecmp($row['ENGINE'],'InnoDB')!==0) throw new RuntimeException('FTD_LINK_PARENT_UNVERIFIED');
    }
    $path=$candidate.'/schema/office-ftd-project-links.sql';
    if(!is_file($path)||is_link($path)) throw new RuntimeException('FTD_LINK_SOURCE_MISSING');
    $sql=file_get_contents($path);
    if(!is_string($sql)||substr_count($sql,';')!==1
        || !str_starts_with($sql,'CREATE TABLE IF NOT EXISTS office_ftd_project_links (')
        || !str_ends_with(trim($sql),') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;')) {
        throw new RuntimeException('FTD_LINK_UNREVIEWED_DDL');
    }
    $id='ftd-project-links-20261212-v1';$checksum=hash('sha256',$sql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$previous=$lookup->fetchColumn();
    $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_ftd_project_links'")->fetchColumn();
    if(($previous===false)!==($engine===false) || ($previous!==false&&!hash_equals((string)$previous,$checksum))) {
        throw new RuntimeException('FTD_LINK_SCHEMA_OR_CHECKSUM_REVIEW_REQUIRED');
    }
    if($previous===false) $db->exec($sql);
    $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_ftd_project_links' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    if($columns!==['source_instance','source_id','source_generation','office_project_id','source_sha256',
        'linked_by_operator_id','link_kind','reason','linked_at']) throw new RuntimeException('FTD_LINK_COLUMNS_UNVERIFIED');
    $index=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_ftd_project_links' AND INDEX_NAME=? AND NON_UNIQUE=0
        ORDER BY SEQ_IN_INDEX");
    foreach(['PRIMARY'=>['source_instance','source_id','source_generation'],'uq_ftd_office_project'=>['office_project_id']] as $name=>$fields) {
        $index->execute([$name]);
        if($index->fetchAll(PDO::FETCH_COLUMN)!==$fields) throw new RuntimeException('FTD_LINK_INDEX_UNVERIFIED');
    }
    $foreign=$db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_ftd_project_links' AND COLUMN_NAME=?
        AND REFERENCED_TABLE_NAME=? AND REFERENCED_COLUMN_NAME='id'");
    foreach(['office_project_id'=>'office_projects','linked_by_operator_id'=>'office_operator_accounts'] as $field=>$parent) {
        $foreign->execute([$field,$parent]);
        if((int)$foreign->fetchColumn()!==1) throw new RuntimeException('FTD_LINK_FOREIGN_KEY_UNVERIFIED');
    }
    $register=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES (?,?)');
    $register->execute([$id,$checksum]);
    echo "OFFICE_TEST_FTD_PROJECT_LINK_SCHEMA_PASS\n";
}
