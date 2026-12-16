<?php
declare(strict_types=1);

/** Additive native Office-test details only; no CRM dependencies or binary file storage. */
final class OfficeTwelveBuildDetailSchema
{
    public const ID='twelvebuild-details-20261216-v1';
    public const TABLE='office_twelvebuild_details';
    private const SQL="CREATE TABLE office_twelvebuild_details (
        external_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        source_last_updated VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        source_collection ENUM('recent','archive') NOT NULL,
        seen_generation BIGINT UNSIGNED NOT NULL,
        fetched_at DATETIME NOT NULL,
        payload_json MEDIUMTEXT NOT NULL,
        PRIMARY KEY (external_id),
        CONSTRAINT fk_twelvebuild_details_invitation FOREIGN KEY (external_id) REFERENCES office_twelvebuild_invitations(external_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    private static function rows(PDO $db,string $sql,array $args=[]): array
    {
        $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function requireTest(PDO $db): void
    {
        if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||$db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
            throw new RuntimeException('TWELVEBUILD_DETAILS_TEST_DB_REQUIRED');
        if((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND ENGINE='InnoDB' AND TABLE_NAME IN ('office_development_migrations','office_twelvebuild_invitations','office_twelvebuild_sync_state')")->fetchColumn()!==3)
            throw new RuntimeException('TWELVEBUILD_DETAILS_DEPENDENCIES_UNVERIFIED');
    }

    public static function verify(PDO $db): void
    {
        self::requireTest($db);
        $columns=self::rows($db,"SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,CHARACTER_SET_NAME,COLLATION_NAME
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION",[self::TABLE]);
        $expected=['external_id'=>'varchar(128)','source_last_updated'=>'varchar(20)','source_collection'=>"enum('recent','archive')",
            'seen_generation'=>'bigint unsigned','fetched_at'=>'datetime','payload_json'=>'mediumtext'];
        if(count($columns)!==count($expected))throw new RuntimeException('TWELVEBUILD_DETAILS_COLUMNS_MISMATCH');
        foreach($columns as $c){
            $type=preg_replace('/\bbigint\([0-9]+\)/','bigint',strtolower($c['COLUMN_TYPE']));
            if(($expected[$c['COLUMN_NAME']]??null)!==$type||$c['IS_NULLABLE']!=='NO')throw new RuntimeException('TWELVEBUILD_DETAILS_COLUMNS_MISMATCH');
            if(in_array($c['COLUMN_NAME'],['external_id','source_last_updated'],true)&&($c['CHARACTER_SET_NAME']!=='ascii'||$c['COLLATION_NAME']!=='ascii_bin'))
                throw new RuntimeException('TWELVEBUILD_DETAILS_IDENTITY_MISMATCH');
            if($c['COLUMN_NAME']==='payload_json'&&$c['CHARACTER_SET_NAME']!=='utf8mb4')throw new RuntimeException('TWELVEBUILD_DETAILS_ENCODING_MISMATCH');
            unset($expected[$c['COLUMN_NAME']]);
        }
        if($expected!==[]||(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_twelvebuild_details' AND ENGINE='InnoDB'")->fetchColumn()!==1)throw new RuntimeException('TWELVEBUILD_DETAILS_ENGINE_MISMATCH');
        $keys=self::rows($db,"SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME=? AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY INDEX_NAME,SEQ_IN_INDEX",[self::TABLE]);
        if($keys!==[['INDEX_NAME'=>'PRIMARY','COLUMN_NAME'=>'external_id']])throw new RuntimeException('TWELVEBUILD_DETAILS_KEYS_MISMATCH');
        $fk=self::rows($db,"SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_SCHEMA=DATABASE()",[self::TABLE]);
        if($fk!==[['COLUMN_NAME'=>'external_id','REFERENCED_TABLE_NAME'=>'office_twelvebuild_invitations','REFERENCED_COLUMN_NAME'=>'external_id']])
            throw new RuntimeException('TWELVEBUILD_DETAILS_FOREIGN_KEY_MISMATCH');
    }

    public static function plan(PDO $db): array
    {
        self::requireTest($db);
        $checksum=hash('sha256',self::SQL);
        $ledger=self::rows($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID]);
        $tables=self::rows($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[self::TABLE]);
        if($ledger===[]&&$tables===[])return ['status'=>'PENDING','checksum'=>$checksum];
        if(count($ledger)!==1||count($tables)!==1||!hash_equals($checksum,(string)$ledger[0]['checksum']))
            throw new RuntimeException('TWELVEBUILD_DETAILS_PARTIAL_OR_UNREGISTERED_SCHEMA');
        self::verify($db);
        return ['status'=>'VERIFIED','checksum'=>$checksum];
    }

    /** Caller owns a private verified backup and the existing privileged migration lock. */
    public static function install(PDO $db): void
    {
        if(self::plan($db)['status']==='VERIFIED')return;
        $db->exec(self::SQL);
        self::verify($db);
        $q=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
        $q->execute([self::ID,hash('sha256',self::SQL)]);
        if(self::plan($db)['status']!=='VERIFIED')throw new RuntimeException('TWELVEBUILD_DETAILS_INSTALL_UNVERIFIED');
    }
}
