<?php
declare(strict_types=1);
// Privileged explicit additive migration, never called from HTTP or mail import.
function mailCrmReceiptMigrate(PDO $db,bool $apply):string
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction())throw new RuntimeException('CLI_MYSQL_REQUIRED');
    if(!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test','office_material_import_test'],true))
        throw new RuntimeException('TEST_DATABASE_REQUIRED');
    $id='office-mail-crm-receipt-20261214-v1';
    $ddl="ALTER TABLE office_mail_messages
        ADD COLUMN crm_receipt_checked_at DATETIME NULL DEFAULT NULL,
        ADD COLUMN crm_receipt_json TEXT NULL DEFAULT NULL,
        ADD INDEX ix_office_mail_crm_receipt_pending (mailbox_id,crm_receipt_checked_at,id),
        ALGORITHM=INPLACE, LOCK=NONE";
    $checksum=hash('sha256',$ddl);
    $columns=$db->prepare("SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
    $engine=$db->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
    // Verify prerequisites without adding or altering unrelated schemas.
    foreach([
        'office_mail_messages'=>['id','mailbox_id','source_hash','sender','subject','body_text'],
        'office_mail_mailboxes'=>['id','address','active','mailbox_type'],
        'office_mail_mailbox_access'=>['mailbox_id','operator_id','can_read'],
        'office_crm_relations'=>['id','display_name','legal_name','relation_kind','status','email','invoice_email','offer_email'],
        'office_crm_relation_roles'=>['relation_id','role_code'],
        'office_crm_relation_contacts'=>['relation_id','contact_id'],
        'office_crm_contact_people'=>['id','status','email'],
        'office_development_migrations'=>['migration_id','checksum']
    ]as$table=>$required){
        $engine->execute([$table]);$columns->execute([$table]);
        if($engine->fetchColumn()!=='InnoDB'||array_diff($required,array_column($columns->fetchAll(PDO::FETCH_ASSOC),'COLUMN_NAME'))!==[])
            throw new RuntimeException('MAIL_CRM_RECEIPT_PREREQUISITE_MISSING');
    }
    $index=$db->prepare("SELECT COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_mail_messages' AND INDEX_NAME='ix_office_mail_crm_receipt_pending' ORDER BY SEQ_IN_INDEX");
    $inspect=static function()use($columns,$index):array{
        $columns->execute(['office_mail_messages']);
        $found=[];
        foreach($columns->fetchAll(PDO::FETCH_ASSOC)as$row)if(in_array($row['COLUMN_NAME'],['crm_receipt_checked_at','crm_receipt_json'],true))$found[$row['COLUMN_NAME']]=$row;
        $index->execute();$keys=$index->fetchAll(PDO::FETCH_ASSOC);
        $valid=count($found)===2&&($found['crm_receipt_checked_at']['DATA_TYPE']??'')==='datetime'
            &&($found['crm_receipt_json']['DATA_TYPE']??'')==='text'
            &&array_filter($found,static fn(array $r):bool=>$r['IS_NULLABLE']!=='YES'||!in_array($r['COLUMN_DEFAULT'],[null,'NULL'],true))===[]
            &&array_column($keys,'COLUMN_NAME')===['mailbox_id','crm_receipt_checked_at','id']
            &&array_filter($keys,static fn(array $r):bool=>(int)$r['NON_UNIQUE']!==1)===[];
        return ['present'=>$found!==[]||$keys!==[],'valid'=>$valid];
    };
    if((int)$db->query("SELECT GET_LOCK('office_test_mail_crm_receipt_schema',0)")->fetchColumn()!==1)
        throw new RuntimeException('MAIL_CRM_RECEIPT_LOCK_UNAVAILABLE');
    try{
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([$id]);$previous=$q->fetchColumn();$schema=$inspect();
        if($previous!==false){
            if(!hash_equals($checksum,(string)$previous)||!$schema['valid'])throw new RuntimeException('MAIL_CRM_RECEIPT_SCHEMA_MISMATCH');
            return 'ALREADY_REGISTERED';
        }
        if($schema['present'])throw new RuntimeException('MAIL_CRM_RECEIPT_UNREGISTERED_OR_PARTIAL_SCHEMA');
        if(!$apply)return 'PENDING_MAIL_CRM_RECEIPT';
        $db->exec($ddl);
        if(!$inspect()['valid'])throw new RuntimeException('MAIL_CRM_RECEIPT_SCHEMA_INSTALL_FAILED');
        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$id,$checksum]);
        return 'CREATED_REQUIRES_ACTIVATION';
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_mail_crm_receipt_schema')");}
}
