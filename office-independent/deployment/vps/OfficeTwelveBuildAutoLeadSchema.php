<?php
declare(strict_types=1);

/** Additive native Office-test association only. Never change the existing staging schema. */
final class OfficeTwelveBuildAutoLeadSchema
{
    public const ID='twelvebuild-auto-lead-links-20261216-v1';
    public const TABLE='office_twelvebuild_auto_lead_links';
    private const SQL="CREATE TABLE office_twelvebuild_auto_lead_links (
        external_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        lead_id BIGINT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (external_id),
        UNIQUE KEY uq_twelvebuild_auto_lead (lead_id),
        CONSTRAINT fk_twelvebuild_auto_invitation FOREIGN KEY (external_id) REFERENCES office_twelvebuild_invitations(external_id),
        CONSTRAINT fk_twelvebuild_auto_lead FOREIGN KEY (lead_id) REFERENCES office_crm_leads(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    private static function requireTest(PDO $db): void
    {
        if (PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||$db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
            throw new RuntimeException('TWELVEBUILD_AUTO_TEST_DB_REQUIRED');
        $q=$db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND ENGINE='InnoDB' AND TABLE_NAME IN ('office_development_migrations','office_twelvebuild_invitations',
            'office_twelvebuild_sync_state','office_crm_leads','office_crm_lead_sources','office_crm_lead_events',
            'office_intake_requests','office_intake_lead_links','office_crm_relations')");
        $q->execute();
        if((int)$q->fetchColumn()!==9)throw new RuntimeException('TWELVEBUILD_AUTO_DEPENDENCIES_UNVERIFIED');
    }

    private static function rows(PDO $db,string $sql,array $args=[]): array
    {
        $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function verify(PDO $db): void
    {
        self::requireTest($db);
        $columns=self::rows($db,"SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,c.CHARACTER_SET_NAME,c.COLLATION_NAME,t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? ORDER BY c.ORDINAL_POSITION",[self::TABLE]);
        if(count($columns)!==3)throw new RuntimeException('TWELVEBUILD_AUTO_COLUMNS_MISMATCH');
        $expected=['external_id'=>'varchar(128)','lead_id'=>'bigint unsigned','created_at'=>'datetime'];
        foreach($columns as $c){
            $type=preg_replace('/\bbigint\([0-9]+\)/','bigint',strtolower($c['COLUMN_TYPE']));
            if(($expected[$c['COLUMN_NAME']]??null)!==$type||$c['IS_NULLABLE']!=='NO'||$c['ENGINE']!=='InnoDB')
                throw new RuntimeException('TWELVEBUILD_AUTO_COLUMNS_MISMATCH');
            if($c['COLUMN_NAME']==='external_id'&&($c['CHARACTER_SET_NAME']!=='ascii'||$c['COLLATION_NAME']!=='ascii_bin'))
                throw new RuntimeException('TWELVEBUILD_AUTO_IDENTITY_MISMATCH');
            unset($expected[$c['COLUMN_NAME']]);
        }
        if($expected!==[])throw new RuntimeException('TWELVEBUILD_AUTO_COLUMNS_MISMATCH');
        $keys=self::rows($db,"SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME=? AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY INDEX_NAME,SEQ_IN_INDEX",[self::TABLE]);
        if($keys!==[['INDEX_NAME'=>'PRIMARY','COLUMN_NAME'=>'external_id'],['INDEX_NAME'=>'uq_twelvebuild_auto_lead','COLUMN_NAME'=>'lead_id']])
            throw new RuntimeException('TWELVEBUILD_AUTO_KEYS_MISMATCH');
        $foreign=self::rows($db,"SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?
            AND REFERENCED_TABLE_SCHEMA=DATABASE() ORDER BY COLUMN_NAME",[self::TABLE]);
        if($foreign!==[
            ['COLUMN_NAME'=>'external_id','REFERENCED_TABLE_NAME'=>'office_twelvebuild_invitations','REFERENCED_COLUMN_NAME'=>'external_id'],
            ['COLUMN_NAME'=>'lead_id','REFERENCED_TABLE_NAME'=>'office_crm_leads','REFERENCED_COLUMN_NAME'=>'id'],
        ])throw new RuntimeException('TWELVEBUILD_AUTO_FOREIGN_KEYS_MISMATCH');
    }

    public static function plan(PDO $db): array
    {
        self::requireTest($db);
        $checksum=hash('sha256',self::SQL);
        $ledger=self::rows($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID]);
        $tables=self::rows($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[self::TABLE]);
        if($ledger===[]&&$tables===[])return ['status'=>'PENDING','checksum'=>$checksum];
        if(count($ledger)!==1||count($tables)!==1||!hash_equals($checksum,(string)$ledger[0]['checksum']))
            throw new RuntimeException('TWELVEBUILD_AUTO_PARTIAL_OR_UNREGISTERED_SCHEMA');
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
        if(self::plan($db)['status']!=='VERIFIED')throw new RuntimeException('TWELVEBUILD_AUTO_INSTALL_UNVERIFIED');
    }
}
