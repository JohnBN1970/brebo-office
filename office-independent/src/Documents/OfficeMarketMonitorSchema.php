<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;

final class OfficeMarketMonitorSchema
{
    private const TABLES = [
        'office_market_imports' => ['id','source_code','actor_id','retrieved_at','status','response_sha256','item_count','invalid_count','error_message'],
        'office_market_publications' => ['id','import_id','publisher','url','url_sha256','title','published_at','source_changed_at','content_sha256'],
    ];

    public static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_market_imports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                source_code VARCHAR(40) NOT NULL, actor_id VARCHAR(40) NOT NULL,
                retrieved_at DATETIME NOT NULL, status VARCHAR(16) NOT NULL,
                response_sha256 CHAR(64) CHARACTER SET ascii NULL,
                item_count INT UNSIGNED NOT NULL, invalid_count INT UNSIGNED NOT NULL,
                error_message VARCHAR(100) NULL, KEY market_source_latest (source_code,id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS office_market_publications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                import_id BIGINT UNSIGNED NOT NULL, publisher VARCHAR(40) NOT NULL,
                url VARCHAR(2048) NOT NULL, url_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
                title VARCHAR(1000) NOT NULL, published_at DATETIME NOT NULL, source_changed_at DATETIME NULL,
                content_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
                UNIQUE KEY market_content (content_sha256),
                KEY market_url_revisions (publisher,url_sha256,id), KEY market_week (published_at,id),
                CONSTRAINT market_import_evidence FOREIGN KEY (import_id) REFERENCES office_market_imports (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }

    private static function checksum(): string { return hash('sha256', implode(';', self::statements())); }

    private static function present(PDO $db): array
    {
        return $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('office_market_imports','office_market_publications') ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function ledger(PDO $db): mixed
    {
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([OfficeMarketMonitor::MIGRATION]); return $q->fetchColumn();
    }

    private static function verify(PDO $db): bool
    {
        if (self::present($db) !== array_keys(self::TABLES)) return false;
        $q=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        foreach (self::TABLES as $table=>$columns) {
            $q->execute([$table]); if ($q->fetchAll(PDO::FETCH_COLUMN)!==$columns) return false;
        }
        $keys=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_market_publications' AND INDEX_NAME='market_content' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        $fk=$db->query("SELECT REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_market_publications' AND COLUMN_NAME='import_id' AND REFERENCED_COLUMN_NAME='id'")->fetchAll(PDO::FETCH_COLUMN);
        $engine=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('office_market_imports','office_market_publications') AND ENGINE='InnoDB'")->fetchColumn();
        return $keys===['content_sha256'] && $fk===['office_market_imports'] && (int)$engine===2;
    }

    public static function registered(PDO $db): bool
    {
        return hash_equals(self::checksum(), (string)self::ledger($db)) && self::verify($db);
    }

    /** Called only by isolated shared-test installer or an explicit native-test migration plan. */
    public static function migrate(PDO $db, bool $apply): string
    {
        if (PHP_SAPI!=='cli' || $db->inTransaction() || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            || !in_array($db->query('SELECT DATABASE()')->fetchColumn(), ['brebo_office_test','u213420663_office_test'], true)) {
            throw new RuntimeException('MARKET_MIGRATION_TEST_ONLY');
        }
        if ((int)$db->query("SELECT GET_LOCK('office_market_monitor_schema',0)")->fetchColumn()!==1) {
            throw new RuntimeException('MARKET_MIGRATION_BUSY');
        }
        try {
            $previous=self::ledger($db); $present=self::present($db);
            if ($previous!==false) {
                if (!self::registered($db)) throw new RuntimeException('MARKET_SCHEMA_MISMATCH');
                return 'VERIFIED';
            }
            if ($present!==[]) throw new RuntimeException('MARKET_UNREGISTERED_OR_PARTIAL_SCHEMA');
            if (!$apply) return 'PENDING';
            foreach (self::statements() as $sql) $db->exec($sql);
            if (!self::verify($db)) throw new RuntimeException('MARKET_SCHEMA_UNVERIFIED');
            $db->prepare('INSERT INTO office_development_migrations (migration_id,checksum) VALUES (?,?)')
                ->execute([OfficeMarketMonitor::MIGRATION,self::checksum()]);
            return 'VERIFIED';
        } finally { $db->query("SELECT RELEASE_LOCK('office_market_monitor_schema')"); }
    }
}
