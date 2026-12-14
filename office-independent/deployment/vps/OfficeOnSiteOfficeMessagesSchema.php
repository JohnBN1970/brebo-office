<?php
declare(strict_types=1);

/** Exact reviewed additive report migration; caller owns privileged connection/backup. */
final class OfficeOnSiteOfficeMessagesSchema
{
    public const ID='onsite-office-messages-20261214-v1';
    public const SOURCE='schema/office-onsite-office-messages.sql';
    public const BLOB='63f4c71c83dbb87d343a0db8e9689e85fb7ea63a';
    public const TABLES=['office_onsite_office_messages','office_onsite_office_message_recipients','office_onsite_office_message_documents'];
    private const REPORT_BLOB='c4af70e6c0598cab79fc16c3f7f67c80b03ddfc8';

    private static function reviewed(string $root,string $relative,string $blob): string {
        $path=$root.'/'.$relative;
        if(!is_file($path)||is_link($path)||realpath($path)!==$path)throw new RuntimeException('OFFICE_MESSAGE_SOURCE_UNSAFE');
        $sql=file_get_contents($path);
        if(!is_string($sql)||!hash_equals($blob,sha1('blob '.strlen($sql)."\0".$sql)))throw new RuntimeException('OFFICE_MESSAGE_REVIEWED_SOURCE_CHANGED');
        return $sql;
    }
    public static function source(string $root): array {
        $sql=self::reviewed($root,self::SOURCE,self::BLOB);
        $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
        if(count($statements)!==3)throw new RuntimeException('OFFICE_MESSAGE_STATEMENT_COUNT');
        foreach(self::TABLES as $i=>$table)if(!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$table.' (')
            ||!str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'))throw new RuntimeException('OFFICE_MESSAGE_DDL_SCOPE');
        return ['checksum'=>hash('sha256',$sql),'statements'=>$statements];
    }
    private static function query(PDO $db,string $sql,array $args): PDOStatement {$q=$db->prepare($sql);$q->execute($args);return $q;}
    private static function columns(PDO $db,string $table): array {
        $q=self::query($db,'SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,c.COLLATION_NAME,t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
            ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? ORDER BY c.ORDINAL_POSITION',[$table]);
        $out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            if($row['ENGINE']!=='InnoDB')throw new RuntimeException('OFFICE_MESSAGE_ENGINE_'.$table);
            $out[$row['COLUMN_NAME']]=[preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE'])),$row['IS_NULLABLE'],$row['COLLATION_NAME']];
        }
        return $out;
    }
    private static function key(PDO $db,string $table,string $index,array $columns): bool {
        return self::query($db,'SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0
            AND SUB_PART IS NULL ORDER BY SEQ_IN_INDEX',[$table,$index])->fetchAll(PDO::FETCH_COLUMN)===$columns;
    }
    private static function prerequisite(PDO $db,string $root): void {
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('OFFICE_MESSAGE_MYSQL_REQUIRED');
        $report=self::reviewed($root,'schema/office-onsite-project-reports.sql',self::REPORT_BLOB);
        $prior=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',['onsite-project-reports-20261210-v1'])->fetchColumn();
        if($prior===false||!hash_equals(hash('sha256',$report),(string)$prior))throw new RuntimeException('REPORT_MIGRATION_REQUIRED');
        foreach(['office_projects','office_inzet_people','office_operator_accounts','office_documents','office_document_originals'] as $table){
            if((self::columns($db,$table)['id']??null)!==['bigint unsigned','NO',null]||!self::key($db,$table,'PRIMARY',['id']))
                throw new RuntimeException('OFFICE_MESSAGE_PARENT_KEY_'.$table);
        }
        if((self::columns($db,'office_onsite_project_reports')['event_id']??null)!==['char(36)','NO','ascii_bin']
            ||!self::key($db,'office_onsite_project_reports','PRIMARY',['event_id']))
            throw new RuntimeException('OFFICE_MESSAGE_PARENT_KEY');
        foreach([
            'office_onsite_project_reports'=>['person_id','project_id'],
            'office_projects'=>['title'],
            'office_inzet_project_team'=>['project_id','person_id'],
            'office_onsite_device_tokens'=>['token_hash','person_id','expires_at','revoked_at'],
            'office_inzet_people'=>['active','display_name'],
            'office_project_memberships'=>['project_id','operator_id','permission'],
            'office_operator_accounts'=>['active'],
            'office_document_contexts'=>['document_id','context_type','context_id'],
            'office_documents'=>['original_id','title','original_filename','mime_type','lifecycle_status'],
            'office_document_originals'=>['storage_key','storage_provider','byte_size','sha256']
        ] as $table=>$needed)if(array_diff($needed,array_keys(self::columns($db,$table)))!==[])throw new RuntimeException('OFFICE_MESSAGE_REQUIRED_COLUMNS_'.$table);
    }
    public static function verify(PDO $db): void {
        $big=['bigint unsigned','NO'];$event=['char(36)','NO'];$date=['timestamp','NO'];$nullableDate=['timestamp','YES'];
        $expected=[
            self::TABLES[0]=>['message_id'=>$event,'project_id'=>$big,'sent_by'=>$big,'reply_event_id'=>['char(36)','YES'],
                'body'=>['text','NO'],'payload_sha256'=>['char(64)','NO'],'sent_at'=>$date],
            self::TABLES[1]=>['message_id'=>$event,'person_id'=>$big,'received_at'=>$nullableDate,'read_at'=>$nullableDate],
            self::TABLES[2]=>['message_id'=>$event,'position'=>['tinyint unsigned','NO'],'document_id'=>$big,'original_id'=>$big]
        ];
        $fks=[
            self::TABLES[0]=>[['office_projects',['project_id'],['id']],['office_operator_accounts',['sent_by'],['id']],
                ['office_onsite_project_reports',['reply_event_id'],['event_id']]],
            self::TABLES[1]=>[[self::TABLES[0],['message_id'],['message_id']],['office_inzet_people',['person_id'],['id']]],
            self::TABLES[2]=>[[self::TABLES[0],['message_id'],['message_id']],['office_documents',['document_id'],['id']],
                ['office_document_originals',['original_id'],['id']]]
        ];
        $checks=[self::TABLES[0]=>[],self::TABLES[1]=>['chk_onsite_office_msg_receipt'],self::TABLES[2]=>['chk_onsite_office_msg_doc_pos']];
        foreach($expected as $table=>$definition){
            $columns=self::columns($db,$table);
            if(array_map(static fn($v)=>array_slice($v,0,2),$columns)!==$definition)throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_COLUMNS_'.$table);
            foreach(array_intersect(['message_id','reply_event_id','payload_sha256'],array_keys($columns)) as $column)
                if($columns[$column][2]!=='ascii_bin')throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_COLLATION_'.$column);
            $primary=match($table){self::TABLES[0]=>['message_id'],self::TABLES[1]=>['message_id','person_id'],default=>['message_id','position']};
            if(!self::key($db,$table,'PRIMARY',$primary))throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_PRIMARY_'.$table);
            $q=self::query($db,'SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE,r.UPDATE_RULE
                FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
                WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION',[$table]);
            $actual=[];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                if(!in_array($row['DELETE_RULE'],['RESTRICT','NO ACTION'],true)||!in_array($row['UPDATE_RULE'],['RESTRICT','NO ACTION'],true))
                    throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_CASCADE_'.$table);
                $k=$row['CONSTRAINT_NAME'];$actual[$k][0]=$row['REFERENCED_TABLE_NAME'];$actual[$k][1][]=$row['COLUMN_NAME'];$actual[$k][2][]=$row['REFERENCED_COLUMN_NAME'];
            }
            if(count($actual)!==count($fks[$table]))throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_FK_COUNT_'.$table);
            foreach($fks[$table] as $fk)if(!in_array($fk,array_values($actual),true))throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_FK_'.$table);
            $actualChecks=self::query($db,"SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_TYPE='CHECK' ORDER BY CONSTRAINT_NAME",[$table])->fetchAll(PDO::FETCH_COLUMN);
            if($actualChecks!==$checks[$table])throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_CHECKS_'.$table);
        }
        if(!self::key($db,self::TABLES[2],'uq_onsite_office_msg_doc',['message_id','document_id']))throw new RuntimeException('OFFICE_MESSAGE_SCHEMA_DOCUMENT_UNIQUE');
    }
    public static function plan(PDO $db,string $root): array {
        self::prerequisite($db,$root);$source=self::source($root);
        $previous=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID])->fetchColumn();
        if($previous!==false&&!hash_equals((string)$previous,$source['checksum']))throw new RuntimeException('OFFICE_MESSAGE_MIGRATION_CHECKSUM_CHANGED');
        $existing=self::query($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?)',self::TABLES)->fetchAll(PDO::FETCH_COLUMN);
        if($existing===[]&&$previous===false)return ['status'=>'PENDING','checksum'=>$source['checksum']];
        if(count($existing)!==3||$previous===false)throw new RuntimeException('OFFICE_MESSAGE_PARTIAL_OR_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
        self::verify($db);return ['status'=>'VERIFIED','checksum'=>$source['checksum']];
    }
    /** Caller must hold a migration lock and prove a verified private backup. */
    public static function install(PDO $db,string $root): void {
        if(self::plan($db,$root)['status']==='VERIFIED')return;
        $source=self::source($root);
        foreach($source['statements'] as $sql)$db->exec($sql);
        self::verify($db);
        self::query($db,'INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)',[self::ID,$source['checksum']]);
        if(self::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('OFFICE_MESSAGE_POST_INSTALL_UNVERIFIED');
    }
}
