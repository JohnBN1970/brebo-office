<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
use Brebo\Office\Finance\Center\Amounts;

require_once __DIR__.'/OfficeFinanceAccess.php';
require_once __DIR__.'/Center/Amounts.php';
require_once __DIR__.'/OfficeBankReferenceCheck.php';

/** Read-only suggestions from authoritative native records; never creates a booking. */
final class OfficeBankMatchSearch {
    private const LIMIT=500;
    private const TYPES=['sale','expense','draft'];
    public function __construct(private readonly PDO $db,private readonly string $actor){}

    private function authorize(): void {
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_FINANCE_CENTER_ENABLED')!=='enabled'
          ||getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED')!=='enabled'||!(new OfficeFinanceAccess($this->db,$this->actor))->allowsBankRead())
          throw new \DomainException('Geen bankinzage.');
    }

    /** All-lines scope for purchases and receipts; same native scope for sales. */
    private function catalog(string $type,?int $id=null): array {
        if($type==='sale'){
            $sql="SELECT i.id,i.invoice_number AS label,i.invoice_number AS reference,i.invoice_date AS doc_date,i.gross_cents AS total_cents,i.paid_cents,i.status
                FROM office_finance_sales_invoice i WHERE i.status IN ('sent','reminder_sending','reconciliation_required') AND i.invoice_number IS NOT NULL AND i.invoice_number<>''
                AND ((i.office_project_id IS NULL AND i.operator_id=?) OR EXISTS(SELECT 1 FROM office_project_memberships m WHERE m.project_id=i.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))";
            $alias='i';$args=[$this->actor,$this->actor];
        }elseif($type==='expense'){
            $sql="SELECT p.id,p.document_ref AS label,p.document_ref AS reference,p.booking_date AS doc_date,p.gross_cents AS total_cents,p.paid_cents,p.status
                FROM office_finance_postings p WHERE p.status='booked' AND p.cash_due=1
                AND EXISTS(SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id)
                AND NOT EXISTS(SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id
                    AND NOT ((l.office_project_id IS NULL AND p.operator_id=?) OR EXISTS(SELECT 1 FROM office_project_memberships m WHERE m.project_id=l.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage'))))";
            $alias='p';$args=[$this->actor,$this->actor];
        }else{
            $sql="SELECT i.id,i.supplier_name,i.invoice_number AS reference,i.invoice_date AS doc_date,i.total AS decimal_total,0 AS paid_cents,i.status
                FROM office_finance_invoices i WHERE i.status='draft' AND i.currency='EUR'
                AND EXISTS(SELECT 1 FROM office_finance_invoice_lines l WHERE l.invoice_id=i.id)
                AND NOT EXISTS(SELECT 1 FROM office_finance_invoice_lines l WHERE l.invoice_id=i.id AND (l.office_project_id IS NULL OR NOT EXISTS(
                    SELECT 1 FROM office_project_memberships m WHERE m.project_id=l.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage'))))";
            $alias='i';$args=[$this->actor];
        }
        if($id!==null){$sql.=" AND $alias.id=?";$args[]=$id;}
        elseif($type==='sale'||$type==='expense')$sql.=" AND $alias.gross_cents>$alias.paid_cents";
        $sql.=" ORDER BY doc_date DESC,$alias.id DESC LIMIT ".self::LIMIT;
        $q=$this->db->prepare($sql);$q->execute($args);$rows=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            try{
                $date=Amounts::date($row['doc_date']??null);
                $total=$type==='draft'?Amounts::cents($row['decimal_total']??null):(int)$row['total_cents'];
                $paid=(int)$row['paid_cents'];$docId=Amounts::id($row['id']);
                if($total<=0||$paid<0||$paid>$total)continue;
            }catch(\InvalidArgumentException $e){continue;}
            $label=$type==='draft'?trim((string)$row['supplier_name'].' / '.$row['reference']):(string)$row['label'];
            $reference=(string)$row['reference'];if($type==='expense'&&str_contains($reference,' / '))$reference=substr($reference,strrpos($reference,' / ')+3);
            $rows[]=['type'=>$type,'id'=>$docId,'label'=>$label,'reference'=>$reference,'date'=>$date,'remaining'=>$total-$paid,
              'bookable'=>$type!=='draft'&&($type!=='sale'||$row['status']==='sent'),'url'=>self::documentUrl($type,$docId)];
        }
        return $rows;
    }

    public static function documentUrl(string $type,int $id): string {
        return match($type){'sale'=>'/office-test/finance/verkoop?id='.$id,'expense'=>'/office-test/finance/administratie?tab=purchases&posting='.$id,
          'draft'=>'/office-test/finance/dossier?id='.$id,default=>throw new \InvalidArgumentException()};
    }

    /** Exact open amount or a sufficiently specific reference; proximity is supporting evidence only. */
    private static function score(array $doc,array $row,string $description): ?array {
        $m=$row['mutation']??null;$remaining=$row['remaining_cents']??null;
        if(!is_array($m)||!is_int($remaining)||$remaining<=0||!is_string($row['next_reference']??null)||$doc['remaining']<=0
          ||(($m['cents']>0)!==($doc['type']==='sale')))return null;
        $diff=(new \DateTimeImmutable($doc['date']))->diff(new \DateTimeImmutable($m['date']));
        if($diff->invert&&($doc['type']!=='draft'||$diff->days>3))return null;
        $reference=trim($doc['reference']);$refHit=strlen($reference)>=4&&preg_match('/[0-9]/',$reference)
          &&preg_match('/(?<![[:alnum:]])'.preg_quote($reference,'/').'(?![[:alnum:]])/i',$description)===1;
        $amount=$remaining===$doc['remaining'];
        if(!$refHit&&!$amount)return null;
        $reasons=[];if($refHit)$reasons[]='Referentie';if($amount)$reasons[]='Exact bedrag';if($diff->days<=7)$reasons[]='Datum dichtbij';
        return ['score'=>($refHit?4:0)+($amount?3:0)+($diff->days<=7?1:0),'reasons'=>$reasons];
    }

    /** Searches displayed bank records and accessible native documents, or one explicitly selected document. */
    public function read(array $snapshot,array $checked,?string $selectedType=null,?int $selectedId=null): array {
        $this->authorize();
        $selected=null;
        if($selectedType!==null||$selectedId!==null){
            if(!in_array($selectedType,self::TYPES,true)||$selectedId===null||$selectedId<1)throw new \InvalidArgumentException('Ongeldige zoekopdracht.');
            $selected=$this->catalog($selectedType,$selectedId)[0]??null;
            if($selected===null)throw new \OutOfBoundsException('Document niet beschikbaar.');
        }
        $docs=[];foreach(self::TYPES as $type)$docs=[...$docs,...$this->catalog($type)];
        $suggestions=[];$reverse=[];
        foreach(array_values(array_slice($snapshot['transactions']??[],0,OfficeBankReferenceCheck::LIMIT)) as $i=>$tx){
            $row=$checked['rows'][$i]??null;
            if(!is_array($row)||($row['reference']??null)!==($tx['transaction_id']??null)||!is_array($row['mutation']??null))continue;
            $description=(string)($tx['description']??'');$hits=[];
            foreach($docs as $doc){$score=self::score($doc,$row,$description);if($score!==null)$hits[]=$doc+$score;}
            usort($hits,static fn($a,$b)=>$b['score']<=>$a['score']?:strcmp($b['date'],$a['date'])?:$b['id']<=>$a['id']);
            if($hits)$suggestions[$row['reference']]=array_slice($hits,0,5);
            if($selected!==null){
                $linked=0;foreach($row['targets']??[] as $target)if($target['type']===$selected['type']&&$target['id']===$selected['id'])$linked+=$target['cents'];
                $score=$linked>0?['score'=>100,'reasons'=>['Bestaande koppeling']]:self::score($selected,$row,$description);
                if($score!==null)$reverse[]=['reference'=>$row['reference'],'date'=>$row['mutation']['date'],'cents'=>$row['mutation']['cents'],'linked'=>$linked]+$score;
            }
        }
        usort($reverse,static fn($a,$b)=>$b['score']<=>$a['score']?:strcmp($b['date'],$a['date']));
        return ['suggestions'=>$suggestions,'selected'=>$selected,'reverse'=>$reverse];
    }
}
