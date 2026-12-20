<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;
require_once __DIR__.'/Center/Amounts.php';

/** Safe read-only bank panel: no inferred balances or confirmed payments. */
final class OfficeFinanceBankPanel {
  private static function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
  /** Format provider decimals for display without rounding or floating point. */
  private static function amount(mixed $value,mixed $currency): ?string {
    if(!is_string($value)||!is_string($currency)||!preg_match('/^[A-Z]{3}$/D',$currency)
      ||!preg_match('/^(-?)(\d+)(?:\.(\d{1,4}))?$/D',$value,$parts))return null;
    $whole=preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $parts[2]);
    $fraction=str_pad(rtrim($parts[3]??'','0'),2,'0');
    return $parts[1].($currency==='EUR'?'€':$currency).' '.$whole.','.$fraction;
  }
  public static function render(?array $snapshot,?array $referenceCheck=null,?array $linkReview=null,?string $nonce=null,?array $matches=null): string {
    $html = '<section aria-label="Bankgegevens"><h2>Bankgegevens</h2>';
    if ($snapshot === null) {
      return $html . '<p>Bankgegevens nog niet verbonden. Geen saldo beschikbaar.</p></section>';
    }
    if (($snapshot['provider'] ?? null) !== 'moneybird' || ($snapshot['balances_available'] ?? null) !== false) {
      throw new \InvalidArgumentException('Unverified bank snapshot');
    }
    $html .= '<p class="muted">Bankgegevens alleen-lezen · Geen live banksaldo · Geen automatische betalingsbevestiging.</p>';
    $period=match($snapshot['period']??null){'this_month'=>'Deze maand','this_week'=>'Deze week (beperkte periode)',default=>'Periode niet vastgesteld'};
    $html.='<p>Periode bankmutaties: '.self::e($period).'.</p>';
    if($referenceCheck!==null)$html.='<p>Office-controle op exact dezelfde bankreferentie, bedrag, richting en datum, uitsluitend binnen jouw financiële rechten. De kleur toont welk deel van het bankbedrag aantoonbaar aan Office-facturen of kasposten is gekoppeld. Ook verzamelbetalingen kunnen over meerdere bestemmingen worden verdeeld. Geen automatische boeking of volledige bankdekking.</p><p><a href="/office-test/finance/administratie?tab=payments">Ontvangsten controleren</a> · <a href="/office-test/finance/administratie?tab=purchases">Uitgaande betalingen controleren</a></p>';
    $html .= '<h3>Bankrekeningen</h3><div class="table"><table><thead><tr><th>Rekening</th><th>Identificatie</th><th>Valuta</th><th>Boeksaldo deze maand</th></tr></thead><tbody>';
    $bookBalances=[];$report=$snapshot['booked_balances']??null;
    $retrievedAt=null;
    if(is_array($report)&&($report['source']??null)==='moneybird_bank_balance_report'
        &&($report['period']??null)==='this_month'&&is_array($report['accounts']??null)){
      foreach($report['accounts'] as $row){
        $id=is_array($row)?($row['financial_account_id']??null):null;
        $amount=is_array($row)?($row['amount']??null):null;
        if(!is_string($id)||isset($bookBalances[$id])||!is_string($amount)
            ||!preg_match('/^-?\d{1,10}(?:\.\d{1,4})?$/D',$amount)){
          $bookBalances=[];break;
        }
        $bookBalances[$id]=$amount;
      }
      $stamp=$report['retrieved_at']??null;
      $date=is_string($stamp)?\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s.v\\Z',$stamp,new \DateTimeZone('UTC')):false;
      if($date!==false&&$date->format('Y-m-d\\TH:i:s.v\\Z')===$stamp)
        $retrievedAt=$date->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i');
      else $bookBalances=[];
    }
    foreach (($snapshot['accounts'] ?? []) as $account) {
      $bookBalance=self::amount($bookBalances[$account['id']??'']??null,$account['currency']??null);
      $html .= '<tr><td>'.self::e($account['name'] ?? '').'</td><td>'.self::e($account['identifier'] ?? '').'</td><td>'.self::e($account['currency'] ?? '').'</td><td>'.self::e($bookBalance??'Niet beschikbaar').'</td></tr>';
    }
    $html .= '</tbody></table></div><p class="muted">Boeksaldo: stand volgens de administratie aan het einde van deze maand; kan afwijken van de werkelijke bankstand.'
      .($bookBalances&&$retrievedAt!==null?' Opgevraagd: '.self::e($retrievedAt).'.':'').'</p><h3>Bankmutaties</h3>';
    if($referenceCheck!==null){
      $counts=array_fill_keys(['exact','receipt_only','partially_allocated','no_visible_reference','different','not_verifiable'],0);
      foreach($referenceCheck['rows']??[] as $row)if(is_array($row)&&isset($counts[$row['status']??'']))$counts[$row['status']]++;
      $html.='<p role="status">Getoonde mutaties: '.$counts['exact'].' overeenkomstig · '.$counts['receipt_only'].' ontvangst zonder rekeningsoort · '.$counts['partially_allocated'].' gedeeltelijk gekoppeld · '.$counts['no_visible_reference'].' zonder zichtbare registratie · '.$counts['different'].' afwijkend · '.$counts['not_verifiable'].' niet controleerbaar.</p>';
    }
    if($matches!==null)$html.='<p class="muted">Zoekvoorstellen: maximaal 500 toegankelijke documenten per soort, binnen de opgehaalde bankperiode. Bevestig iedere koppeling zelf.</p>';
    if($matches!==null&&is_array($matches['selected']??null)){
      $d=$matches['selected'];$html.='<section id="bank-matches" aria-label="Bankmutaties zoeken"><h3>Bankmutaties bij '.self::e($d['label']).'</h3>';
      if(!$matches['reverse'])$html.='<p>Geen bestaande of mogelijke koppeling in de opgehaalde bankperiode.</p>';
      else{
        $html.='<ul>';
        foreach($matches['reverse'] as $m){
          $url='/office-test/finance/betaalcentrum?bank_ref='.rawurlencode($m['reference']).'&amp;match_type='.rawurlencode($d['type']).'&amp;match_id='.$d['id'].'#bank-link';
          $html.='<li><a href="'.$url.'">'.self::e($m['date']).' · '.self::e(\Brebo\Office\Finance\Center\Amounts::money($m['cents'])).'</a> · '.self::e(implode(', ',$m['reasons'])).($m['linked']>0?' · Gekoppeld: '.self::e(\Brebo\Office\Finance\Center\Amounts::money($m['linked'])):'').'</li>';
        }
        $html.='</ul>';
      }
      $html.='<p><a href="/office-test/finance/betaalcentrum">Alle bankmutaties</a></p></section>';
    }
    if($linkReview!==null)$html.=OfficeBankMutationLink::render($linkReview);
    if($referenceCheck!==null)$html.='<p class="office-bank-legend"><span class="office-bank-paid">Volledig gekoppeld</span> <span class="office-bank-partial">Gedeeltelijk gekoppeld</span> · Dubbelklik op een controleerbare regel of kies Koppelen.</p>';
    $html .= '<div class="table office-bank-transactions"><table><thead><tr><th scope="col" class="office-bank-date">Datum</th><th scope="col" class="office-bank-amount">Bedrag</th><th scope="col">Omschrijving</th><th scope="col" class="office-bank-reference">Office-bankreferentie</th><th scope="col" class="office-bank-control">Controle</th></tr></thead><tbody>';
    $labels=[
      'exact'=>'Zichtbare registratie komt overeen',
      'receipt_only'=>'Ontvangst komt overeen; rekeningsoort niet vastgesteld',
      'no_visible_reference'=>'Geen zichtbare koppeling',
      'partially_allocated'=>'Nog te koppelen',
      'different'=>'Afwijkende registratie; controleren',
      'not_verifiable'=>'Niet controleerbaar',
    ];
    foreach (array_values(array_slice($snapshot['transactions'] ?? [],0,100)) as $index=>$transaction) {
      $row=$referenceCheck['rows'][$index]??null;
      $ref=is_array($row)&&is_string($row['reference']??null)&&($row['reference']===($transaction['transaction_id']??null))?$row['reference']:'';
      $label=is_array($row)&&isset($labels[$row['status']??''])&&($ref!==''||$row['status']==='not_verifiable')?$labels[$row['status']]:'Niet geverifieerd';
      $link='';
      $target=$row['target']??null;
      if($ref!==''&&is_array($target)&&is_int($target['id']??null)&&$target['id']>0){
        if(in_array($row['status'],['exact','receipt_only','partially_allocated'],true)&&($target['type']??null)==='sale')
          $link=' <a href="/office-test/finance/verkoop?id='.$target['id'].'">Verkoopfactuur openen</a>';
        elseif(in_array($row['status'],['exact','partially_allocated'],true)&&($target['type']??null)==='expense')
          $link=' <a href="/office-test/finance/administratie?tab=purchases&amp;posting='.$target['id'].'">Boeking openen</a>';
      }
      $verified=$ref!==''&&in_array($row['status']??null,['exact','receipt_only','partially_allocated'],true);
      $state=$verified?($row['payment_state']??''):'';
      $tone=match($state){'paid'=>'office-bank-paid','partially_paid'=>'office-bank-partial',default=>''};
      $statusText=match($state){'paid'=>'Volledig gekoppeld','partially_paid'=>'Gedeeltelijk gekoppeld',default=>''};
      $linkUrl=$ref!==''&&is_array($row['mutation']??null)?'/office-test/finance/betaalcentrum?bank_ref='.rawurlencode($ref).'#bank-link':'';
      $action=$linkUrl!==''?'<br><a class="office-bank-link" href="'.self::e($linkUrl).'">'.(is_string($row['next_reference']??null)?'Koppelen':($verified?'Koppeling bekijken':'Controle bekijken')).'</a>':'';
      $suggestion=$matches['suggestions'][$ref][0]??null;
      $proposal=is_array($suggestion)?'<br><small>Voorstel: '.self::e($suggestion['label']).' · '.self::e(implode(', ',$suggestion['reasons'])).($suggestion['bookable']?'':' · Eerst controleren').'</small>':'';
      $remaining=($state==='partially_paid'&&is_int($row['remaining_cents']??null))?' · '.\Brebo\Office\Finance\Center\Amounts::money($row['remaining_cents']):'';
      $html .= '<tr'.($tone!==''?' class="'.$tone.'"':'').($linkUrl!==''?' data-bank-link="'.self::e($linkUrl).'"':'').'><td class="office-bank-date">'.self::e($transaction['booking_date'] ?? '').'</td><td class="office-bank-amount">'.self::e(self::amount($transaction['amount']??null,$transaction['currency']??null)??'Niet beschikbaar').'</td><td>'.self::e($transaction['description'] ?? '').'</td><td>'.($ref===''?'—':'<code>'.self::e(str_starts_with($ref,'moneybird:')?substr($ref,10):$ref).'</code>').'</td><td>'.($statusText!==''?'<strong>'.self::e($statusText).'</strong><br>':'').self::e($label.$remaining).$link.$action.$proposal.'</td></tr>';
    }
    $html.='</tbody></table></div><p>Maximaal 100 aangeleverde mutaties getoond. Dit is geen volledige bankreconciliatie.</p></section>';
    if($nonce!==null&&$referenceCheck!==null)$html.='<script nonce="'.self::e($nonce).'">document.querySelector(".office-bank-transactions")?.addEventListener("dblclick",function(event){if(event.target.closest("a,button,input,select"))return;const row=event.target.closest("tr[data-bank-link]");if(row)location.assign(row.dataset.bankLink);});</script>';
    return $html;
  }
}
