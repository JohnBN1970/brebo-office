<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
use Brebo\Office\Finance\Center\Amounts;

require_once __DIR__.'/OfficeFinanceAccess.php';
require_once __DIR__.'/Center/Amounts.php';

/**
 * Read-only exact-reference check against existing Office cash and receipt records.
 * A verified set of reference legs describes the allocated portion of one bank mutation;
 * it does not confirm the entire invoice or a live bank balance.
 */
final class OfficeBankReferenceCheck
{
    public const LIMIT=100;
    private const EXACT='exact';
    private const RECEIPT_ONLY='receipt_only';
    private const ABSENT='no_visible_reference';
    private const PARTIAL='partially_allocated';
    private const DIFFERENT='different';
    public const MAX_ALLOCATIONS=100;
    private const INVALID='not_verifiable';

    private function __construct(private readonly PDO $db,private readonly string $actor) {}

    /** Only the already authorized, server-fetched Moneybird snapshot is accepted by the HTTP caller. */
    public static function read(PDO $db,string $actor,array $snapshot,string $today): array
    {
        if (getenv('OFFICE_BASE_PATH')!=='/office-test'
            || getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED')!=='enabled'
            || !(new OfficeFinanceAccess($db,$actor))->allowsBankRead()) {
            throw new \DomainException('Geen bankinzage.');
        }
        Amounts::date($today);
        if (($snapshot['provider']??null)!=='moneybird'||($snapshot['balances_available']??null)!==false
            || !is_array($snapshot['transactions']??null)||!is_array($snapshot['accounts']??null)) {
            throw new \InvalidArgumentException('Geen controleerbare bankbron.');
        }
        return (new self($db,$actor))->compare($snapshot,$today);
    }

    private static function mutation(array $row,array $accounts,string $today): ?array
    {
        $ref=$row['transaction_id']??null;$id=$row['source_mutation_id']??null;$account=$row['financial_account_id']??null;
        if (($row['provider']??null)!=='moneybird'||($row['matching_status']??null)!=='unverified'
            ||!is_string($id)||!is_string($account)||!is_string($ref)
            || !preg_match('/^[A-Za-z0-9_-]{1,55}$/D',$id)||!preg_match('/^[A-Za-z0-9_-]{1,55}$/D',$account)
            || $ref!=='moneybird:'.$account.':'.$id
            || ($row['currency']??null)!=='EUR'||($accounts[$account]??null)!=='EUR') return null;
        $amount=$row['amount']??null;
        // The bank can provide four decimals. Accept only exact cents, never round.
        if (!is_string($amount)||!preg_match('/^-?[0-9]{1,10}(?:\.[0-9]{1,4})?$/D',$amount)) return null;
        if (str_contains($amount,'.')) $amount=rtrim(rtrim($amount,'0'),'.');
        try {
            $cents=Amounts::cents($amount,true);$date=Amounts::date($row['booking_date']??null);
            if ($cents===0||$date>$today) return null;
        } catch (\InvalidArgumentException $e) {return null;}
        return ['reference'=>$ref,'cents'=>$cents,'date'=>$date];
    }

    private function compare(array $snapshot,string $today): array
    {
        $accounts=[];
        foreach ($snapshot['accounts'] as $account) {
            if (!is_array($account)||!is_string($account['id']??null)) continue;
            $id=$account['id'];
            $accounts[$id]=array_key_exists($id,$accounts)?null:($account['currency']??null);
        }
        // Compare only displayed rows, but detect duplicates throughout the delivered source,
        // including rows beyond the visible limit and malformed second occurrences.
        $occurrences=[];
        foreach($snapshot['transactions'] as $row){
            $ref=is_array($row)?($row['transaction_id']??null):null;
            if(is_string($ref))$occurrences[$ref]=($occurrences[$ref]??0)+1;
        }
        $rows=array_values(array_slice($snapshot['transactions'],0,self::LIMIT));
        $parsed=[];
        foreach($rows as $index=>$row)$parsed[$index]=is_array($row)?self::mutation($row,$accounts,$today):null;
        $refs=[];
        foreach ($parsed as $m) if($m!==null&&($occurrences[$m['reference']]??0)===1) $refs[]=$m['reference'];
        $cash=[];$receipts=[];$occupied=[];
        if ($refs) {
            // Use one consistent read-only snapshot for cash and sales receipts.
            $own=!$this->db->inTransaction();
            if($own)$this->db->beginTransaction();
            try {
                [$cash,$receipts,$occupied]=$this->records($refs);
                if($own)$this->db->commit();
            } catch (\Throwable $e) {
                if($own&&$this->db->inTransaction())$this->db->rollBack();
                throw $e;
            }
        }
        $result=[];
        foreach ($parsed as $index=>$m) {
            if ($m===null||($occurrences[$m['reference']]??0)!==1) {
                $result[$index]=['status'=>self::INVALID];continue;
            }
            $ref=$m['reference'];
            $c=$cash[$ref]??[];$r=$receipts[$ref]??[];
            $result[$index]=self::allocation($m,$c,$r,$occupied[$ref]??0);

        }
        return ['rows'=>$result,'shown'=>count($rows),'limited'=>count($snapshot['transactions'])>self::LIMIT];
    }

    /** Existing canonical reference is the first allocation; following legs are numbered so
     * concurrent writes contend on the same unique native ledger reference. */
    private static function allocation(array $m,array $cash,array $receipts,int $occupied): array
    {
        $ref=$m['reference'];$total=abs($m['cents']);
        $out=['status'=>self::ABSENT,'reference'=>$ref,'mutation'=>['cents'=>$m['cents'],'date'=>$m['date']]];
        $keys=array_values(array_unique([...array_keys($cash),...array_keys($receipts)]));
        $visible=0;foreach($cash as $rows)$visible+=count($rows);foreach($receipts as $rows)$visible+=count($rows);
        // Never show or overwrite a hidden allocation, even if a different leg is visible.
        if($visible!==$occupied){if($visible)$out['status']=self::DIFFERENT;return $out;}
        if(!$keys){$out['allocated_cents']=0;$out['remaining_cents']=$total;$out['next_reference']=$ref;return $out;}
        sort($keys,SORT_STRING);
        if(count($keys)>self::MAX_ALLOCATIONS){$out['status']=self::DIFFERENT;return $out;}
        $allocated=0;$targets=[];$receiptOnly=false;$lastStatus=self::EXACT;
        foreach($keys as $i=>$key){
            $expected=$i===0?$ref:$ref.':a'.str_pad((string)($i+1),4,'0',STR_PAD_LEFT);
            $c=$cash[$key]??[];$r=$receipts[$key]??[];$amount=filter_var($c[0]['amount_cents']??$r[0]['amount_cents']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($key!==$expected||!is_int($amount)||$amount>$total-$allocated){$out['status']=self::DIFFERENT;return $out;}
            $leg=$m;$leg['cents']=$m['cents']>0?$amount:-$amount;
            $status=self::classify($leg,$c,$r);
            if(!in_array($status,[self::EXACT,self::RECEIPT_ONLY],true)){$out['status']=self::DIFFERENT;return $out;}
            $lastStatus=$status;$receiptOnly=$receiptOnly||$status===self::RECEIPT_ONLY;
            $type=$status===self::RECEIPT_ONLY?'sale':$c[0]['entity_type'];
            if(!in_array($type,['sale','expense','plan_in','plan_out'],true)){$out['status']=self::DIFFERENT;return $out;}
            $id=filter_var($status===self::RECEIPT_ONLY?$r[0]['invoice_id']:$c[0]['entity_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!is_int($id)){$out['status']=self::DIFFERENT;return $out;}
            $target=['type'=>$type,'id'=>$id,'cents'=>$amount];
            if(in_array($type,['plan_in','plan_out'],true))$target['label']=(string)$c[0]['plan_description'];
            $targets[]=$target;
            $allocated+=$amount;
        }
        $out['status']=$allocated===$total?(count($keys)===1?$lastStatus:self::EXACT):self::PARTIAL;
        $out['payment_state']=$allocated===$total?'paid':'partially_paid';
        $out['allocated_cents']=$allocated;$out['remaining_cents']=$total-$allocated;$out['targets']=$targets;
        if(count($targets)===1)$out['target']=['type'=>$targets[0]['type'],'id'=>$targets[0]['id']];
        // Receipt-only records were not written by the allocation ledger. Do not extend
        // these without reconciling the separate historic receipt first.
        if($allocated<$total&&!$receiptOnly&&count($keys)<self::MAX_ALLOCATIONS)
            $out['next_reference']=$ref.':a'.str_pad((string)(count($keys)+1),4,'0',STR_PAD_LEFT);
        return $out;
    }

    private function refWhere(string $column,array $refs): array
    {
        $in=implode(',',array_fill(0,count($refs),'?'));
        $like=implode(' OR ',array_fill(0,count($refs),"$column LIKE ? ESCAPE '!'"));
        $patterns=array_map(static fn($v)=>str_replace(['!','%','_'],['!!','!%','!_'],$v).':a%', $refs);
        return ["($column IN ($in) OR $like)",[...$refs,...$patterns]];
    }

    private static function groupKey(string $ref,array $allowed): ?string
    {
        if(isset($allowed[$ref]))return $ref;
        $parts=explode(':',$ref);
        if(count($parts)<4)return null;
        $base=implode(':',array_slice($parts,0,3));
        return isset($allowed[$base])&&str_starts_with($ref,$base.':a')?$base:null;
    }

    private function records(array $refs): array
    {
        [$cashWhere,$cashArgs]=$this->refWhere('c.bank_reference',$refs);
        [$receiptWhere,$receiptArgs]=$this->refWhere('r.evidence_reference',$refs);
        // Same all-lines scope as the existing Ledger. Never reveal unrelated project IDs,
        // customer names, amounts or a partial invoice allocation in the bank projection.
        $q=$this->db->prepare("SELECT c.bank_reference,c.entity_type,c.entity_id,c.account_bucket,c.amount_cents,c.payment_date,
            p.status AS expense_status,p.gross_cents,p.paid_cents,p.cash_due,i.status AS sale_status,f.status AS plan_status,f.direction AS plan_direction,f.account_bucket AS plan_bucket,f.description AS plan_description,f.amount_cents AS plan_total,f.paid_cents AS plan_paid
            FROM office_finance_cash_records c
            LEFT JOIN office_finance_postings p ON c.entity_type='expense' AND p.id=c.entity_id
            LEFT JOIN office_finance_sales_invoice i ON c.entity_type='sale' AND i.id=c.entity_id
            LEFT JOIN office_finance_cash_plan f ON c.entity_type IN ('plan_in','plan_out') AND f.id=c.entity_id
            WHERE $cashWhere AND (
                (p.id IS NOT NULL AND EXISTS (SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id)
                 AND NOT EXISTS (SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id
                     AND NOT ((l.office_project_id IS NULL AND p.operator_id=?) OR EXISTS (
                         SELECT 1 FROM office_project_memberships m WHERE m.project_id=l.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))))
                OR (i.id IS NOT NULL AND ((i.office_project_id IS NULL AND i.operator_id=?) OR EXISTS (
                    SELECT 1 FROM office_project_memberships m WHERE m.project_id=i.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage'))))
                OR (f.id IS NOT NULL AND f.operator_id=? AND (f.office_project_id IS NULL OR EXISTS (
                    SELECT 1 FROM office_project_memberships m WHERE m.project_id=f.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage'))))
            )");
        $q->execute([...$cashArgs,...array_fill(0,6,$this->actor)]);
        $cash=[];$receipts=[];$allowed=array_fill_keys($refs,true);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            // Exact byte reference, not a match inferred by DB collation.
            $ref=(string)$row['bank_reference'];$base=self::groupKey($ref,$allowed);if($base!==null)$cash[$base][$ref][]=$row;
        }
        $q=$this->db->prepare("SELECT r.evidence_reference,r.invoice_id,r.amount_cents,r.receipt_date,i.status,i.gross_cents,i.paid_cents
            FROM office_finance_sales_receipt r JOIN office_finance_sales_invoice i ON i.id=r.invoice_id
            WHERE $receiptWhere AND ((i.office_project_id IS NULL AND i.operator_id=?) OR EXISTS (
            SELECT 1 FROM office_project_memberships m WHERE m.project_id=i.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))");
        $q->execute([...$receiptArgs,$this->actor,$this->actor]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $ref=(string)$row['evidence_reference'];$base=self::groupKey($ref,$allowed);if($base!==null)$receipts[$base][$ref][]=$row;
        }
        // Occupancy only: compare exact scoped row counts, without disclosing any private
        // target or amount. A hidden leg cannot make the bank mutation falsely orange/green.
        $occupied=[];
        foreach([['office_finance_cash_records','bank_reference'],['office_finance_sales_receipt','evidence_reference']] as [$table,$column]){
            [$where,$args]=$this->refWhere($column,$refs);
            $q=$this->db->prepare("SELECT $column FROM $table WHERE $where");$q->execute($args);
            foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){$base=self::groupKey((string)$raw,$allowed);if($base!==null)$occupied[$base]=($occupied[$base]??0)+1;}
        }
        return [$cash,$receipts,$occupied];
    }

    private static function classify(array $m,array $cash,array $receipts): string
    {
        if(!$cash&&!$receipts)return self::ABSENT;
        if(count($cash)>1||count($receipts)>1)return self::DIFFERENT;
        $c=$cash[0]??null;$r=$receipts[0]??null;
        $cents=abs($m['cents']);$incoming=$m['cents']>0;$date=$m['date'];
        if($r!==null&&(!$incoming||(int)$r['amount_cents']!==$cents||$r['receipt_date']!==$date
            ||!in_array($r['status'],['sent','reminder_sending','reconciliation_required'],true)))return self::DIFFERENT;
        if($c===null)return self::RECEIPT_ONLY;
        if((int)$c['amount_cents']!==$cents||$c['payment_date']!==$date
            ||!in_array($c['account_bucket'],['regular','g'],true))return self::DIFFERENT;
        switch($c['entity_type']){
            case 'sale':
                // FinanceCenter stores one cash record plus the same native sales receipt.
                // Two unrelated records using this reference are never counted as one.
                return $incoming&&$r!==null&&(string)$c['entity_id']===(string)$r['invoice_id']
                    &&in_array($c['sale_status'],['sent','reminder_sending','reconciliation_required'],true)?self::EXACT:self::DIFFERENT;
            case 'expense':
                return !$incoming&&$r===null&&$c['expense_status']==='booked'?self::EXACT:self::DIFFERENT;
            case 'plan_in':
            case 'plan_out':
                // A cash-only settlement is a valid bank allocation, not an invoice or VAT booking.
                return $r===null&&$incoming===($c['entity_type']==='plan_in')
                    &&$c['plan_direction']===($incoming?'in':'out')
                    &&$c['plan_bucket']===$c['account_bucket']
                    &&(int)$c['plan_paid']>=$cents&&(int)$c['plan_paid']<=(int)$c['plan_total']
                    &&in_array($c['plan_status'],['planned','settled'],true)?self::EXACT:self::DIFFERENT;
            default:return self::DIFFERENT;
        }
    }
}
