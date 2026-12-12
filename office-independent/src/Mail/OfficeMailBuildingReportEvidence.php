<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use PDO;
use RuntimeException;
use Brebo\Office\Documents\OfficeReportBuildingIssuanceSchema;

require_once dirname(__DIR__).'/Documents/OfficeReportBuildingIssuanceSchema.php';

/** Attachment identity on the existing mail delivery ledger. No parallel
 * queue or delivery status: the central ledger remains authoritative. */
final class OfficeMailBuildingReportEvidence
{
    public const ID='mail-building-report-evidence-20261212-v1';
    private const SQL="CREATE TABLE IF NOT EXISTS office_mail_building_report_evidence (
        mail_delivery_id BIGINT UNSIGNED NOT NULL,
        building_id BIGINT UNSIGNED NOT NULL,
        report_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        revision INT UNSIGNED NOT NULL,
        document_id BIGINT UNSIGNED NOT NULL,
        report_number VARCHAR(40) NOT NULL,
        snapshot_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        pdf_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        PRIMARY KEY(mail_delivery_id),
        KEY idx_mail_building_report (building_id,report_id,revision),
        CONSTRAINT fk_mail_building_report_delivery FOREIGN KEY(mail_delivery_id) REFERENCES office_mail_outbound_deliveries(id) ON DELETE RESTRICT,
        CHECK(building_id>0 AND revision>0 AND document_id>0)
    ) ENGINE=InnoDB";
    private const COLUMNS=['mail_delivery_id','building_id','report_id','revision','document_id','report_number','snapshot_hash','pdf_hash'];
    public function __construct(private readonly PDO $db){}

    private static function checksum():string{return hash('sha256',self::SQL);}

    private static function structureReady(PDO $db):bool
    {
        $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_mail_building_report_evidence' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        if($columns===[])return false;
        if($columns!==self::COLUMNS)throw new RuntimeException('REPORT_MAIL_SCHEMA_MISMATCH');
        $pk=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_mail_building_report_evidence' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        if($pk!==['mail_delivery_id'])throw new RuntimeException('REPORT_MAIL_PRIMARY_KEY_MISMATCH');
        $fk=$db->query("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_mail_building_report_evidence'
            AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_NUM);
        if($fk!==[['mail_delivery_id','office_mail_outbound_deliveries','id']])throw new RuntimeException('REPORT_MAIL_FK_MISMATCH');
        $q=$db->query("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='office_mail_outbound_deliveries' AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX");
        $keys=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$keys[$row['INDEX_NAME']][]=$row['COLUMN_NAME'];
        if(!in_array(['idempotency_key'],$keys,true))throw new RuntimeException('REPORT_MAIL_IDEMPOTENCY_KEY_MISSING');
        return true;
    }

    public static function ready(PDO $db):bool
    {
        if(!OfficeReportBuildingIssuanceSchema::ready($db)||!self::structureReady($db))return false;
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::ID]);$hash=$q->fetchColumn();
        return is_string($hash)&&hash_equals(self::checksum(),$hash);
    }

    public static function migrate(PDO $db):void
    {
        if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))
            throw new RuntimeException('REPORT_MAIL_TEST_DATABASE_REQUIRED');
        if(!OfficeReportBuildingIssuanceSchema::ready($db))throw new RuntimeException('REPORT_MAIL_ISSUANCE_PREREQUISITE');
        if((int)$db->query("SELECT GET_LOCK('office_mail_building_report_schema',10)")->fetchColumn()!==1)
            throw new RuntimeException('REPORT_MAIL_MIGRATION_LOCK_UNAVAILABLE');
        try{
            $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
            $q->execute([self::ID]);$previous=$q->fetchColumn();
            if($previous!==false&&!hash_equals(self::checksum(),(string)$previous))throw new RuntimeException('REPORT_MAIL_MIGRATION_CHECKSUM_CHANGED');
            $present=self::structureReady($db);
            if(!$present&&$previous!==false)throw new RuntimeException('REPORT_MAIL_MIGRATION_SCHEMA_DRIFT');
            if(!$present)$db->exec(self::SQL);
            if(!self::structureReady($db))throw new RuntimeException('REPORT_MAIL_SCHEMA_NOT_VERIFIED');
            if($previous===false){
                $q=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES (?,?)');
                $q->execute([self::ID,self::checksum()]);
            }
            if(!self::ready($db))throw new RuntimeException('REPORT_MAIL_SCHEMA_NOT_VERIFIED');
        }finally{$db->query("SELECT RELEASE_LOCK('office_mail_building_report_schema')");}
    }

    public function record(int $delivery,array $receipt):void
    {
        if(!$this->db->inTransaction()||$delivery<1||(int)$receipt['building_id']<1||$receipt['project_id']!=='')
            throw new RuntimeException('REPORT_MAIL_ATTACHMENT_TRANSACTION_REQUIRED');
        $q=$this->db->prepare("SELECT status FROM office_mail_outbound_deliveries WHERE id=? FOR UPDATE");
        $q->execute([$delivery]);
        if($q->fetchColumn()!=='reserved')throw new RuntimeException('REPORT_MAIL_RESERVATION_REQUIRED');
        $q=$this->db->prepare('INSERT INTO office_mail_building_report_evidence
            (mail_delivery_id,building_id,report_id,revision,document_id,report_number,snapshot_hash,pdf_hash) VALUES (?,?,?,?,?,?,?,?)');
        $q->execute([$delivery,$receipt['building_id'],$receipt['report_id'],$receipt['revision'],$receipt['document_id'],
            $receipt['report_number'],$receipt['snapshot_hash'],$receipt['pdf_hash']]);
    }

    /** Do not disclose recipients/sender history of other inaccessible mailboxes. */
    public function history(string $actor,array $receipt):array
    {
        $q=$this->db->prepare("SELECT m.id,m.mailbox_id,m.recipient,m.subject,m.status,m.transport_reference,m.created_at,m.updated_at
            FROM office_mail_building_report_evidence e JOIN office_mail_outbound_deliveries m ON m.id=e.mail_delivery_id
            WHERE e.building_id=? AND e.report_id=? AND e.revision=? AND e.document_id=? AND e.report_number=? AND e.snapshot_hash=? AND e.pdf_hash=?
            ORDER BY m.id DESC LIMIT 100");
        $q->execute([$receipt['building_id'],$receipt['report_id'],$receipt['revision'],$receipt['document_id'],
            $receipt['report_number'],$receipt['snapshot_hash'],$receipt['pdf_hash']]);
        $rows=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            try{OfficeMailOutgoingPolicy::authorizedSender($this->db,$actor,(int)$row['mailbox_id']);}
            catch(\Throwable $error){continue;}
            $rows[]=$row;
        }
        return $rows;
    }
}
