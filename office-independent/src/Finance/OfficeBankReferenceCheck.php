<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
use Brebo\Office\Finance\Center\Amounts;

require_once __DIR__.'/OfficeFinanceAccess.php';
require_once __DIR__.'/Center/Amounts.php';

/**
 * Read-only exact-reference check against existing Office cash and receipt records.
 * A matching reference is not an invoice allocation, bank account classification,
 * balance confirmation or authority to write a payment.
 */
final class OfficeBankReferenceCheck
{
    public const LIMIT=100;
    private const EXACT='exact';
    private const RECEIPT_ONLY='receipt_only';
    private const ABSENT='no_visible_reference';
    private const DIFFERENT='different';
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
        $cash=[];$receipts=[];
        if ($refs) {
            // Use one consistent read-only snapshot for cash and sales receipts.
            $own=!$this->db->inTransaction();
            if($own)$this->db->beginTransaction();
            try {
                [$cash,$receipts]=$this->records($refs);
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
            $status=self::classify($m,$c,$r);
            $result[$index]=['status'=>$status,'reference'=>$ref,'mutation'=>['cents'=>$m['cents'],'date'=>$m['date']]];
            // Only already-visible matched records get a link; unmatched and conflicting
            // rows never receive an entity identifier or inferred allocation.
            $target=null;
            if($status===self::EXACT&&in_array($c[0]['entity_type'],['sale','expense'],true))
                $target=['type'=>$c[0]['entity_type'],'id'=>filter_var($c[0]['entity_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])];
            elseif($status===self::RECEIPT_ONLY)
                $target=['type'=>'sale','id'=>filter_var($r[0]['invoice_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])];
            if($target!==null&&is_int($target['id'])){
                $result[$index]['target']=$target;
                $invoice=$target['type']==='sale'?($r[0]??null):($c[0]??null);
                $gross=filter_var($invoice['gross_cents']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $paid=filter_var($invoice['paid_cents']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $eligible=$target['type']==='sale'?in_array($invoice['status']??null,['sent','reminder_sending'],true):(int)($invoice['cash_due']??0)===1;
                // Colour the current total invoice position, not this single bank payment.
                if($eligible&&is_int($gross)&&is_int($paid)&&$paid>=abs($m['cents'])&&$paid<=$gross)
                    $result[$index]['payment_state']=$paid===$gross?'paid':'partially_paid';
            }
        }
        return ['rows'=>$result,'shown'=>count($rows),'limited'=>count($snapshot['transactions'])>self::LIMIT];
    }

    private function records(array $refs): array
    {
        $in=implode(',',array_fill(0,count($refs),'?'));
        // Same all-lines scope as the existing Ledger. Never reveal unrelated project IDs,
        // customer names, amounts or a partial invoice allocation in the bank projection.
        $q=$this->db->prepare("SELECT c.bank_reference,c.entity_type,c.entity_id,c.account_bucket,c.amount_cents,c.payment_date,
            p.status AS expense_status,p.gross_cents,p.paid_cents,p.cash_due,i.status AS sale_status,f.status AS plan_status,f.direction AS plan_direction,f.account_bucket AS plan_bucket
            FROM office_finance_cash_records c
            LEFT JOIN office_finance_postings p ON c.entity_type='expense' AND p.id=c.entity_id
            LEFT JOIN office_finance_sales_invoice i ON c.entity_type='sale' AND i.id=c.entity_id
            LEFT JOIN office_finance_cash_plan f ON c.entity_type IN ('plan_in','plan_out') AND f.id=c.entity_id
            WHERE c.bank_reference IN ($in) AND (
                (p.id IS NOT NULL AND EXISTS (SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id)
                 AND NOT EXISTS (SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id
                     AND NOT ((l.office_project_id IS NULL AND p.operator_id=?) OR EXISTS (
                         SELECT 1 FROM office_project_memberships m WHERE m.project_id=l.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))))
                OR (i.id IS NOT NULL AND ((i.office_project_id IS NULL AND i.operator_id=?) OR EXISTS (
                    SELECT 1 FROM office_project_memberships m WHERE m.project_id=i.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage'))))
                OR (f.id IS NOT NULL AND f.operator_id=? AND (f.office_project_id IS NULL OR EXISTS (
                    SELECT 1 FROM office_project_memberships m WHERE m.project_id=f.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage'))))
            )");
        $q->execute([...$refs,...array_fill(0,6,$this->actor)]);
        $cash=[];$receipts=[];$allowed=array_fill_keys($refs,true);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            // Exact byte reference, not a match inferred by DB collation.
            $ref=(string)$row['bank_reference'];if(isset($allowed[$ref]))$cash[$ref][]=$row;
        }
        $q=$this->db->prepare("SELECT r.evidence_reference,r.invoice_id,r.amount_cents,r.receipt_date,i.status,i.gross_cents,i.paid_cents
            FROM office_finance_sales_receipt r JOIN office_finance_sales_invoice i ON i.id=r.invoice_id
            WHERE r.evidence_reference IN ($in) AND ((i.office_project_id IS NULL AND i.operator_id=?) OR EXISTS (
            SELECT 1 FROM office_project_memberships m WHERE m.project_id=i.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))");
        $q->execute([...$refs,$this->actor,$this->actor]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $ref=(string)$row['evidence_reference'];if(isset($allowed[$ref]))$receipts[$ref][]=$row;
        }
        return [$cash,$receipts];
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
                // A planning settlement is not an invoice settlement.
                return $r===null&&$incoming===($c['entity_type']==='plan_in')
                    &&$c['plan_direction']===($incoming?'in':'out')
                    &&$c['plan_bucket']===$c['account_bucket']
                    &&in_array($c['plan_status'],['planned','settled'],true)?self::EXACT:self::DIFFERENT;
            default:return self::DIFFERENT;
        }
    }
}
