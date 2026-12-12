<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;
require_once __DIR__.'/OfficeReportBuildingApprovalSchema.php';

/** Add explicit building ownership to the existing issuance and number receipts.
 * Existing project rows retain project_id, keys and numbers. Building rows have
 * no project identity (empty legacy project_id and a positive building_id).
 * MJOP report_id is globally unique in the existing maintenance report store.
 */
final class OfficeReportBuildingIssuanceSchema
{
    public const ID='report-building-issuance-20261212-v1';
    private const TABLES=[
        'office_report_number_receipts'=>[
            'columns'=>['administration_code','project_id','report_id','revision','report_number','issue_year','sequence_number','actor_id','created_at'],
            'primary'=>['administration_code','project_id','report_id','revision'],
            'constraint'=>'office_report_number_owner_v2'],
        'office_report_issuances'=>[
            'columns'=>['project_id','report_id','revision','administration_code','report_number','document_id','snapshot_hash','manifest_hash','pdf_hash','issued_by','issued_at'],
            'primary'=>['project_id','report_id','revision'],
            'constraint'=>'office_report_issuance_owner_v2'],
    ];
    private const RULE="((project_id<>'' AND building_id IS NULL) OR (project_id='' AND building_id IS NOT NULL AND building_id>0))";
    private static function normalize(string $s):string
    {
        return str_replace([" ","\n","\t","\r",chr(96),'(',')'],'',strtolower($s));
    }
    private static function checksum():string
    {
        return hash('sha256',json_encode([self::ID,self::TABLES,self::RULE],JSON_THROW_ON_ERROR));
    }

    private static function inspect(PDO $db,string $table,array $expected):bool
    {
        $q=$db->prepare("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
        $q->execute([$table]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$cols=array_column($rows,'COLUMN_NAME');
        $new=[...$expected['columns'],'building_id'];
        if($cols!==$expected['columns']&&$cols!==$new)throw new RuntimeException('REPORT_ISSUANCE_SCHEMA_PREREQUISITE');
        $q=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
        $q->execute([$table]);
        if($q->fetchAll(PDO::FETCH_COLUMN)!==$expected['primary'])throw new RuntimeException('REPORT_ISSUANCE_PRIMARY_KEY_MISMATCH');
        // Ensure the original shared number and document uniqueness constraints remain.
        $q=$db->prepare("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX");
        $q->execute([$table]);$unique=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$unique[$row['INDEX_NAME']][]=$row['COLUMN_NAME'];
        if(!in_array(['administration_code','report_number'],$unique,true)
            ||($table==='office_report_issuances'&&!in_array(['document_id'],$unique,true))
            ||($table==='office_report_number_receipts'&&!in_array(['administration_code','issue_year','sequence_number'],$unique,true)))
            throw new RuntimeException('REPORT_ISSUANCE_UNIQUE_KEYS_MISSING');
        $q=$db->prepare("SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=?");
        $q->execute([$table,$expected['constraint']]);$check=$q->fetchAll(PDO::FETCH_ASSOC);
        if($cols===$expected['columns']){
            if($check!==[])throw new RuntimeException('REPORT_ISSUANCE_OWNER_CONSTRAINT_MISMATCH');
            return false;
        }
        $col=end($rows);
        if(!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',strtolower($col['COLUMN_TYPE']))||$col['IS_NULLABLE']!=='YES'
            ||count($check)!==1||self::normalize($check[0]['CHECK_CLAUSE'])!==self::normalize(self::RULE))
            throw new RuntimeException('REPORT_ISSUANCE_OWNER_CONSTRAINT_MISMATCH');
        return true;
    }

    public static function ready(PDO $db):bool
    {
        foreach(self::TABLES as $table=>$expected)if(!self::inspect($db,$table,$expected))return false;
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::ID]);$hash=$q->fetchColumn();
        return is_string($hash)&&hash_equals(self::checksum(),$hash);
    }

    public static function migrate(PDO $db):void
    {
        if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))
            throw new RuntimeException('REPORT_ISSUANCE_TEST_DATABASE_REQUIRED');
        if(!OfficeReportBuildingApprovalSchema::ready($db))throw new RuntimeException('REPORT_BUILDING_APPROVAL_PREREQUISITE');
        if((int)$db->query("SELECT GET_LOCK('office_report_building_issuance_schema',10)")->fetchColumn()!==1)
            throw new RuntimeException('REPORT_ISSUANCE_MIGRATION_LOCK_UNAVAILABLE');
        try{
            $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
            $q->execute([self::ID]);$previous=$q->fetchColumn();
            if($previous!==false&&!hash_equals(self::checksum(),(string)$previous))throw new RuntimeException('REPORT_ISSUANCE_MIGRATION_CHECKSUM_CHANGED');
            $state=[];foreach(self::TABLES as $table=>$expected)$state[$table]=self::inspect($db,$table,$expected);
            if($previous!==false&&in_array(false,$state,true))throw new RuntimeException('REPORT_ISSUANCE_MIGRATION_SCHEMA_DRIFT');
            // Separate atomic ALTERs. A partially completed migration stays
            // unavailable to building issuance until both and ledger are verified.
            foreach(self::TABLES as $table=>$expected)if(!$state[$table]){
                $db->exec('ALTER TABLE '.$table.' ADD COLUMN building_id BIGINT UNSIGNED NULL, ADD CONSTRAINT '
                    .$expected['constraint'].' CHECK '.self::RULE);
                if(!self::inspect($db,$table,$expected))throw new RuntimeException('REPORT_ISSUANCE_MIGRATION_NOT_VERIFIED');
            }
            if($previous===false){
                $q=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES (?,?)');
                $q->execute([self::ID,self::checksum()]);
            }
            if(!self::ready($db))throw new RuntimeException('REPORT_ISSUANCE_MIGRATION_NOT_VERIFIED');
        }finally{$db->query("SELECT RELEASE_LOCK('office_report_building_issuance_schema')");}
    }
}
