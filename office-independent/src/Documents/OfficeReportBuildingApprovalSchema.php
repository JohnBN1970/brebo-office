<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;

/** Registered extension of the existing approval table. No new approval store.
 * MariaDB only, explicit Office-test database boundary, CLI-only. */
final class OfficeReportBuildingApprovalSchema
{
    public const ID='report-building-context-20261212-v1';
    private const NAME='office_report_approval_context_v2';
    private const OLD="context_typein('deal','project')";
    private const NEW="context_typein('deal','project','building')";
    private const COLUMNS=['context_type','context_id','report_id','revision','status','snapshot_hash',
        'submitted_by','submitted_at','reviewed_by','reviewed_at','review_comment'];

    private static function normalize(string $clause):string
    {
        return str_replace([" ","\n","\t","\r",chr(96),'(',')'], '',strtolower($clause));
    }

    private static function contextConstraint(PDO $db):array
    {
        $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_report_approvals' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        if($columns!==self::COLUMNS)throw new RuntimeException('REPORT_APPROVAL_SCHEMA_PREREQUISITE');
        $pk=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_report_approvals' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        if($pk!==array_slice(self::COLUMNS,0,4))throw new RuntimeException('REPORT_APPROVAL_PRIMARY_KEY_MISMATCH');
        $rows=$db->query("SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='office_report_approvals'")->fetchAll(PDO::FETCH_ASSOC);
        $matches=[];$old=self::normalize(self::OLD);$new=self::normalize(self::NEW);
        foreach($rows as $row){
            $clause=self::normalize($row['CHECK_CLAUSE']);
            if(!str_contains($clause,'context_type'))continue;
            if(!in_array($clause,[$old,$new],true)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$row['CONSTRAINT_NAME']))
                throw new RuntimeException('REPORT_APPROVAL_CONTEXT_CONSTRAINT_UNKNOWN');
            $matches[]=['name'=>$row['CONSTRAINT_NAME'],'extended'=>$clause===$new];
        }
        if(count($matches)!==1)throw new RuntimeException('REPORT_APPROVAL_CONTEXT_CONSTRAINT_MISMATCH');
        return $matches[0];
    }

    public static function ready(PDO $db):bool
    {
        $context=self::contextConstraint($db);
        if(!$context['extended']||$context['name']!==self::NAME)return false;
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::ID]);$checksum=$q->fetchColumn();
        return is_string($checksum)&&hash_equals(self::checksum(),$checksum);
    }

    private static function checksum():string{return hash('sha256',self::ID.'|'.self::OLD.'|'.self::NEW.'|'.self::NAME);}

    public static function migrate(PDO $db):void
    {
        if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))
            throw new RuntimeException('REPORT_APPROVAL_MIGRATION_TEST_DATABASE_REQUIRED');
        if((int)$db->query("SELECT GET_LOCK('office_report_building_approval_schema',10)")->fetchColumn()!==1)
            throw new RuntimeException('REPORT_APPROVAL_MIGRATION_LOCK_UNAVAILABLE');
        try{
            $db->query('SELECT migration_id,checksum FROM office_development_migrations LIMIT 0');
            $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
            $q->execute([self::ID]);$previous=$q->fetchColumn();
            if($previous!==false&&!hash_equals(self::checksum(),(string)$previous))throw new RuntimeException('REPORT_APPROVAL_MIGRATION_CHECKSUM_CHANGED');
            $context=self::contextConstraint($db);
            if(!$context['extended']){
                if($previous!==false)throw new RuntimeException('REPORT_APPROVAL_MIGRATION_SCHEMA_DRIFT');
                $db->exec("ALTER TABLE office_report_approvals DROP CONSTRAINT ".chr(96).$context['name'].chr(96)
                    .", ADD CONSTRAINT ".self::NAME." CHECK (context_type IN ('deal','project','building'))");
            }
            $context=self::contextConstraint($db);
            if(!$context['extended']||$context['name']!==self::NAME)throw new RuntimeException('REPORT_APPROVAL_MIGRATION_NOT_VERIFIED');
            if($previous===false){
                $q=$db->prepare('INSERT INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
                $q->execute([self::ID,self::checksum()]);
            }
            if(!self::ready($db))throw new RuntimeException('REPORT_APPROVAL_MIGRATION_NOT_VERIFIED');
        }finally{$db->query("SELECT RELEASE_LOCK('office_report_building_approval_schema')");}
    }
}
