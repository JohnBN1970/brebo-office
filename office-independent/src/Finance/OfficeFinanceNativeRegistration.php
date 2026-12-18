<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use Brebo\Office\Finance\Center\Amounts;
use PDO;

require_once __DIR__.'/OfficeFinanceAccess.php';
require_once __DIR__.'/OfficeFinanceDraftExtraction.php';
require_once __DIR__.'/OfficeFinanceDraftCompleteness.php';
require_once __DIR__.'/OfficeFinanceNativeSourceSchema.php';
require_once __DIR__.'/OfficeFinanceDraftRegister.php';
require_once __DIR__.'/Center/Amounts.php';

/** Explicitly transfer a reviewed private original into the existing native purchase register.
 * No external accounting write, approval, posting or payment.
 */
final class OfficeFinanceNativeRegistration
{
    public function __construct(private readonly PDO $db) {}

    /** A later edit invalidates the previously displayed confirmation. */
    public static function reviewToken(array $record): string
    {
        return Amounts::hash(array_intersect_key($record,array_flip([
            'id','sha256','operator_id','review','review_lines','office_project_id','reviewed_at','reviewed_by','status','source'
        ])));
    }

    private function access(string $actor): OfficeFinanceAccess
    {
        $access=new OfficeFinanceAccess($this->db,$actor);
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||!$access->allows('read')||!$access->allows('draft_edit'))
            throw new \DomainException('Geen registratierecht.');
        return $access;
    }

    private static function sourceReference(array $record): string
    {
        return 'finance-draft:'.$record['id'];
    }

    /** Return only identity for this exact private concept, never an unrelated invoice. */
    public function registeredId(string $actor,array $record): ?int
    {
        if((string)($record['operator_id']??'')!==$actor)return null;
        $q=$this->db->prepare('SELECT i.id FROM office_finance_invoice_documents d
            JOIN office_finance_invoices i ON i.id=d.invoice_id
            WHERE d.sha256=? AND d.document_reference=? AND d.storage_reference=? AND i.created_by=? LIMIT 1');
        $q->execute([$record['sha256'],self::sourceReference($record),$record['file'],$actor]);
        $id=$q->fetchColumn();
        return $id===false?null:(int)$id;
    }

    private function verifyMailSource(string $actor,array $record): void
    {
        $source=$record['source']??null;
        if($source===null)return;
        if(!is_array($source)||($source['kind']??null)!=='functional_mail_attachment'
            ||!is_int($source['attachment_id']??null)||!is_int($source['message_id']??null)
            ||!is_string($source['sha256']??null)||!hash_equals($record['sha256'],$source['sha256']))
            throw new \InvalidArgumentException('Ongeldige bron.');
        $q=$this->db->prepare("SELECT 1 FROM office_mail_attachments a JOIN office_mail_messages m ON m.id=a.message_id
            JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
            WHERE a.id=? AND m.id=? AND a.sha256=? AND b.active=1 AND b.mailbox_type='functional'
            AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)");
        $q->execute([$source['attachment_id'],$source['message_id'],$record['sha256'],$actor]);
        if($q->fetchColumn()===false)throw new \DomainException('Bron niet toegankelijk.');
    }

    /** Validate and reconcile the saved data, never recognition proposals or POST field values. */
    private static function amounts(array $record): array
    {
        if(!OfficeFinanceDraftCompleteness::isComplete($record))throw new \InvalidArgumentException('Controle onvolledig.');
        $review=$record['review'];
        $supplier=Amounts::text($review['supplier_name'],120);
        $number=Amounts::text($review['invoice_number'],80);
        $date=Amounts::date($review['invoice_date']);
        $due=($review['due_date']??'')===''?null:Amounts::date($review['due_date']);
        $gross=Amounts::cents($review['amount_inc_vat']);$declaredVat=Amounts::cents($review['vat_amount']);
        if($gross<=0)throw new \InvalidArgumentException('Positieve EUR-factuur vereist.');
        $lines=[];$netSum=0;$vatSum=0;
        foreach($record['review_lines'] as $line){
            $description=Amounts::text($line['description'],180);
            $unit=(string)($line['unit']??'');
            if(strlen($unit)>20||preg_match('/[\x00-\x1f]/',$unit))throw new \InvalidArgumentException('Eenheid ongeldig.');
            $quantity=str_replace(',','.',(string)$line['quantity']);
            $rate=str_replace(',','.',(string)$line['vat_rate']);
            $price=Amounts::cents($line['unit_price']);$net=Amounts::cents($line['line_total']);
            // Recompute exactly with the existing native line editor's decimal rounding convention.
            $calculated=bcadd(bcmul($quantity,Amounts::decimal($price),5),'0.005',2);
            if(bccomp($quantity,'0',3)<=0||bccomp($rate,'100',3)>0
                ||Amounts::cents($calculated)!==$net)throw new \InvalidArgumentException('Regelbedrag sluit niet exact aan.');
            $vat=Amounts::cents(bcadd(bcdiv(bcmul(Amounts::decimal($net),$rate,5),'100',5),'0.005',2));
            $netSum+=$net;$vatSum+=$vat;
            $lines[]=[$description,$quantity,$unit,Amounts::decimal($price),Amounts::decimal($net),$rate,Amounts::decimal($vat)];
        }
        if($netSum+$vatSum!==$gross||$vatSum!==$declaredVat)
            throw new \InvalidArgumentException('Factuurbedragen sluiten niet exact aan.');
        return [$supplier,$number,$date,$due,Amounts::decimal($netSum),Amounts::decimal($vatSum),Amounts::decimal($gross),$lines];
    }

    /** Caller holds the same private draft lock as extraction/review. */
    public function registerLocked(string $actor,string $root,string $id,string $reviewToken): int
    {
        $access=$this->access($actor);
        OfficeFinanceNativeSourceSchema::requireVerified($this->db);
        $record=OfficeFinanceDraftExtraction::record($root,$id,$actor);
        if(!hash_equals(self::reviewToken($record),$reviewToken))throw new \InvalidArgumentException('Controle gewijzigd; open het concept opnieuw.');
        $filename=$record['file']??null;$mime=$record['mime']??null;$sha=$record['sha256']??null;
        if(!is_string($filename)||!preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png)$/D',$filename)
            ||!in_array($mime,['application/pdf','image/jpeg','image/png'],true)||!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha))
            throw new \InvalidArgumentException('Origineel ongeldig.');
        $path=$root.'/'.$filename;
        if(is_link($root)||!is_dir($root)||is_link($path)||!is_file($path)||filesize($path)<1||filesize($path)>10485760
            ||!hash_equals($sha,(string)hash_file('sha256',$path))||(new \finfo(FILEINFO_MIME_TYPE))->file($path)!==$mime)
            throw new \InvalidArgumentException('Origineel niet intact.');
        if(($record['status']??null)!=='manual_review_complete'||(string)($record['reviewed_by']??'')!==$actor)
            throw new \InvalidArgumentException('Sla de volledige controle eerst op.');
        $project=filter_var($record['office_project_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!is_int($project)||!in_array($project,array_map(static fn(array $p):int=>(int)$p['office_project_id'],$access->draftProjects()),true))
            throw new \DomainException('Project niet toegankelijk.');
        $this->verifyMailSource($actor,$record);
        [$supplier,$number,$date,$due,$net,$vat,$gross,$lines]=self::amounts($record);
        $existing=$this->registeredId($actor,$record);
        if($existing!==null){
            (new OfficeFinanceDraftRegister($this->db))->findVisible($actor,$existing);
            return $existing;
        }

        $this->db->beginTransaction();
        try{
            // Company-wide deduplication (no identifiers or details disclosed for unrelated invoices).
            $q=$this->db->prepare('SELECT 1 FROM office_finance_invoice_documents WHERE sha256=? LIMIT 1');
            $q->execute([$sha]);
            if($q->fetchColumn()!==false)throw new \InvalidArgumentException('Mogelijk dubbele registratie.');
            $q=$this->db->prepare('SELECT 1 FROM office_finance_invoices WHERE supplier_name=? AND invoice_number=? LIMIT 1');
            $q->execute([$supplier,$number]);
            if($q->fetchColumn()!==false)throw new \InvalidArgumentException('Mogelijk dubbele registratie.');
            // Database unique keys also close the race between two different private originals.
            $q=$this->db->prepare("INSERT INTO office_finance_invoices
                (supplier_id,supplier_name,invoice_number,invoice_date,due_date,currency,subtotal,vat_total,total,status,created_by)
                VALUES (NULL,?,?,?,?,'EUR',?,?,?,'draft',?)");
            $q->execute([$supplier,$number,$date,$due,$net,$vat,$gross,$actor]);
            $invoice=(int)$this->db->lastInsertId();
            if($invoice<1)throw new \RuntimeException('Native concept niet aangemaakt.');
            $q=$this->db->prepare('INSERT INTO office_finance_invoice_lines
                (invoice_id,line_number,description,quantity,unit,unit_price,net_amount,vat_rate,vat_amount,office_project_id)
                VALUES (?,?,?,?,?,?,?,?,?,?)');
            foreach($lines as $offset=>$line)$q->execute([$invoice,$offset+1,...$line,$project]);
            $q=$this->db->prepare('INSERT INTO office_finance_invoice_documents
                (invoice_id,document_reference,sha256,storage_reference,mime_type) VALUES (?,?,?,?,?)');
            $q->execute([$invoice,self::sourceReference($record),$sha,$filename,$mime]);
            $q=$this->db->prepare('INSERT INTO office_finance_invoice_events
                (invoice_id,event_type,operator_id,event_data) VALUES (?,?,?,?)');
            $q->execute([$invoice,'native_draft_registered',$actor,json_encode([
                'source_reference'=>self::sourceReference($record),'source_sha256'=>$sha,
                'review_hash'=>$reviewToken,'reviewed_at'=>$record['reviewed_at']??null,
                'reference'=>$record['review']['reference']??'','mail_source'=>$record['source']??null
            ],JSON_THROW_ON_ERROR)]);
            $this->db->commit();
            return $invoice;
        }catch(\Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            if($error instanceof \PDOException&&$error->getCode()==='23000')
                throw new \InvalidArgumentException('Mogelijk dubbele registratie.');
            throw $error;
        }
    }
}
