<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use PDO;
use RuntimeException;
require_once __DIR__.'/OfficeManualHoursSchema.php';
require_once __DIR__.'/OfficeManualHoursDecisionSchema.php';

/** Additive test-only installer. Caller owns the approved deployment lock and backup. */
final class OfficeManualHoursMigration
{
    public const ID='inzet-manual-hours-v1';
    private const TABLES=[
        'office_inzet_manual_hours'=>['id','project_id','person_id','work_date','started_at_utc','ended_at_utc','pause_minutes','net_seconds','reason','status','created_by','created_at','reviewed_by','reviewed_at','review_reason','revision'],
        'office_inzet_manual_hours_history'=>['id','registration_id','registration_revision','action','operator_id','change_reason','previous_state','changed_at'],
        'office_inzet_manual_hours_decisions'=>['id','registration_id','registration_revision','decision','reviewer_id','decision_reason','regular_seconds','overtime_seconds','evidence_json','evidence_sha256','decided_at']
    ];
    private static function query(PDO $db,string $sql,array $args=[]): \PDOStatement
    {
        $q=$db->prepare($sql);$q->execute($args);return $q;
    }
    private static function statements(): array
    {
        $statements=array_merge(OfficeManualHoursSchema::statements(),OfficeManualHoursDecisionSchema::statements());
        if (count($statements)!==count(self::TABLES)) throw new RuntimeException('MANUAL_DDL_COUNT');
        foreach (array_keys(self::TABLES) as $i=>$table) if (!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$table.' (')
            || !str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) throw new RuntimeException('MANUAL_DDL_SCOPE');
        return $statements;
    }
    private static function assertTestDatabase(PDO $db): void
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            || !in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test','office_inzet_manual_ci'],true)
            || $db->inTransaction()) throw new RuntimeException('MANUAL_SCHEMA_REQUIRES_ISOLATED_TEST_DATABASE');
        foreach (['office_inzet_people','office_inzet_approved_hours','office_inzet_actual_labour_costs','office_inzet_actual_labour_rates','office_development_migrations'] as $table) {
            if (self::query($db,'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table])->fetchColumn()!=='InnoDB') throw new RuntimeException('MANUAL_PARENT_SCHEMA_MISSING');
        }
        $personId=self::query($db,"SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_inzet_people' AND COLUMN_NAME='id'")->fetchColumn();
        if (!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',strtolower((string)$personId))) throw new RuntimeException('MANUAL_PERSON_PARENT_SCHEMA_MISMATCH');
    }
    private static function uniqueKey(PDO $db,string $table,string $index,array $columns): void
    {
        $found=self::query($db,'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY SEQ_IN_INDEX',[$table,$index])->fetchAll(PDO::FETCH_COLUMN);
        if ($found!==$columns) throw new RuntimeException('MANUAL_SCHEMA_UNIQUE_KEY_MISMATCH');
    }
    private static function verifyStructure(PDO $db): void
    {
        foreach (self::TABLES as $table=>$columns) {
            if (self::query($db,'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table])->fetchColumn()!=='InnoDB'
                || self::query($db,'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION',[$table])->fetchAll(PDO::FETCH_COLUMN)!==$columns) throw new RuntimeException('MANUAL_SCHEMA_COLUMN_MISMATCH');
            self::uniqueKey($db,$table,'PRIMARY',['id']);
            if (self::query($db,"SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='id'",[$table])->fetchColumn()!=='auto_increment') throw new RuntimeException('MANUAL_SCHEMA_ID_MISMATCH');
        }
        self::uniqueKey($db,'office_inzet_manual_hours_history','uq_manual_history_revision',['registration_id','registration_revision']);
        self::uniqueKey($db,'office_inzet_manual_hours_decisions','uq_manual_hours_decision',['registration_id','registration_revision']);
        foreach ([
            ['office_inzet_manual_hours','person_id','office_inzet_people'],
            ['office_inzet_manual_hours_history','registration_id','office_inzet_manual_hours'],
            ['office_inzet_manual_hours_decisions','registration_id','office_inzet_manual_hours']
        ] as [$table,$column,$parent]) {
            if ((int)self::query($db,'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? AND REFERENCED_TABLE_NAME=? AND REFERENCED_COLUMN_NAME=? AND REFERENCED_TABLE_SCHEMA=DATABASE()',[$table,$column,$parent,'id'])->fetchColumn()!==1) throw new RuntimeException('MANUAL_SCHEMA_FK_MISMATCH');
        }
        $types=[
            ['office_inzet_manual_hours','status',"enum('pending','approved','rejected','cancelled')"],
            ['office_inzet_manual_hours_decisions','decision',"enum('approved','rejected')"],
            ['office_inzet_manual_hours_history','action',"enum('edit','cancel')"]
        ];
        foreach ($types as [$table,$column,$type]) {
            if (self::query($db,'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$column])->fetchColumn()!==$type) throw new RuntimeException('MANUAL_SCHEMA_ENUM_MISMATCH');
        }
    }
    public static function plan(PDO $db): string
    {
        self::assertTestDatabase($db);
        $statements=self::statements();
        $checksum=hash('sha256',implode(";\n",$statements));
        $previous=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID])->fetchColumn();
        $tables=self::query($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?)',array_keys(self::TABLES))->fetchAll(PDO::FETCH_COLUMN);
        if ($tables===[]&&$previous===false) return 'PENDING';
        if (count($tables)!==count(self::TABLES) || $previous===false || !hash_equals((string)$previous,$checksum)) throw new RuntimeException('MANUAL_PARTIAL_OR_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
        self::verifyStructure($db);
        return 'VERIFIED';
    }
    public static function install(PDO $db): void
    {
        if (self::plan($db)==='VERIFIED') return;
        $statements=self::statements();
        foreach ($statements as $sql) $db->exec($sql);
        self::verifyStructure($db);
        self::query($db,'INSERT INTO office_development_migrations (migration_id,checksum) VALUES (?,?)',[self::ID,hash('sha256',implode(";\n",$statements))]);
        if (self::plan($db)!=='VERIFIED') throw new RuntimeException('MANUAL_SCHEMA_UNVERIFIED');
    }
}
