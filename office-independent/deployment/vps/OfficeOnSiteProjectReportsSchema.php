<?php
declare(strict_types=1);

/** Exact reviewed additive report migration; caller owns privileged connection/backup. */
final class OfficeOnSiteProjectReportsSchema
{
    public const ID='onsite-project-reports-20261210-v1';
    public const SOURCE='schema/office-onsite-project-reports.sql';
    public const BLOB='c4af70e6c0598cab79fc16c3f7f67c80b03ddfc8';
    public const TABLES=['office_onsite_project_reports','office_onsite_report_documents'];
    private const PACKAGE_BLOB='e3bdaa6c50e5577cf2827a4075cc8cbf92ae3e7f';

    private static function reviewed(string $root,string $relative,string $blob): string {
        $path=$root.'/'.$relative;
        if(!is_file($path)||is_link($path)||realpath($path)!==$path)throw new RuntimeException('REPORT_SOURCE_UNSAFE');
        $sql=file_get_contents($path);
        if(!is_string($sql)||!hash_equals($blob,sha1('blob '.strlen($sql)."\0".$sql)))throw new RuntimeException('REPORT_REVIEWED_SOURCE_CHANGED');
        return $sql;
    }
    public static function source(string $root): array {
        $sql=self::reviewed($root,self::SOURCE,self::BLOB);
        $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
        if(count($statements)!==2)throw new RuntimeException('REPORT_STATEMENT_COUNT');
        foreach(self::TABLES as $i=>$table)if(!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$table.' (')
            ||!str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'))throw new RuntimeException('REPORT_DDL_SCOPE');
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
            if($row['ENGINE']!=='InnoDB')throw new RuntimeException('REPORT_ENGINE_'.$table);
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
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('REPORT_MYSQL_REQUIRED');
        $package=self::reviewed($root,'schema/office-onsite-workpackages.sql',self::PACKAGE_BLOB);
        $prior=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',['onsite-workpackages-20261210-v1'])->fetchColumn();
        if($prior===false||!hash_equals(hash('sha256',$package),(string)$prior))throw new RuntimeException('REPORT_PACKAGE_MIGRATION_REQUIRED');
        foreach(['office_projects','office_inzet_people','office_operator_accounts','office_documents','office_document_originals'] as $table){
            if((self::columns($db,$table)['id']??null)!==['bigint unsigned','NO',null]||!self::key($db,$table,'PRIMARY',['id']))
                throw new RuntimeException('REPORT_PARENT_KEY_'.$table);
        }
        $columns=self::columns($db,'office_onsite_package_releases');
        if(($columns['project_id']??null)!==['bigint unsigned','NO',null]
            ||($columns['wbs_node_id']??null)!==['bigint unsigned','NO',null]
            ||($columns['release_revision']??null)!==['int unsigned','NO',null]
            ||!self::key($db,'office_onsite_package_releases','PRIMARY',['project_id','wbs_node_id','release_revision']))
            throw new RuntimeException('REPORT_PACKAGE_PARENT_KEY');
        foreach([
            'office_onsite_package_recipients'=>['project_id','wbs_node_id','release_revision','person_id'],
            'office_project_wbs_nodes'=>['id','project_id','revision','code'],
            'office_inzet_project_team'=>['project_id','person_id'],
            'office_onsite_device_tokens'=>['token_hash','person_id','expires_at','revoked_at'],
            'office_inzet_people'=>['active','display_name'],
            'office_project_memberships'=>['project_id','operator_id','permission'],
            'office_operator_accounts'=>['active'],
            'office_document_contexts'=>['document_id','context_type','context_id'],
            'office_documents'=>['original_id','original_filename','mime_type','lifecycle_status'],
            'office_document_originals'=>['storage_key','storage_provider','byte_size','sha256']
        ] as $table=>$needed)if(array_diff($needed,array_keys(self::columns($db,$table)))!==[])throw new RuntimeException('REPORT_REQUIRED_COLUMNS_'.$table);
    }
    public static function verify(PDO $db): void {
        $big=['bigint unsigned','NO'];$int=['int unsigned','NO'];$event=['char(36)','NO'];
        $expected=[
            self::TABLES[0]=>['event_id'=>$event,'project_id'=>$big,'person_id'=>$big,'wbs_node_id'=>['bigint unsigned','YES'],
                'release_revision'=>['int unsigned','YES'],'kind'=>['varchar(32)','NO'],'source_language'=>['varchar(64)','YES'],
                'original_text'=>['text','NO'],'material_request_json'=>['text','YES'],'payload_sha256'=>['char(64)','NO'],
                'received_at'=>['timestamp','NO'],'reviewed_by'=>['bigint unsigned','YES'],'reviewed_at'=>['timestamp','YES'],'review_note'=>['text','YES']],
            self::TABLES[1]=>['event_id'=>$event,'position'=>['tinyint unsigned','NO'],'document_id'=>$big,'original_id'=>$big]
        ];
        $fks=[
            self::TABLES[0]=>[['office_projects',['project_id'],['id']],['office_inzet_people',['person_id'],['id']],
                ['office_onsite_package_releases',['project_id','wbs_node_id','release_revision'],['project_id','wbs_node_id','release_revision']],
                ['office_operator_accounts',['reviewed_by'],['id']]],
            self::TABLES[1]=>[[self::TABLES[0],['event_id'],['event_id']],['office_documents',['document_id'],['id']],['office_document_originals',['original_id'],['id']]]
        ];
        $checks=[self::TABLES[0]=>['chk_onsite_report_kind','chk_onsite_report_package'],self::TABLES[1]=>['chk_onsite_report_position']];
        foreach($expected as $table=>$definition){
            $columns=self::columns($db,$table);
            if(array_map(static fn($v)=>array_slice($v,0,2),$columns)!==$definition)throw new RuntimeException('REPORT_SCHEMA_COLUMNS_'.$table);
            foreach(array_intersect(['event_id','source_language','payload_sha256'],array_keys($columns)) as $column)
                if($columns[$column][2]!=='ascii_bin')throw new RuntimeException('REPORT_SCHEMA_COLLATION_'.$column);
            $primary=$table===self::TABLES[0]?['event_id']:['event_id','position'];
            if(!self::key($db,$table,'PRIMARY',$primary))throw new RuntimeException('REPORT_SCHEMA_PRIMARY_'.$table);
            $q=self::query($db,'SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE,r.UPDATE_RULE
                FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
                WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION',[$table]);
            $actual=[];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                if(!in_array($row['DELETE_RULE'],['RESTRICT','NO ACTION'],true)||!in_array($row['UPDATE_RULE'],['RESTRICT','NO ACTION'],true))
                    throw new RuntimeException('REPORT_SCHEMA_CASCADE_'.$table);
                $k=$row['CONSTRAINT_NAME'];$actual[$k][0]=$row['REFERENCED_TABLE_NAME'];$actual[$k][1][]=$row['COLUMN_NAME'];$actual[$k][2][]=$row['REFERENCED_COLUMN_NAME'];
            }
            if(count($actual)!==count($fks[$table]))throw new RuntimeException('REPORT_SCHEMA_FK_COUNT_'.$table);
            foreach($fks[$table] as $fk)if(!in_array($fk,array_values($actual),true))throw new RuntimeException('REPORT_SCHEMA_FK_'.$table);
            $actualChecks=self::query($db,"SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_TYPE='CHECK' ORDER BY CONSTRAINT_NAME",[$table])->fetchAll(PDO::FETCH_COLUMN);
            if($actualChecks!==$checks[$table])throw new RuntimeException('REPORT_SCHEMA_CHECKS_'.$table);
        }
        if(!self::key($db,self::TABLES[1],'uq_onsite_report_document',['document_id']))throw new RuntimeException('REPORT_SCHEMA_DOCUMENT_UNIQUE');
    }
    public static function plan(PDO $db,string $root): array {
        self::prerequisite($db,$root);$source=self::source($root);
        $previous=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID])->fetchColumn();
        if($previous!==false&&!hash_equals((string)$previous,$source['checksum']))throw new RuntimeException('REPORT_MIGRATION_CHECKSUM_CHANGED');
        $existing=self::query($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?)',self::TABLES)->fetchAll(PDO::FETCH_COLUMN);
        if($existing===[]&&$previous===false)return ['status'=>'PENDING','checksum'=>$source['checksum']];
        if(count($existing)!==2||$previous===false)throw new RuntimeException('REPORT_PARTIAL_OR_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
        self::verify($db);return ['status'=>'VERIFIED','checksum'=>$source['checksum']];
    }
    /** Caller must hold a migration lock and prove a verified private backup. */
    public static function install(PDO $db,string $root): void {
        if(self::plan($db,$root)['status']==='VERIFIED')return;
        $source=self::source($root);
        foreach($source['statements'] as $sql)$db->exec($sql);
        self::verify($db);
        self::query($db,'INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)',[self::ID,$source['checksum']]);
        if(self::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('REPORT_POST_INSTALL_UNVERIFIED');
    }
}
