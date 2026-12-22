<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
require_once __DIR__.'/OfficeFinanceMailIntake.php';
require_once __DIR__.'/OfficeFinanceExtractionQueue.php';
require_once __DIR__.'/OfficeFinanceNativeSourceSchema.php';

/** Conservative intake for one explicitly approved Office-test mailbox and accountable operator.
 * No inferred supplier/project, no new mailbox, no financial posting.
 */
final class OfficeFinanceAutomaticMailIntake {
    private const SCAN_LIMIT=50;
    private const IMPORT_LIMIT=5;
    public function __construct(private readonly PDO $db,private readonly string $actor,private readonly int $mailbox,private readonly string $from){
        if(!preg_match('/^[1-9][0-9]{0,18}$/D',$actor)||$mailbox<1||
          !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$from,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))
            throw new \InvalidArgumentException('Ongeldige automatische Finance-bronconfiguratie.');
    }
    public static function enabled():bool {
        return OfficeFinanceExtractionQueue::enabled()&&getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')==='enabled'
          &&getenv('OFFICE_MAIL_BOARD_SCHEMA_VERIFIED')==='enabled'
          &&getenv('OFFICE_TEST_FINANCE_AUTO_MAIL_ENABLED')==='enabled';
    }
    public static function configured(PDO $db):self {
        if(!self::enabled())throw new \DomainException('Automatische Finance-mailintake niet actief.');
        $mailbox=filter_var(getenv('OFFICE_TEST_FINANCE_AUTO_MAILBOX_ID'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!is_int($mailbox))throw new \InvalidArgumentException('Gecontroleerde mailbox-ID ontbreekt.');
        $service=new self($db,(string)getenv('OFFICE_TEST_FINANCE_AUTO_MAIL_OPERATOR_ID'),$mailbox,(string)getenv('OFFICE_TEST_FINANCE_AUTO_MAIL_FROM'));
        $service->preflight();return $service;
    }
    public function preflight():void {
        $access=new OfficeFinanceAccess($this->db,$this->actor);
        if(!$access->allows('read')||!$access->allows('draft_edit'))throw new \DomainException('Finance-rechten ontbreken.');
        $q=$this->db->prepare("SELECT 1 FROM office_mail_mailboxes b WHERE b.id=? AND b.active=1 AND b.mailbox_type='functional'
          AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)");
        $q->execute([$this->mailbox,$this->actor]);
        if($q->fetchColumn()===false)throw new \DomainException('Zakelijke mailbox niet toegankelijk.');
        // A column alone is not protection: require proven registered originals and unique keys.
        OfficeFinanceNativeSourceSchema::requireVerified($this->db);
        $this->rows(0);
    }
    private function rows(int $after,?int $id=null,?string $sourceHash=null):array {
        $sql="SELECT a.id,a.message_id,a.filename,m.subject,m.received_at,a.sha256
          FROM office_mail_attachments a JOIN office_mail_messages m ON m.id=a.message_id
          JOIN office_mail_mailboxes b ON b.id=m.mailbox_id JOIN office_mail_board_routes r ON r.message_id=m.id
          WHERE b.id=? AND b.active=1 AND b.mailbox_type='functional'
          AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)
          AND m.received_at>=? AND m.classification_status<>'rejected' AND r.module_key='finance'
          AND (r.changed_by_operator_id IS NOT NULL OR (r.suggested_module='finance' AND r.suggestion_reason=?))
          AND a.content_type='application/pdf' AND a.byte_size BETWEEN 1 AND 10485760
          AND NOT EXISTS(SELECT 1 FROM office_mail_attachments z WHERE z.message_id=m.id AND z.id<>a.id)";
        $args=[$this->mailbox,$this->actor,$this->from.' 00:00:00','Voorstel op basis van gecontroleerde Zoho-map'];
        if ($sourceHash !== null) {
            $sql .= ' AND a.sha256=?';
            $args[] = $sourceHash;
        }
        if($id===null){$sql.=' AND a.id>? ORDER BY a.id LIMIT '.self::SCAN_LIMIT;$args[]=$after;}
        else{$sql.=' AND a.id=? LIMIT 1';$args[]=$id;}
        $q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function looksLikeInvoice(array $row):bool {
        $filename=(string)($row['filename']??'');$subject=(string)($row['subject']??'');
        if(strtolower(pathinfo($filename,PATHINFO_EXTENSION))!=='pdf')return false;
        $text=$subject.' '.$filename;
        // Reminders, statements, quotes, and payment requests remain manual, even in Finance.
        if(preg_match('/herinnering|aanmaning|reminder|statement|rekeningoverzicht|pro.?forma|offerte|quotation|betaalverzoek|payment request|pakbon|delivery note/iu',$text)!==0)return false;
        return preg_match('/factuur|invoice|creditnota|credit.note|facture/iu',$text)===1;
    }
    public function eligible(int $id):bool {
        if($id<1)return false;
        $access=new OfficeFinanceAccess($this->db,$this->actor);
        if(!$access->allows('read')||!$access->allows('draft_edit'))return false;
        $rows=$this->rows(0,$id);return count($rows)===1&&self::looksLikeInvoice($rows[0]);
    }
    public function eligibleForWorker(string $actor,array $record):bool {
        $source=$record['source']??[];
        return $actor===$this->actor&&($source['automatic_intake']??false)===true
            &&$this->eligible((int)($source['attachment_id']??0));
    }
    private static function cursor(string $path):int {
        if(is_link($path))throw new \RuntimeException('Ongeldige intakecursor.');
        if(!is_file($path))return 0;
        $value=trim((string)file_get_contents($path));
        if(!ctype_digit($value)||strlen($value)>18)throw new \RuntimeException('Ongeldige intakecursor.');
        return (int)$value;
    }
    private static function saveCursor(string $root,string $path,int $cursor):void {
        $tmp=tempnam($root,'.finance-auto-cursor-');
        if($tmp===false)throw new \RuntimeException('Cursoropslag mislukt.');
        try{if(!chmod($tmp,0600)||file_put_contents($tmp,(string)$cursor,LOCK_EX)===false||!rename($tmp,$path))throw new \RuntimeException('Cursoropslag mislukt.');}
        finally{if(is_file($tmp))unlink($tmp);}
    }
    public function run(string $root, ?string $sourceHash=null):array {
        $this->preflight();
        $key=hash('sha256',$this->actor.':'.$this->mailbox.':'.$this->from);
        if ($sourceHash !== null) {
            if (!preg_match('/^[a-f0-9]{64}$/D', $sourceHash)) throw new \InvalidArgumentException('Ongeldige PDF-bron.');
            $key .= '-'.$sourceHash;
        }
        $path=$root.'/.finance-auto-'.$key.'.cursor';$lockPath=$root.'/.finance-auto-'.$key.'.lock';
        if(is_link($lockPath)||file_exists($lockPath)&&!is_file($lockPath))throw new \RuntimeException('Ongeldig mailintakeslot.');
        $lock=fopen($lockPath,'c+b');if($lock===false)throw new \RuntimeException('Mailintakeslot niet beschikbaar.');
        $counts=['scanned'=>0,'stored'=>0,'queued'=>0,'duplicate'=>0,'manual'=>0,'failed'=>0,'busy'=>0];
        try{
            if(!chmod($lockPath,0600))throw new \RuntimeException('Mailintakeslot niet beschikbaar.');
            if(!flock($lock,LOCK_EX|LOCK_NB)){$counts['busy']=1;return $counts;}
            $after=self::cursor($path);$rows=$this->rows($after,null,$sourceHash);$intake=new OfficeFinanceMailIntake($this->db);$attempts=0;
            foreach($rows as $row){
                if($attempts>=self::IMPORT_LIMIT)break;
                $id=(int)$row['id'];$counts['scanned']++;
                if(!self::looksLikeInvoice($row)){$counts['manual']++;self::saveCursor($root,$path,$id);continue;}
                $attempts++;
                try{
                    $result=$intake->import($this->actor,[$id],$root,$this->eligible(...))[0];
                    $status=$result['status'];
                    if($status==='stored')$counts['stored']++;
                    elseif(in_array($status,['duplicate','duplicate_other','duplicate_registered'],true))$counts['duplicate']++;
                    else{$counts['failed']++;self::saveCursor($root,$path,$id);continue;}
                    // Recover a crash between private storage and queue publication, but do not
                    // enqueue manually imported documents or retry uncertain/failed extractions.
                    if(isset($result['id'])){
                        $record=OfficeFinanceDraftExtraction::record($root,$result['id'],$this->actor);
                        if(($record['source']['automatic_intake']??false)===true&&($record['source']['attachment_id']??null)===$id
                          &&empty($record['extraction_queue'])&&empty($record['extraction'])){
                            $queued=OfficeFinanceExtractionQueue::enqueue($root,$this->actor,[$result['id']])[0];
                            if($queued['status']==='queued')$counts['queued']++;
                            else $counts['failed']++;
                        }
                    }
                }catch(\Throwable){$counts['failed']++;}
                self::saveCursor($root,$path,$id);
            }
            // Cycle the bounded scan so late routing decisions are eventually seen.
            if($counts['scanned']===count($rows)&&count($rows)<self::SCAN_LIMIT)self::saveCursor($root,$path,0);
            return $counts;
        }finally{fclose($lock);}
    }
}
