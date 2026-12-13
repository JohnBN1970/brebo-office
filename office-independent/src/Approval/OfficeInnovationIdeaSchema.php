<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

use PDO;
use Throwable;

/** Additive Office-owned schema. Installation is restricted to the approved migration path. */
final class OfficeInnovationIdeaSchema
{
    public const MIGRATION='innovation-ideas-v1';
    public const COLUMNS=[
        'office_innovation_ideas'=>[
            'id','idea_uuid','created_by_operator_id','category','title','problem','proposal',
            'expected_benefit','status','priority','assessment','decision_reason','revision','created_at','updated_at'
        ],
        'office_innovation_idea_events'=>[
            'id','event_uuid','idea_id','revision','action','from_status','to_status','assessment','reason',
            'priority','operator_id','created_at'
        ],
    ];

    public static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_innovation_ideas (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                idea_uuid CHAR(32) NOT NULL,
                created_by_operator_id BIGINT UNSIGNED NOT NULL,
                category VARCHAR(32) NOT NULL,
                title VARCHAR(160) NOT NULL,
                problem MEDIUMTEXT NOT NULL,
                proposal MEDIUMTEXT NOT NULL,
                expected_benefit TEXT NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'new',
                priority VARCHAR(16) NOT NULL DEFAULT 'normal',
                assessment MEDIUMTEXT NOT NULL,
                decision_reason TEXT NOT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_innovation_idea_uuid (idea_uuid),
                KEY idx_innovation_actor_created (created_by_operator_id,created_at),
                KEY idx_innovation_status_created (status,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS office_innovation_idea_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_uuid CHAR(32) NOT NULL,
                idea_id BIGINT UNSIGNED NOT NULL,
                revision INT UNSIGNED NOT NULL,
                action VARCHAR(24) NOT NULL,
                from_status VARCHAR(24) NOT NULL DEFAULT '',
                to_status VARCHAR(24) NOT NULL,
                assessment MEDIUMTEXT NOT NULL,
                reason TEXT NOT NULL,
                priority VARCHAR(16) NOT NULL,
                operator_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_innovation_event_uuid (event_uuid),
                UNIQUE KEY uq_innovation_idea_revision (idea_id,revision),
                KEY idx_innovation_idea_events (idea_id,created_at),
                CONSTRAINT fk_innovation_idea_event FOREIGN KEY (idea_id)
                    REFERENCES office_innovation_ideas(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }

    public static function ready(PDO $db): bool
    {
        try {
            foreach (self::COLUMNS as $table=>$expected) {
                $q=$db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
                $q->execute([$table]);
                if ($q->fetchAll(PDO::FETCH_COLUMN)!==$expected) return false;
                $engine=$db->prepare("SELECT ENGINE FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
                $engine->execute([$table]);
                if ($engine->fetchColumn()!=='InnoDB') return false;
            }
            $unique=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_innovation_ideas'
                  AND INDEX_NAME='uq_innovation_idea_uuid' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
            if ($unique!==['idea_uuid']) return false;
            $history=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_innovation_idea_events'
                  AND INDEX_NAME='uq_innovation_idea_revision' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
            if ($history!==['idea_id','revision']) return false;
            $eventUnique=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_innovation_idea_events'
                  AND INDEX_NAME='uq_innovation_event_uuid' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
            if ($eventUnique!==['event_uuid']) return false;
            $fk=$db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_innovation_idea_events'
                  AND COLUMN_NAME='idea_id' AND REFERENCED_TABLE_NAME='office_innovation_ideas'
                  AND REFERENCED_COLUMN_NAME='id'")->fetchColumn();
            return (int)$fk===1;
        } catch (Throwable) {
            return false;
        }
    }
}
