<?php
declare(strict_types=1);

/** Additive registered migration; invoked only by the reviewed privileged test installer. */
final class OfficeTwelveBuildSyncSchema
{
    public const ID='twelvebuild-sync-20261216-v1';
    public const SOURCE='schema/20261216_twelvebuild_sync.sql';
    public const BLOB='b45033b718c889674fd5fc76f3c5df98f19a40db';
    public const TABLES=['office_twelvebuild_sync_state','office_twelvebuild_invitations'];

    public static function source(string $root): array
    {
        $path=$root.'/'.self::SOURCE;
        if(!is_file($path)||is_link($path)||realpath($path)!==$path) throw new RuntimeException('TWELVEBUILD_SOURCE_UNSAFE');
        $sql=file_get_contents($path);
        if(!is_string($sql)||!hash_equals(self::BLOB,sha1('blob '.strlen($sql)."\0".$sql))) throw new RuntimeException('TWELVEBUILD_SOURCE_CHANGED');
        $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
        if(count($statements)!==3) throw new RuntimeException('TWELVEBUILD_STATEMENT_COUNT');
        foreach(self::TABLES as $i=>$table) {
            if(!str_starts_with($statements[$i],'CREATE TABLE '.$table.' (')
                ||!str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) throw new RuntimeException('TWELVEBUILD_DDL_SCOPE');
        }
        if($statements[2]!=='INSERT INTO office_twelvebuild_sync_state (id, generation, last_success_at, recent_count, archive_count) VALUES (1, 0, NULL, 0, 0)') throw new RuntimeException('TWELVEBUILD_SEED_SCOPE');
        return ['checksum'=>hash('sha256',$sql),'statements'=>$statements];
    }

    private static function query(PDO $db,string $sql,array $args=[]): PDOStatement
    {
        $q=$db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    private static function requireTestDb(PDO $db): void
    {
        if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||$db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') throw new RuntimeException('TWELVEBUILD_TEST_DB_REQUIRED');
        $ledger=self::query($db,"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_development_migrations'")->fetchColumn();
        if($ledger!=='InnoDB') throw new RuntimeException('TWELVEBUILD_LEDGER_REQUIRED');
    }

    private static function columns(PDO $db,string $table): array
    {
        $q=self::query($db,'SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,c.CHARACTER_SET_NAME,c.COLLATION_NAME,t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? ORDER BY c.ORDINAL_POSITION',[$table]);
        $out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            if($row['ENGINE']!=='InnoDB') throw new RuntimeException('TWELVEBUILD_ENGINE_MISMATCH');
            $type=preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE']));
            $out[$row['COLUMN_NAME']]=[$type,$row['IS_NULLABLE']];
            if(in_array($row['COLUMN_NAME'],['external_id','source_last_updated'],true)
                &&($row['CHARACTER_SET_NAME']!=='ascii'||$row['COLLATION_NAME']!=='ascii_bin')) throw new RuntimeException('TWELVEBUILD_IDENTITY_COLLATION_MISMATCH');
        }
        return $out;
    }

    private static function primary(PDO $db,string $table): array
    {
        return self::query($db,"SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY SEQ_IN_INDEX",[$table])->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function verify(PDO $db): void
    {
        self::requireTestDb($db);
        $int=['int unsigned','NO']; $big=['bigint unsigned','NO']; $dt=['datetime','NO'];
        $expected=[
            self::TABLES[0]=>['id'=>['tinyint unsigned','NO'],'generation'=>$big,'last_success_at'=>['datetime','YES'],'recent_count'=>$int,'archive_count'=>$int],
            self::TABLES[1]=>['external_id'=>['varchar(128)','NO'],'collection'=>["enum('recent','archive')",'NO'],
                'source_status'=>['varchar(100)','NO'],'source_last_updated'=>['varchar(20)','NO'],'project_name'=>['varchar(255)','NO'],
                'contractor_name'=>['varchar(255)','YES'],'contractor_coc'=>['varchar(64)','YES'],'first_seen_at'=>$dt,'last_seen_at'=>$dt,'seen_generation'=>$big],
        ];
        foreach($expected as $table=>$columns) if(self::columns($db,$table)!==$columns) throw new RuntimeException('TWELVEBUILD_COLUMN_MISMATCH');
        if(self::primary($db,self::TABLES[0])!==['id']||self::primary($db,self::TABLES[1])!==['external_id']) throw new RuntimeException('TWELVEBUILD_PRIMARY_MISMATCH');
        $index=self::query($db,"SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME=? AND INDEX_NAME='ix_twelvebuild_collection_generation' AND NON_UNIQUE=1 AND SUB_PART IS NULL ORDER BY SEQ_IN_INDEX",[self::TABLES[1]])->fetchAll(PDO::FETCH_COLUMN);
        if($index!==['collection','seen_generation']) throw new RuntimeException('TWELVEBUILD_INDEX_MISMATCH');
        $ids=$db->query('SELECT id FROM office_twelvebuild_sync_state ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        if(count($ids)!==1||(int)$ids[0]!==1) throw new RuntimeException('TWELVEBUILD_STATE_ROW_MISMATCH');
    }

    public static function plan(PDO $db,string $root): array
    {
        self::requireTestDb($db);
        $source=self::source($root);
        $previous=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID])->fetchColumn();
        if($previous!==false&&!hash_equals((string)$previous,$source['checksum'])) throw new RuntimeException('TWELVEBUILD_MIGRATION_CHECKSUM_CHANGED');
        $tables=self::query($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?)',self::TABLES)->fetchAll(PDO::FETCH_COLUMN);
        if($tables===[]&&$previous===false) return ['status'=>'PENDING','checksum'=>$source['checksum']];
        if(count($tables)!==2||$previous===false) throw new RuntimeException('TWELVEBUILD_PARTIAL_OR_UNREGISTERED_SCHEMA');
        self::verify($db);
        return ['status'=>'VERIFIED','checksum'=>$source['checksum']];
    }

    /** Caller owns the private backup and migration lock. No destructive repair. */
    public static function install(PDO $db,string $root): void
    {
        if(self::plan($db,$root)['status']==='VERIFIED') return;
        $source=self::source($root);
        foreach($source['statements'] as $sql) $db->exec($sql);
        self::verify($db);
        self::query($db,'INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)',[self::ID,$source['checksum']]);
        if(self::plan($db,$root)['status']!=='VERIFIED') throw new RuntimeException('TWELVEBUILD_POST_INSTALL_UNVERIFIED');
    }
}
