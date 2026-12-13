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
        $path=dirname(__DIR__,2).'/schema/office_innovation_ideas.sql';
        $sql=file_get_contents($path);
        if (!is_string($sql) || strlen($sql)>20000) throw new \\RuntimeException('INNOVATION_SCHEMA_SOURCE_INVALID');
        $statements=array_values(array_filter(array_map('trim',explode(';',$sql))));
        if (count($statements)!==2) throw new \\RuntimeException('INNOVATION_SCHEMA_STATEMENT_COUNT');
        return $statements;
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
