<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
use Brebo\Office\Finance\Center\Amounts;
use Brebo\Office\Finance\Center\Ledger;
use Brebo\Office\Finance\Center\Planning;

require_once __DIR__.'/OfficeFinanceAccess.php';
require_once __DIR__.'/OfficeBankReferenceCheck.php';
require_once __DIR__.'/Center/Ledger.php';
require_once __DIR__.'/Center/Planning.php';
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
    public function review(array $snapshot,array $checked,string $ref,array $suggestions=[],?array $selectedDocument=null): array {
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
                'editable'=>is_string($row['next_reference']??null)&&$access->allows('draft_edit'),'options'=>[],'plan_options'=>[],'suggestions'=>$suggestions,'selected_document'=>$selectedDocument];
            if($review['editable']){
                $review['options']=$this->options($type,$review['remaining_cents'],$date);
                $review['plan_options']=$this->planOptions($type==='sale'?'in':'out',$review['remaining_cents']);
                $rank=[];foreach($suggestions as $i=>$suggestion)if($suggestion['type']===$type)$rank[$suggestion['id']]=$i;
                usort($review['options'],static fn($a,$b)=>($rank[$a['id']]??999)<=>($rank[$b['id']]??999));
            }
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

    private function planOptions(string $direction,int $remaining): array {
        $q=$this->db->prepare("SELECT f.id,f.description AS label,f.account_bucket,f.amount_cents-f.paid_cents AS remaining FROM office_finance_cash_plan f
            WHERE f.operator_id=? AND f.direction=? AND f.status='planned' AND f.paid_cents>=0 AND f.amount_cents-f.paid_cents>0
            AND (f.office_project_id IS NULL OR EXISTS (SELECT 1 FROM office_project_memberships m WHERE m.project_id=f.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))
            ORDER BY CASE WHEN f.amount_cents-f.paid_cents=? THEN 0 ELSE 1 END,f.due_date,f.id LIMIT ".self::LIMIT);
        $q->bindValue(1,$this->actor,PDO::PARAM_STR);$q->bindValue(2,$direction,PDO::PARAM_STR);$q->bindValue(3,$this->actor,PDO::PARAM_STR);$q->bindValue(4,$remaining,PDO::PARAM_INT);$q->execute();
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
        if(!is_string($bucket)||!in_array($bucket,['regular','g'],true))throw new \InvalidArgumentException('Kies een rekeningsoort.');
        $direction=$review['type']==='sale'?'in':'out';$planning=new Planning($this->db,$this->actor);
        $kind=$input['link_kind']??'existing';
        if($kind==='cash'){
            $reason=$input['cash_reason']??null;$note=$input['cash_description']??null;
            if(!is_string($reason)||!is_string($note))throw new \InvalidArgumentException('Kies een kaspost en omschrijving.');
            $planning->bookBankMovement($direction,$bucket,$cents,$review['date'],$review['next_reference'],$reason,$note,$today);return;
        }
        if($kind!=='existing'||!is_string($choice))throw new \InvalidArgumentException('Kies een factuur of kaspost.');
        foreach($review['plan_options']??[] as $plan)if($choice==='plan:'.$plan['id'].':'.$plan['remaining']){
            if($bucket!==$plan['account_bucket']||$cents>(int)$plan['remaining'])throw new \DomainException('De kaspost heeft een ander openstaand bedrag of rekeningsoort.');
            $planning->settle(Amounts::id($plan['id']),Amounts::decimal($cents),$review['date'],$review['next_reference'],$today,
              ['direction'=>$direction,'bucket'=>$bucket,'remaining_cents'=>(int)$plan['remaining']]);return;
        }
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
                $url=match($target['type']){'sale'=>'/office-test/finance/verkoop?id='.$target['id'],'expense'=>'/office-test/finance/administratie?tab=purchases&amp;posting='.$target['id'],default=>'/office-test/finance/administratie?tab=planning'};
                $label=match($target['type']){'sale'=>'Gekoppelde verkoopfactuur','expense'=>'Gekoppelde inkoop- of kostenboeking',default=>'Kaspost: '.($target['label']??'Zonder factuur')};
                $h.='<li><a href="'.$url.'">'.$e($label).'</a> · '.$e(Amounts::money($target['cents'])).'</li>';
            }
            $h.='</ul>';
        }
        if(isset($r['error']))$h.='<p role="alert">'.$e($r['error']).'</p>';
        if($r['suggestions']){
            $h.='<h4>Mogelijke koppelingen</h4><ul>';
            foreach($r['suggestions'] as $candidate)$h.='<li><a href="'.$e($candidate['url']).'">'.$e($candidate['label']).'</a> · '.$e(Amounts::money($candidate['remaining'])).' · '.$e(implode(', ',$candidate['reasons'])).($candidate['bookable']?'':' · Eerst controleren/boeken').'</li>';
            $h.='</ul><p class="muted">Voorstellen zijn geen bevestigde koppelingen.</p>';
        }
        if($r['editable']){
            $begin='<form method="post" action="/office-test/finance/betaalcentrum#bank-link"><input type="hidden" name="action" value="bank_link"><input type="hidden" name="csrf" value="'.$e($r['csrf']).'"><input type="hidden" name="bank_ref" value="'.$e($r['reference']).'"><input type="hidden" name="expected_remaining" value="'.$e($r['remaining_cents']).'">';
            $fields='<label>Deelbedrag<input name="allocation_amount" type="number" step="0.01" min="0.01" max="'.$e(Amounts::decimal($r['remaining_cents'])).'" value="'.$e(Amounts::decimal($r['remaining_cents'])).'" required></label><label>Rekeningsoort<select name="bucket" required><option value="">Kies rekeningsoort</option><option value="regular">Gewone rekening</option><option value="g">G-rekening</option></select></label><label><input type="checkbox" name="confirmed" value="yes" required> Ik heb de bestemming, datum en het deelbedrag gecontroleerd.</label>';
            if($r['options']||$r['plan_options']){
                $h.='<h4>Bestaande factuur of kaspost</h4>'.$begin.'<input type="hidden" name="link_kind" value="existing"><label>Bestemming<select required name="invoice"><option value="">Kies factuur of kaspost</option>';
                if($r['options']){$h.='<optgroup label="'.($r['type']==='sale'?'Verkoopfacturen':'Inkoopfacturen, bonnen en kostenboekingen').'">';
                    foreach($r['options'] as $o){
                        $selected=($r['selected_document']['type']??null)===$r['type']&&($r['selected_document']['id']??null)===(int)$o['id'];
                        $h.='<option value="'.$e($o['id'].':'.$o['revision']).'"'.($selected?' selected':'').'>'.$e($o['label']).' · Openstaand '.$e(Amounts::money((int)$o['remaining'])).'</option>';
                    }
                    $h.='</optgroup>';}
                if($r['plan_options']){$h.='<optgroup label="Bestaande kasposten">';
                    foreach($r['plan_options'] as $o)$h.='<option value="'.$e('plan:'.$o['id'].':'.$o['remaining']).'">'.$e($o['label']).' · '.$e($o['account_bucket']==='g'?'G-rekening':'Gewone rekening').' · Openstaand '.$e(Amounts::money((int)$o['remaining'])).'</option>';
                    $h.='</optgroup>';}
                $h.='</select></label>'.$fields.'<button type="submit">Deelbedrag koppelen</button></form>';
            }else $h.='<p>Geen passende openstaande factuur of kaspost binnen je rechten.</p>';
            $h.='<details><summary>Koppelen zonder factuur</summary>'.$begin.'<input type="hidden" name="link_kind" value="cash"><label>Soort kaspost<select name="cash_reason" required><option value="">Kies bestemming</option>';
            foreach(Planning::BANK_REASONS as $key=>$label)$h.='<option value="'.$e($key).'">'.$e($label).'</option>';
            $h.='</select></label><label>Omschrijving<input name="cash_description" maxlength="200" required></label>'.$fields.'<button type="submit">Kaspost koppelen</button><p class="muted">Registreert alleen een werkelijk ontvangen of betaald bedrag. Geen factuur, btw-, omzet- of kostenboeking; geen bankopdracht.</p></form></details><p class="muted">Het resterende bankbedrag kan aan een volgende bestemming worden gekoppeld.</p>';
        }
        elseif($r['payment_state']==='paid')$h.='<p>Volledig gekoppeld.</p>';
        elseif($r['payment_state']==='partially_paid')$h.='<p>Gedeeltelijk gekoppeld. Deze registratie kan niet verder worden uitgebreid binnen je rechten of zonder controle.</p>';
        else $h.='<p>Deze mutatie kan niet opnieuw worden geregistreerd of je hebt geen bewerkrecht.</p>';
        return $h.'<p><a href="/office-test/finance/betaalcentrum">Sluiten</a></p></section>';
    }
}
