<?php
declare(strict_types=1);

/** Single reviewed additive migration. No connection setup, DDL on request, or flag activation. */
final class OfficeOnSiteWorkPackageSchema
{
    public const ID='onsite-workpackages-20261210-v1';
    public const SOURCE='schema/office-onsite-workpackages.sql';
    public const BLOB='e3bdaa6c50e5577cf2827a4075cc8cbf92ae3e7f';
    public const TABLES=['office_onsite_package_releases','office_onsite_package_recipients','office_onsite_package_documents'];

    public static function source(string $root): array {
        $path=$root.'/'.self::SOURCE;
        if(!is_file($path)||is_link($path)||realpath($path)!==$path) throw new RuntimeException('PACKAGE_SOURCE_UNSAFE');
        $sql=file_get_contents($path);
        if(!is_string($sql)||!hash_equals(self::BLOB,sha1('blob '.strlen($sql)."\0".$sql))) throw new RuntimeException('PACKAGE_REVIEWED_SOURCE_CHANGED');
        $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
        if(count($statements)!==count(self::TABLES)) throw new RuntimeException('PACKAGE_STATEMENT_COUNT');
        foreach(self::TABLES as $i=>$table) if(!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$table.' (')||
            !str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) throw new RuntimeException('PACKAGE_DDL_SCOPE');
        return ['checksum'=>hash('sha256',$sql),'statements'=>$statements];
    }

    private static function columns(PDO $db,string $table): array {
        $q=$db->prepare('SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
            ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? ORDER BY c.ORDINAL_POSITION');
        $q->execute([$table]);$out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            if($row['ENGINE']!=='InnoDB')throw new RuntimeException('PACKAGE_ENGINE_'.$table);
            $out[$row['COLUMN_NAME']]=[preg_replace('/\b(bigint|int)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE'])),$row['IS_NULLABLE']];
        }
        return $out;
    }

    private static function uniqueKey(PDO $db,string $table,array $expected): bool {
        $q=$db->prepare('SELECT INDEX_NAME,COLUMN_NAME,SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $q->execute([$table]);$keys=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$keys[$row['INDEX_NAME']][]=$row['SUB_PART']===null?$row['COLUMN_NAME']:'PREFIX';
        return in_array($expected,$keys,true);
    }

    public static function prerequisites(PDO $db): void {
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('PACKAGE_MYSQL_REQUIRED');
        $parents=[
            'office_project_wbs_nodes'=>['project_id','id'],
            'office_inzet_people'=>['id'],
            'office_documents'=>['id'],
            'office_document_originals'=>['id'],
        ];
        foreach($parents as $table=>$key){
            $columns=self::columns($db,$table);
            foreach($key as $column)if(($columns[$column]??null)!==['bigint unsigned','NO'])throw new RuntimeException('PACKAGE_PARENT_ID_'.$table);
            if(!self::uniqueKey($db,$table,$key))throw new RuntimeException('PACKAGE_PARENT_KEY_'.$table);
        }
        foreach([
            'office_project_wbs_nodes'=>['code','title','revision'],
            'office_inzet_people'=>['display_name','active'],
            'office_inzet_project_team'=>['project_id','person_id','role_label'],
            'office_project_memberships'=>['project_id','operator_id','permission'],
            'office_operator_accounts'=>['id','active'],
            'office_onsite_device_tokens'=>['token_hash','person_id','expires_at','revoked_at'],
            'office_documents'=>['original_id','title','original_filename','mime_type','lifecycle_status'],
            'office_document_originals'=>['storage_provider','storage_key'],
            'office_document_contexts'=>['document_id','context_type','context_id'],
            'office_development_migrations'=>['migration_id','checksum']
        ] as $table=>$needed)if(array_diff($needed,array_keys(self::columns($db,$table)))!==[])throw new RuntimeException('PACKAGE_REQUIRED_COLUMNS_'.$table);
    }

    public static function verify(PDO $db): void {
        $big=['bigint unsigned','NO'];$int=['int unsigned','NO'];$time=['timestamp','NO'];
        $base=['project_id'=>$big,'wbs_node_id'=>$big,'release_revision'=>$int];
        $definitions=[
            self::TABLES[0]=>$base+['wbs_revision'=>$int,'instructions'=>['text','NO'],'released_by'=>$big,'released_at'=>$time],
            self::TABLES[1]=>$base+['person_id'=>$big,'acknowledged_at'=>['timestamp','YES']],
            self::TABLES[2]=>$base+['document_id'=>$big,'original_id'=>$big,'category'=>['varchar(32)','NO']]
        ];
        $keys=[
            self::TABLES[0]=>array_keys($base),
            self::TABLES[1]=>[...array_keys($base),'person_id'],
            self::TABLES[2]=>[...array_keys($base),'document_id']
        ];
        $expected=[
            self::TABLES[0]=>[['office_project_wbs_nodes',['project_id','wbs_node_id'],['project_id','id']]],
            self::TABLES[1]=>[[self::TABLES[0],array_keys($base),array_keys($base)],['office_inzet_people',['person_id'],['id']]],
            self::TABLES[2]=>[[self::TABLES[0],array_keys($base),array_keys($base)],['office_documents',['document_id'],['id']],['office_document_originals',['original_id'],['id']]]
        ];
        foreach($definitions as $table=>$columns){
            if(self::columns($db,$table)!==$columns)throw new RuntimeException('PACKAGE_SCHEMA_COLUMNS_'.$table);
            $p=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY SEQ_IN_INDEX");
            $p->execute([$table]);if($p->fetchAll(PDO::FETCH_COLUMN)!==$keys[$table])throw new RuntimeException('PACKAGE_SCHEMA_PRIMARY_'.$table);
            $q=$db->prepare("SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE,r.UPDATE_RULE
                FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
                WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION");
            $q->execute([$table]);$found=[];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                if(!in_array($row['DELETE_RULE'],['RESTRICT','NO ACTION'],true)||!in_array($row['UPDATE_RULE'],['RESTRICT','NO ACTION'],true))throw new RuntimeException('PACKAGE_SCHEMA_CASCADE_'.$table);
                $k=$row['CONSTRAINT_NAME'];$found[$k][0]=$row['REFERENCED_TABLE_NAME'];
                $found[$k][1][]=$row['COLUMN_NAME'];$found[$k][2][]=$row['REFERENCED_COLUMN_NAME'];
            }
            $actual=array_values($found);
            foreach($expected[$table] as $fk)if(!in_array($fk,$actual,true))throw new RuntimeException('PACKAGE_SCHEMA_FOREIGN_KEY_'.$table);
            if(count($actual)!==count($expected[$table]))throw new RuntimeException('PACKAGE_SCHEMA_EXTRA_FOREIGN_KEY_'.$table);
        }
        $q=$db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='chk_onsite_package_document_category' AND CONSTRAINT_TYPE='CHECK'");
        $q->execute([self::TABLES[2]]);if((int)$q->fetchColumn()!==1)throw new RuntimeException('PACKAGE_SCHEMA_CATEGORY_CHECK_MISSING');
    }

    /** Read-only classification, fail closed for partial/unregistered/checksum-mismatched schema. */
    public static function plan(PDO $db,string $root): array {
        self::prerequisites($db);$source=self::source($root);
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::ID]);$previous=$q->fetchColumn();
        if($previous!==false&&!hash_equals((string)$previous,$source['checksum']))throw new RuntimeException('PACKAGE_MIGRATION_CHECKSUM_CHANGED');
        $q=$db->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?)');
        $q->execute(self::TABLES);$existing=$q->fetchAll(PDO::FETCH_COLUMN);
        if($existing===[]&&$previous===false)return ['status'=>'PENDING','checksum'=>$source['checksum']];
        if(count($existing)!==3||$previous===false)throw new RuntimeException('PACKAGE_PARTIAL_OR_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
        self::verify($db);
        return ['status'=>'VERIFIED','checksum'=>$source['checksum']];
    }

    /** The caller MUST hold the migration lock and prove a private backup before invoking this method. */
    public static function install(PDO $db,string $root): void {
        if(self::plan($db,$root)['status']==='VERIFIED')return;
        $source=self::source($root);
        foreach($source['statements'] as $sql)$db->exec($sql);
        self::verify($db);
        $q=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
        $q->execute([self::ID,$source['checksum']]);
        if(self::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('PACKAGE_POST_INSTALL_UNVERIFIED');
    }
}
