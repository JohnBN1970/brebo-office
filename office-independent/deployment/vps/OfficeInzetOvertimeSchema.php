<?php
declare(strict_types=1);

/** Canonical additive migration. Only the explicit Office-test operator path installs it. */
final class OfficeInzetOvertimeSchema
{
    public const ID='inzet-overtime-20261215-v1';
    public const SOURCE='schema/office-inzet-overtime.sql';
    public const BLOB='6dd543e77f56b478a7298e3ecaf8be85d6a26458';
    public const TABLES=['office_inzet_overtime_grants','office_inzet_overtime_audit'];

    public static function source(string $root): array {
        $path=$root.'/'.self::SOURCE;
        if(!is_file($path)||is_link($path)||realpath($path)!==$path)throw new RuntimeException('OVERTIME_SOURCE_UNSAFE');
        $sql=file_get_contents($path);
        if(!is_string($sql)||!hash_equals(self::BLOB,sha1('blob '.strlen($sql)."\0".$sql)))throw new RuntimeException('OVERTIME_REVIEWED_SOURCE_CHANGED');
        $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
        if(count($statements)!==2)throw new RuntimeException('OVERTIME_STATEMENT_COUNT');
        foreach(self::TABLES as $i=>$table)if(!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$table.' (')
            ||!str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'))throw new RuntimeException('OVERTIME_DDL_SCOPE');
        return ['checksum'=>hash('sha256',$sql),'statements'=>$statements];
    }

    private static function query(PDO $db,string $sql,array $args=[]): PDOStatement {
        $q=$db->prepare($sql);$q->execute($args);return $q;
    }

    private static function columns(PDO $db,string $table): array {
        $q=self::query($db,'SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,t.ENGINE FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? ORDER BY c.ORDINAL_POSITION',[$table]);
        $out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            if($row['ENGINE']!=='InnoDB')throw new RuntimeException('OVERTIME_ENGINE_MISMATCH');
            $out[$row['COLUMN_NAME']]=[preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE'])),$row['IS_NULLABLE']];
        }
        return $out;
    }

    private static function uniqueKey(PDO $db,string $table,string $name,array $columns): bool {
        return self::query($db,'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY SEQ_IN_INDEX',[$table,$name])->fetchAll(PDO::FETCH_COLUMN)===$columns;
    }

    private static function prerequisites(PDO $db): void {
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('OVERTIME_MYSQL_REQUIRED');
        foreach([
            'office_projects'=>['id'],
            'office_inzet_people'=>['id','active'],
            'office_inzet_project_team'=>['project_id','person_id'],
            'office_project_memberships'=>['project_id','operator_id','permission'],
            'office_operator_accounts'=>['id','active'],
            'office_development_migrations'=>['migration_id','checksum']
        ] as $table=>$names)if(array_diff($names,array_keys(self::columns($db,$table)))!==[])throw new RuntimeException('OVERTIME_PARENT_SCHEMA_MISMATCH');
    }

    public static function verify(PDO $db): void {
        $big=['bigint unsigned','NO'];$int=['int unsigned','NO'];$date=['date','NO'];$time=['time','NO'];
        $scope=['varchar(16)','NO'];$reason=['varchar(500)','NO'];$actor=['varchar(200)','NO'];
        $expected=[
            self::TABLES[0]=>['project_id'=>$big,'work_date'=>$date,'person_id'=>$big,'end_time'=>$time,'scope'=>$scope,'reason'=>$reason,'actor'=>$actor,'revision'=>$int,'revoked_at'=>['datetime','YES']],
            self::TABLES[1]=>['id'=>$big,'project_id'=>$big,'work_date'=>$date,'person_id'=>$big,'action'=>$scope,'end_time'=>$time,'scope'=>$scope,'actor'=>$actor,'reason'=>$reason,'revision'=>$int,'created_at'=>['timestamp','NO']]
        ];
        foreach($expected as $table=>$columns)if(self::columns($db,$table)!==$columns)throw new RuntimeException('OVERTIME_SCHEMA_COLUMNS_MISMATCH');
        if(!self::uniqueKey($db,self::TABLES[0],'PRIMARY',['project_id','work_date','person_id','scope'])
            ||!self::uniqueKey($db,self::TABLES[1],'PRIMARY',['id'])
            ||!self::uniqueKey($db,self::TABLES[1],'uq_overtime_audit_revision',['project_id','work_date','person_id','scope','revision']))
            throw new RuntimeException('OVERTIME_SCHEMA_KEY_MISMATCH');
        $extra=self::query($db,'SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[self::TABLES[1],'id'])->fetchColumn();
        if($extra!=='auto_increment')throw new RuntimeException('OVERTIME_AUDIT_ID_MISMATCH');
    }

    public static function plan(PDO $db,string $root): array {
        self::prerequisites($db);
        $source=self::source($root);
        $previous=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID])->fetchColumn();
        if($previous!==false&&!hash_equals((string)$previous,$source['checksum']))throw new RuntimeException('OVERTIME_MIGRATION_CHECKSUM_CHANGED');
        $existing=self::query($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?)',self::TABLES)->fetchAll(PDO::FETCH_COLUMN);
        if($existing===[]&&$previous===false)return ['status'=>'PENDING','checksum'=>$source['checksum']];
        if(count($existing)!==2||$previous===false)throw new RuntimeException('OVERTIME_PARTIAL_OR_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
        self::verify($db);
        return ['status'=>'VERIFIED','checksum'=>$source['checksum']];
    }

    /** Caller owns the existing migration lock, test DB verification and private backup. */
    public static function install(PDO $db,string $root): void {
        if(self::plan($db,$root)['status']==='VERIFIED')return;
        $source=self::source($root);
        foreach($source['statements'] as $sql)$db->exec($sql);
        self::verify($db);
        self::query($db,'INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)',[self::ID,$source['checksum']]);
        if(self::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('OVERTIME_POST_INSTALL_UNVERIFIED');
    }
}
