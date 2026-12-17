<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
use Brebo\Office\Finance\Center\Amounts;
use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/OfficeFinanceAccess.php';
require_once __DIR__.'/OfficeBankReferenceCheck.php';
require_once __DIR__.'/Center/Ledger.php';
require_once dirname(__DIR__).'/Sales/OfficeSalesService.php';

/** Review only the current authenticated bank projection; use the original ledger for writes. */
final class OfficeBankMutationLink {
    private const LIMIT=200;
    public function __construct(private readonly PDO $db,private readonly string $actor){}

    private function access(): OfficeFinanceAccess {
        $access=new OfficeFinanceAccess($this->db,$this->actor);
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_FINANCE_CENTER_ENABLED')!=='enabled'
            ||getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED')!=='enabled'||!$access->allowsBankRead())
            throw new \DomainException('Geen bankinzage.');
        return $access;
    }

    /** The caller supplies only the freshly server-fetched snapshot and its authorized exact check. */
    public function review(array $snapshot,array $checked,string $ref): array {
        $access=$this->access();
        if(!preg_match('/^moneybird:[A-Za-z0-9_-]{1,55}:[A-Za-z0-9_-]{1,55}$/D',$ref))throw new \OutOfBoundsException();
        foreach(array_values(array_slice($snapshot['transactions']??[],0,OfficeBankReferenceCheck::LIMIT)) as $i=>$tx){
            $row=$checked['rows'][$i]??null;
            if(($tx['transaction_id']??null)!==$ref||($row['reference']??null)!==$ref||!is_array($row['mutation']??null))continue;
            $m=$row['mutation'];$cents=$m['cents']??null;$date=$m['date']??null;
            if(!is_int($cents)||$cents===0||!is_string($date))throw new \OutOfBoundsException();
            Amounts::date($date);
            $type=$cents>0?'sale':'expense';
            $review=['reference'=>$ref,'date'=>$date,'cents'=>$cents,'description'=>(string)($tx['description']??''),
                'type'=>$type,'status'=>$row['status'],'target'=>$row['target']??null,'payment_state'=>$row['payment_state']??null,
                'allocated_cents'=>$row['allocated_cents']??null,'remaining_cents'=>$row['remaining_cents']??null,
                'targets'=>$row['targets']??[],'next_reference'=>$row['next_reference']??null,
                'editable'=>is_string($row['next_reference']??null)&&$access->allows('draft_edit'),'options'=>[]];
            if($review['editable'])$review['options']=$this->options($type,$review['remaining_cents'],$date);
            return $review;
        }
        throw new \OutOfBoundsException('Mutatie niet beschikbaar.');
    }

    private function options(string $type,int $cents,string $date): array {
        if($type==='expense'){
            $scope=(new Ledger($this->db,$this->actor))->scope();
            $sql="SELECT p.id,p.revision,p.document_ref AS label,p.gross_cents-p.paid_cents AS remaining FROM office_finance_postings p
                WHERE p.status='booked' AND p.cash_due=1 AND p.paid_cents>=0 AND p.gross_cents-p.paid_cents>0
                AND p.booking_date<=? AND EXISTS (SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id)
                AND NOT EXISTS (SELECT 1 FROM office_finance_posting_lines l WHERE l.posting_id=p.id AND NOT $scope)
                ORDER BY CASE WHEN p.gross_cents-p.paid_cents=? THEN 0 ELSE 1 END,p.booking_date DESC,p.id DESC LIMIT ".self::LIMIT;
            $args=[$date,$this->actor,$this->actor,$cents];
        }else{
            $sql="SELECT i.id,i.revision,i.invoice_number AS label,i.gross_cents-i.paid_cents AS remaining FROM office_finance_sales_invoice i
                WHERE i.status='sent' AND i.invoice_number IS NOT NULL AND i.invoice_number<>'' AND i.paid_cents>=0 AND i.gross_cents-i.paid_cents>0
                AND i.invoice_date<=? AND ((i.office_project_id IS NULL AND i.operator_id=?) OR EXISTS (
                SELECT 1 FROM office_project_memberships m WHERE m.project_id=i.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))
                ORDER BY CASE WHEN i.gross_cents-i.paid_cents=? THEN 0 ELSE 1 END,i.invoice_date DESC,i.id DESC LIMIT ".self::LIMIT;
            $args=[$date,$this->actor,$this->actor,$cents];
        }
        $q=$this->db->prepare($sql);
        foreach($args as $i=>$arg)$q->bindValue($i+1,$arg,is_int($arg)?PDO::PARAM_INT:PDO::PARAM_STR);
        $q->execute();
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** No new transfer or external write: register an explicitly allocated part of the observed amount via the existing ledger. */
    public function confirm(array $review,array $input,string $today): void {
        if(!$this->access()->allows('draft_edit')||($review['editable']??false)!==true||!is_string($review['next_reference']??null)
            ||($input['confirmed']??null)!=='yes')throw new \DomainException('Koppeling niet toegestaan.');
        $choice=$input['invoice']??null;$bucket=$input['bucket']??null;
        $amount=$input['allocation_amount']??null;
        if(!is_string($amount)||!is_int($review['remaining_cents'])
            ||($input['expected_remaining']??null)!==(string)$review['remaining_cents'])throw new \DomainException('De betaalstand is gewijzigd; controleer opnieuw.');
        $cents=Amounts::cents($amount);
        if($cents<=0||$cents>$review['remaining_cents'])throw new \DomainException('Deelbedrag overschrijdt het resterende bankbedrag.');
        if(!is_string($choice)||!is_string($bucket)||!in_array($bucket,['regular','g'],true))throw new \InvalidArgumentException('Kies een factuur en rekeningsoort.');
        $selected=null;
        foreach($review['options'] as $option)if($choice===$option['id'].':'.$option['revision']){$selected=$option;break;}
        if($selected===null||$cents>(int)$selected['remaining'])throw new \DomainException('De gekozen factuur is gewijzigd of het deelbedrag is te hoog.');
        (new Ledger($this->db,$this->actor))->payment($review['type'],Amounts::id($selected['id']),Amounts::id($selected['revision']),
            Amounts::decimal($cents),$review['date'],$review['next_reference'],$bucket,$today,true);
    }

    private static function e(mixed $v): string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}

    public static function render(array $r): string {
        $e=self::e(...);
        $h='<section id="bank-link" class="office-bank-link-review" aria-label="Bankmutatie koppelen"><h3>Bankmutatie koppelen</h3><dl><dt>Datum</dt><dd>'.$e($r['date']).'</dd><dt>Bedrag</dt><dd>'.$e(Amounts::money($r['cents'])).'</dd><dt>Omschrijving</dt><dd>'.$e($r['description']).'</dd></dl>';
        if(is_int($r['allocated_cents'])&&is_int($r['remaining_cents']))
            $h.='<p><strong>Gekoppeld: '.$e(Amounts::money($r['allocated_cents'])).' · Nog te koppelen: '.$e(Amounts::money($r['remaining_cents'])).'</strong></p>';
        if($r['targets']){
            $h.='<ul>';
            foreach($r['targets'] as $target){
                $url=$target['type']==='sale'?'/office-test/finance/verkoop?id='.$target['id']:'/office-test/finance/administratie?tab=purchases&amp;posting='.$target['id'];
                $h.='<li><a href="'.$url.'">Gekoppelde '.$e($target['type']==='sale'?'verkoopfactuur':'inkoopboeking').'</a> · '.$e(Amounts::money($target['cents'])).'</li>';
            }
            $h.='</ul>';
        }
        if(isset($r['error']))$h.='<p role="alert">'.$e($r['error']).'</p>';
        if($r['editable']&&$r['options']){
            $h.='<form method="post" action="/office-test/finance/betaalcentrum#bank-link"><input type="hidden" name="action" value="bank_link"><input type="hidden" name="csrf" value="'.$e($r['csrf']).'"><input type="hidden" name="bank_ref" value="'.$e($r['reference']).'"><label>'.($r['type']==='sale'?'Verkoopfactuur':'Inkoopboeking').'<select required name="invoice"><option value="">Kies factuur</option>';
            foreach($r['options'] as $o)$h.='<option value="'.$e($o['id'].':'.$o['revision']).'">'.$e($o['label']).' · Openstaand '.$e(Amounts::money((int)$o['remaining'])).'</option>';
            $h.='</select></label><input type="hidden" name="expected_remaining" value="'.$e($r['remaining_cents']).'"><label>Deelbedrag voor deze factuur<input name="allocation_amount" type="number" step="0.01" min="0.01" max="'.$e(Amounts::decimal($r['remaining_cents'])).'" value="'.$e(Amounts::decimal($r['remaining_cents'])).'" required></label><label>Rekeningsoort<select name="bucket" required><option value="">Kies rekeningsoort</option><option value="regular">Gewone rekening</option><option value="g">G-rekening</option></select></label><label><input type="checkbox" name="confirmed" value="yes" required> Ik heb de factuur, datum en het toegewezen deelbedrag gecontroleerd.</label><button type="submit">Deelbedrag koppelen</button><p class="muted">Verwerkt het toegewezen deel van een bestaande bankbetaling. Resterend bedrag kan aan een volgende factuur worden gekoppeld. Er wordt geen betaling uitgevoerd.</p></form>';
        }elseif($r['editable'])$h.='<p>Geen passende openstaande factuur binnen je rechten. Maximaal 200 passende facturen, exacte bedragen eerst.</p>';
        elseif($r['payment_state']==='paid')$h.='<p>Volledig gekoppeld.</p>';
        elseif($r['payment_state']==='partially_paid')$h.='<p>Gedeeltelijk gekoppeld. Deze registratie kan niet verder worden uitgebreid binnen je rechten of zonder controle.</p>';
        else $h.='<p>Deze mutatie kan niet opnieuw worden geregistreerd of je hebt geen bewerkrecht.</p>';
        return $h.'<p><a href="/office-test/finance/betaalcentrum">Sluiten</a></p></section>';
    }
}
