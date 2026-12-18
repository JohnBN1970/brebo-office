<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;

/** MariaDB, Office-test only. Never grants a permission. */
final class OfficeKnowledgeApprovalSchema
{
    private const NAME='knowledge_approval_identity_v2';
    private const OLD="(status='draft' AND approved_by IS NULL AND approved_at IS NULL)
        OR (status='approved' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND approved_by <> authored_by)
        OR status='withdrawn'";
    private const RULE="self_approved IN (0,1) AND (
        (status='draft' AND approved_by IS NULL AND approved_at IS NULL AND self_approved=0)
        OR (status='approved' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND
            ((approved_by <> authored_by AND self_approved=0)
            OR (approved_by=authored_by AND self_approved=1 AND scope_type='project')))
        OR status='withdrawn')";
    private static function normal(string $s):string
    {
        return strtolower((string)preg_replace('/[\s()\x60]+/','',$s));
    }
    public static function migrate(PDO $db,bool $apply=false):string
    {
        if($db->inTransaction() || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            || !in_array($db->query('SELECT DATABASE()')->fetchColumn(),
                ['brebo_office_test','calc_ai_knowledge_ci','u213420663_office_test'],true)){
            throw new RuntimeException('Unexpected knowledge database');
        }
        $checks=$db->query("SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='office_ai_knowledge_revisions'")->fetchAll(PDO::FETCH_KEY_PAIR);
        $column=$db->query("SELECT DATA_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_ai_knowledge_revisions' AND COLUMN_NAME='self_approved'")->fetch(PDO::FETCH_NUM);
        if($column || isset($checks[self::NAME])){
            if($column!==['tinyint','NO','0'] || self::normal($checks[self::NAME]??'')!==self::normal(self::RULE))
                throw new RuntimeException('Unexpected knowledge approval schema');
            return 'VERIFIED';
        }
        $old=array_keys(array_filter($checks,static fn($rule)=>self::normal($rule)===self::normal(self::OLD)));
        if(count($old)!==1 || !preg_match('/^CONSTRAINT_[0-9]+$/iD',$old[0]))
            throw new RuntimeException('Original approval check not recognized');
        if(!$apply)return 'PLANNED';
        $db->exec("ALTER TABLE office_ai_knowledge_revisions DROP CONSTRAINT ".$old[0].",
            ADD COLUMN self_approved TINYINT UNSIGNED NOT NULL DEFAULT 0,
            ADD CONSTRAINT ".self::NAME." CHECK (".self::RULE.")");
        return self::migrate($db);
    }
}
