<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use PDO;
use RuntimeException;

/** Reviewed additive schema. Called by the central installer, never by an HTTP request. */
final class OfficeMaintenanceSchema
{
    public const MIGRATION = 'building-maintenance-v1';
    public const COLUMNS = [
        'office_maintenance_dossiers' => ['building_id','revision','payload','created_by_operator_id','updated_by_operator_id','created_at','updated_at'],
        'office_maintenance_revisions' => ['building_id','revision','payload','action','actor_operator_id','created_at'],
        'office_maintenance_reports' => ['report_id','building_id','dossier_revision','scenario_id','snapshot','sha256','created_by_operator_id','created_at'],
    ];

    public static function statements(string $driver = 'mysql'): array
    {
        if (!in_array($driver, ['mysql','sqlite'], true)) throw new RuntimeException('Unsupported maintenance database.');
        $engine = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $id = $driver === 'mysql' ? 'BIGINT UNSIGNED' : 'INTEGER';
        $payload = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
        return [
            "CREATE TABLE IF NOT EXISTS office_maintenance_dossiers (
                building_id $id NOT NULL PRIMARY KEY,
                revision INTEGER NOT NULL,
                payload $payload NOT NULL,
                created_by_operator_id $id NOT NULL,
                updated_by_operator_id $id NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_maintenance_building FOREIGN KEY (building_id) REFERENCES office_buildings(id)
            )$engine",
            "CREATE TABLE IF NOT EXISTS office_maintenance_revisions (
                building_id $id NOT NULL,
                revision INTEGER NOT NULL,
                payload $payload NOT NULL,
                action VARCHAR(80) NOT NULL,
                actor_operator_id $id NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (building_id,revision),
                CONSTRAINT fk_maintenance_revision_building FOREIGN KEY (building_id) REFERENCES office_maintenance_dossiers(building_id)
            )$engine",
            "CREATE TABLE IF NOT EXISTS office_maintenance_reports (
                report_id VARCHAR(64) NOT NULL PRIMARY KEY,
                building_id $id NOT NULL,
                dossier_revision INTEGER NOT NULL,
                scenario_id VARCHAR(64) NOT NULL,
                snapshot $payload NOT NULL,
                sha256 CHAR(64) NOT NULL,
                created_by_operator_id $id NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_maintenance_report_building FOREIGN KEY (building_id) REFERENCES office_maintenance_dossiers(building_id)
            )$engine",
        ];
    }

    public static function ready(PDO $db): bool
    {
        try {
            foreach (self::COLUMNS as $table => $columns) $db->query('SELECT ' . implode(',', $columns) . ' FROM ' . $table . ' WHERE 1=0');
            return true;
        } catch (\PDOException) { return false; }
    }

    private static function columns(PDO $db, string $table): array
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return array_column($db->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        $q = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $q->execute([$table]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function migrate(PDO $db): void
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI_MIGRATION_REQUIRED');
        $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql' && !in_array($db->query('SELECT DATABASE()')->fetchColumn(), ['brebo_office_test','u213420663_office_test'], true)) {
            throw new RuntimeException('MAINTENANCE_TEST_DATABASE_REQUIRED');
        }
        if ($db->inTransaction()) throw new RuntimeException('MAINTENANCE_MIGRATION_TRANSACTION_ACTIVE');
        $sql = self::statements($driver);
        $checksum = hash('sha256', implode(";\n", $sql));
        if ($driver === 'mysql' && (int)$db->query("SELECT GET_LOCK('office_maintenance_schema',10)")->fetchColumn() !== 1) {
            throw new RuntimeException('MAINTENANCE_SCHEMA_LOCK_UNAVAILABLE');
        }
        try {
            $db->query('SELECT id FROM office_buildings WHERE 1=0');
            foreach (self::COLUMNS as $table => $columns) {
                $actual = self::columns($db, $table);
                if ($actual !== [] && $actual !== $columns) throw new RuntimeException('MAINTENANCE_SCHEMA_MISMATCH=' . $table);
            }
            $db->exec('CREATE TABLE IF NOT EXISTS office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL,applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)' . ($driver === 'mysql' ? ' ENGINE=InnoDB' : ''));
            $q = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
            $q->execute([self::MIGRATION]);
            $previous = $q->fetchColumn();
            if ($previous !== false && !hash_equals((string)$previous, $checksum)) throw new RuntimeException('MAINTENANCE_MIGRATION_CHECKSUM_CHANGED');
            foreach ($sql as $statement) $db->exec($statement);
            foreach (self::COLUMNS as $table => $columns) {
                if (self::columns($db, $table) !== $columns) throw new RuntimeException('MAINTENANCE_SCHEMA_UNVERIFIED=' . $table);
            }
            if ($previous === false) {
                $q = $db->prepare('INSERT INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
                $q->execute([self::MIGRATION, $checksum]);
            }
        } finally {
            if ($driver === 'mysql') $db->query("SELECT RELEASE_LOCK('office_maintenance_schema')");
        }
    }
}
