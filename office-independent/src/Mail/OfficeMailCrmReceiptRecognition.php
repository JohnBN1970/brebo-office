<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use Brebo\Office\Crm\OfficeCrmMailRelationCandidates;
use PDO;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__).'/Crm/OfficeCrmMailRelationCandidates.php';

/** Optional post-persistence receipt evidence. Never changes routing or CRM. */
final class OfficeMailCrmReceiptRecognition
{
    private bool $blocked=false;
    private array $counts=['recorded'=>0,'existing'=>0,'failures'=>0];
    public function __construct(private readonly PDO $db){}

    private function available():bool
    {
        if(PHP_SAPI!=='cli'||getenv('OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED')!=='enabled'||$this->blocked)return false;
        if(!OfficeCrmMailRelationCandidates::receiptEnabled()){
            $this->fail('prerequisites');
            return false;
        }
        return true;
    }

    private function fail(string $code):void
    {
        ++$this->counts['failures'];
        $this->blocked=true;
        // Fixed codes only. No addresses, raw text, query errors or relation IDs.
        error_log('office_mail_crm_receipt_deferred: '.$code);
    }

    public function record(int $mailbox,int $message):void
    {
        if(!$this->available())return;
        try{
            if($mailbox<1||$message<1||$this->db->inTransaction()
                ||!in_array($this->db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test','office_material_import_test'],true))
                throw new RuntimeException('receipt_scope');
            $q=$this->db->prepare("SELECT m.source_hash,m.crm_receipt_checked_at,m.crm_receipt_json
                FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                WHERE m.id=? AND m.mailbox_id=? AND b.active=1 AND b.mailbox_type='functional'");
            $q->execute([$message,$mailbox]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)return;
            if($row['crm_receipt_checked_at']!==null&&$row['crm_receipt_json']!==null){++$this->counts['existing'];return;}
            if($row['crm_receipt_checked_at']!==null||$row['crm_receipt_json']!==null)throw new RuntimeException('receipt_partial');
            $result=(new OfficeCrmMailRelationCandidates($this->db))->forIngestedMessage($mailbox,$message);
            if($result===null||!hash_equals($row['source_hash'],$result['source_hash']))return;
            $evidence=json_encode([
                'version'=>1,'source_hash'=>$result['source_hash'],'status'=>$result['status'],
                'forwarded'=>$result['forwarded'],
                'candidates'=>array_map(static fn(array $c):array=>['relation_id'=>$c['id'],'score'=>$c['score']],$result['candidates']),
                'proposal_only'=>true
            ],JSON_THROW_ON_ERROR);
            $q=$this->db->prepare("UPDATE office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                SET m.crm_receipt_json=?,m.crm_receipt_checked_at=UTC_TIMESTAMP()
                WHERE m.id=? AND m.mailbox_id=? AND m.source_hash=? AND b.active=1 AND b.mailbox_type='functional'
                    AND m.crm_receipt_json IS NULL AND m.crm_receipt_checked_at IS NULL");
            $q->execute([$evidence,$message,$mailbox,$result['source_hash']]);
            if($q->rowCount()===1)++$this->counts['recorded'];else ++$this->counts['existing'];
        }catch(Throwable $error){$this->fail('recognition_unavailable');}
    }

    /** Existing mail polls can recover pending originals without a new timer. */
    public function reconcile(int $mailbox,int $limit=100):void
    {
        if(!$this->available())return;
        try{
            if($mailbox<1||$limit<1||$limit>100||$this->db->inTransaction()
                ||!in_array($this->db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test','office_material_import_test'],true))
                throw new RuntimeException('receipt_scope');
            $q=$this->db->prepare("SELECT m.id FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                WHERE m.mailbox_id=? AND b.active=1 AND b.mailbox_type='functional'
                    AND m.crm_receipt_checked_at IS NULL AND m.crm_receipt_json IS NULL ORDER BY m.id LIMIT ".$limit);
            $q->execute([$mailbox]);
            foreach($q->fetchAll(PDO::FETCH_COLUMN)as$id){$this->record($mailbox,(int)$id);if($this->blocked)break;}
        }catch(Throwable $error){$this->fail('reconciliation_unavailable');}
    }

    public function metrics():array
    {
        return ['status'=>getenv('OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED')!=='enabled'?'DISABLED':($this->blocked?'DEFERRED':'ENABLED')]+$this->counts;
    }
}
