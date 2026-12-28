<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

/** Presentation of authorized native aggregates; no queries, provider calls or mutations. */
final class OfficeFinanceDashboard {
  private static function e(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
  private static function money(?int $v): string {if($v===null)return 'Niet beschikbaar';$sign=$v<0?'-':'';$n=abs($v);return $sign.'€ '.number_format(intdiv($n,100),0,',','.').','.sprintf('%02d',$n%100);}
  private static function metric(string $title,?int $value,string $note,string $tone,string $href,string $icon): string {
    return '<article class="fd-kpi fd-'.$tone.'"><div class="fd-kpi-top"><span>'.$title.'</span><span class="fd-icon" aria-hidden="true">'.$icon.'</span></div><strong>'.self::money($value).'</strong><p>'.self::e($note).'</p><a href="'.self::e($href).'">Bekijk details <span aria-hidden="true">↗</span></a></article>';
  }
  /** All EUR account balances must be present; transactions can never substitute for a balance. */
  public static function bankTotal(array $data): array {
    $unknown=[null,'Saldo niet beschikbaar. Bankgegevens nog niet verbonden of saldi niet aangeleverd.'];
    if(($data['bank_read_allowed']??false)!==true||($data['project']??null)!==null)return $unknown;
    $s=$data['bank_snapshot']??null;$report=is_array($s)?($s['booked_balances']??null):null;
    if(is_array($s)&&($s['provider']??'')==='moneybird'&&($s['period']??'')==='this_month'&&($s['balances_available']??null)===false&&is_array($report)&&($report['source']??'')==='moneybird_bank_balance_report'&&($report['period']??'')==='this_month'){
      $accounts=[];foreach($s['accounts']??[] as $a){$id=(string)($a['id']??'');if($id===''||isset($accounts[$id])||($a['currency']??'')!=='EUR')return [null,'Geen volledig EUR-totaal beschikbaar voor alle rekeningen.'];$accounts[$id]=true;}
      if(!$accounts)return $unknown;$sum=0;$seen=[];
      foreach($report['accounts']??[] as $a){$id=(string)($a['financial_account_id']??'');$v=$a['amount']??null;if(!isset($accounts[$id])||isset($seen[$id])||!is_string($v)||!preg_match('/^-?\d{1,10}(?:\.\d{1,4})?$/D',$v))return $unknown;$seen[$id]=true;$negative=str_starts_with($v,'-');[$whole,$part]=array_pad(explode('.',ltrim($v,'-')),2,'');$sum+=($negative?-1:1)*((int)$whole*10000+(int)str_pad($part,4,'0'));}
      if(count($seen)!==count($accounts))return [null,'Saldi zijn nog niet voor alle rekeningen aangeleverd.'];
      $stamp=(string)($report['retrieved_at']??'');if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D',$stamp))return $unknown;
      return [($sum<0?-1:1)*intdiv(abs($sum)+50,100),'Boekhoudkundig saldo Moneybird · opgevraagd '.(new \DateTimeImmutable($stamp))->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i').'. Inclusief G-rekeningen; geen bevestigd vrij beschikbaar saldo.'];
    }
    $opening=$data['sales_overview']['center']['opening']??null;
    if(is_array($opening)&&!empty($opening['accounts'])&&is_string($opening['balance_date']??null)){
      $sum=0;foreach($opening['accounts'] as $a)$sum+=(int)$a['balance_cents'];return [$sum,'Bevestigde saldostand per '.$opening['balance_date'].'. Inclusief G-rekeningen; geen actueel vrij beschikbaar saldo.'];
    }
    return $unknown;
  }
  private static function bars(array $rows,string $label): string {
    $max=1;foreach($rows as $r)if($r[1]!==null)$max=max($max,abs($r[1]));$h='<div class="fd-bars" role="img" aria-label="'.self::e($label).'">';
    foreach($rows as [$name,$value,$tone]){
      if ($value===null) {
        $h.='<div class="fd-bar-row"><div><span>'.self::e($name).'</span><strong>Nog niet bevestigd</strong></div></div>';
        continue;
      }
      $pct=100*abs($value)/$max;$h.='<div class="fd-bar-row"><div><span>'.self::e($name).'</span><strong>'.self::money($value).'</strong></div><svg class="fd-track" viewBox="0 0 100 9" preserveAspectRatio="none" aria-hidden="true"><rect class="fd-fill fd-'.$tone.'" width="'.number_format($pct,3,'.','').'" height="9" rx="1"></rect></svg></div>';}
    return $h.'</div>';
  }
  private static function monthly(array $center,string $today): string {
    if (!$center) return '<div class="fd-empty">Geen maandcijfers voor deze selectie.</div>';
    if (!isset($center['labor_cents'],$center['monthly']) || !is_array($center['monthly'])
        || ($center['valuation_stale']??false) || ($center['as_of']??null)!==$today) {
      return '<div class="fd-empty">Maandcijfers niet beschikbaar. Controleer de urenwaardering en peildatum.</div>';
    }
    $names=['jan','feb','mrt','apr','mei','jun','jul','aug','sep','okt','nov','dec'];
    $months=array_slice($center['monthly'],-6,null,true);
    $min=0;$max=0;
    foreach ($months as $key=>$row) {
      $months[$key]['name']=$names[(int)substr($key,5,2)-1];
      $min=min($min,$row['revenue'],$row['costs']);
      $max=max($max,$row['revenue'],$row['costs']);
    }
    if ($min===$max) return '<div class="fd-empty" id="fd-month-title">Geen netto omzet of geboekte kosten in deze maanden.</div>';
    $unit=155/($max-$min);
    $zero=190+$min*$unit;
    $h='<svg viewBox="0 0 660 240" role="img" aria-labelledby="fd-month-title fd-month-desc"><title id="fd-month-title">Omzet en geboekte kosten per maand</title><desc id="fd-month-desc">';foreach($months as $m)$h.=self::e($m['name'].': omzet '.self::money($m['revenue']).', geboekte kosten '.self::money($m['costs']).'. ');$h.='</desc>';
    foreach ([$max,($max+$min)/2,$min] as $tick) {
      $y=$zero-$tick*$unit;
      $h.='<line x1="105" y1="'.$y.'" x2="650" y2="'.$y.'" stroke="#e5ebf2"/><text x="95" y="'.($y+4).'" text-anchor="end">'.self::money((int)round($tick)).'</text>';
    }
    if ($min<0 && $max>0) $h.='<line x1="105" y1="'.$zero.'" x2="650" y2="'.$zero.'" stroke="currentColor"/>';
    $step=540/count($months);$i=0;
    foreach ($months as $m) {
      $x=120+$i*$step;$bar=min(28,$step/3);
      foreach (['revenue'=>'#2876db','costs'=>'#c48727'] as $key=>$color) {
        $height=abs($m[$key])*$unit;
        $y=$m[$key]<0 ? $zero : $zero-$height;
        $h.='<rect x="'.$x.'" y="'.$y.'" width="'.$bar.'" height="'.$height.'" rx="4" fill="'.$color.'"><title>'.self::e($m['name'].' · '.($key==='revenue'?'omzet':'geboekte kosten').' '.self::money($m[$key])).'</title></rect>';
        $x+=$bar+5;
      }
      $h.='<text x="'.(120+$i*$step+$bar).'" y="215" text-anchor="middle">'.$m['name'].'</text>';
      ++$i;
    }
    $h.='</svg><div class="fd-legend"><span><i class="fd-legend-blue"></i>Omzet</span><span><i class="fd-legend-amber"></i>Geboekte kosten</span></div><details><summary>Bedragen per maand</summary><div class="table"><table><thead><tr><th>Maand</th><th>Omzet</th><th>Geboekte kosten</th></tr></thead><tbody>';foreach($months as $key=>$m)$h.='<tr><td>'.$key.'</td><td>'.self::money($m['revenue']).'</td><td>'.self::money($m['costs']).'</td></tr>';return $h.'</tbody></table></div></details>';
  }
  private static function contracts(array $rows,string $sale): string {
    if (!$rows) return '';
    $h='<details class="fd-panel"><summary>Contractwaarde per project en contract · excl. btw</summary>'
      .'<p>Per vrijgegeven EUR-contract is het gefactureerde bedrag over alle jaren afgetrokken. Gekoppelde concepten en nog te kiezen termijnen vallen binnen dit bedrag. Tel ze er niet bij op.</p>'
      .'<div class="table" tabindex="0" role="region" aria-label="Contractbedragen"><table><thead><tr><th>Project</th><th>Contract</th><th>Aanneemsom</th><th>Gefactureerd</th>'
      .'<th>Resterend</th><th>Waarvan in concept</th><th>Selecteerbare termijnen</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      $project=(int)$row['project_id'];
      $h.='<tr><th scope="row"><a href="'.$sale.'?terms=1&amp;project_id='.$project.'">#'.$project.'</a></th><td>#'.(int)$row['contract_id'].'</td>';
      foreach (['amount','issued','remaining','draft','selectable'] as $key) $h.='<td>'.self::money($row[$key]).'</td>';
      $h.='</tr>';
    }
    return $h.'</tbody></table></div><p class="fd-note">Verkoop toont ook toekomstige termijnen. Controleer vóór facturatie de afgesproken voorwaarden. Een ontbrekend of afwijkend termijnschema vraagt controle.</p></details>';
  }

  public static function render(array $data,callable $url): string {
    $e=self::e(...);$s=$data['sales_overview']??[];$c=$s['center']??[];$available=($s['available']??false)===true;$today=$s['as_of']??gmdate('Y-m-d');$sale='/office-test/finance/verkoop';$admin='/office-test/finance/administratie';$bankAllowed=($data['bank_read_allowed']??false)===true&&($data['project']??null)===null;
    $h='<div class="fd" aria-label="Financiële stuurinformatie"><header class="fd-heading"><div><span class="fd-eyebrow">FINANCECENTER · BREBO OFFICE</span><h2>Financieel overzicht</h2><p>Van omzet naar resultaat. Van open facturen naar grip op geld.</p></div><div class="fd-period"><span class="fd-dot"></span>Stand '.$e($today).'</div></header>';
    if(getenv('OFFICE_FINANCE_PRESENTATION_MODE')==='enabled')return $h.'<section class="fd-panel"><h3>Presentatiemodus</h3><p>Financiële bedragen en grafieken zijn afgeschermd.</p></section></div>';
    $v=static fn(string $key):?int=>$available&&isset($s[$key])?(int)$s[$key]:null;$margin=isset($c['gross_margin_cents'])?(int)$c['gross_margin_cents']:null;$result=isset($c['operating_result_cents'])?(int)$c['operating_result_cents']:null;
    $h.='<div class="fd-kpis">';
    $h.=self::metric('Omzet YTD',$v('ytd_net_cents'),'Uitgegeven verkoopfacturen dit jaar · excl. btw','blue',$sale,'↗');
    $h.=self::metric('Brutomarge',$margin,$margin===null?'Kostengrondslag nog te bevestigen':'Omzet − directe kosten − arbeid · excl. btw',$margin===null?'neutral':($margin<0?'red':'green'),$admin.'?tab=review','◈');
    $h.=self::metric('Bedrijfsresultaat YTD',$result,$result===null?'Kosten en overhead nog te bevestigen':'Brutomarge − overhead · excl. btw',$result===null?'neutral':($result<0?'red':'green'),$admin.'?tab=review','≋');
    $h.=self::metric('Openstaande verkoopfacturen',$v('outstanding_gross_cents'),isset($s['overdue_gross_cents'])?'Waarvan vervallen: '.self::money((int)$s['overdue_gross_cents']).' · incl. btw':'Verzonden facturen minus ontvangsten · incl. btw','amber',$sale,'◷');
    $contractNote='Aanneemsom min gefactureerd · excl. btw. Inclusief gekoppelde concepten en toekomstige termijnen.';
    if ($v('unbilled_net_cents')===null) {
      $contractNote='Controleer de contractvrijgave en de koppeling van eerdere termijnfacturen.';
    } elseif (($s['draft_contract_count']??0)>0) {
      $contractNote.=' Conceptcontracten zijn uitgesloten.';
    }
    $termLink = $sale.'?terms=1';
    if ((int)($data['project']['office_project_id'] ?? 0) > 0) $termLink .= '&project_id='.(int)$data['project']['office_project_id'];
    $h.=self::metric('Resterende contractwaarde',$v('unbilled_net_cents'),$contractNote,'purple',$termLink,'▤');
    if($bankAllowed){[$total,$note]=self::bankTotal($data);$h.=self::metric('Totaal banksaldo',$total,$note,$total===null?'neutral':($total<0?'red':'teal'),$url('finance/betaalcentrum'),'◉');}
    $count=$v('draft_count');
    $conceptNote=$count===null ? 'Concepten nog niet beschikbaar' : $count.($count===1?' concept':' concepten').' · incl. btw · nog geen omzet';
    if ($count>0 && $v('draft_net_cents')!==null) $conceptNote.=' · '.self::money($v('draft_net_cents')).' excl. btw';
    $h.=self::metric('Conceptfacturen',$v('draft_gross_cents'),$conceptNote,'purple',$sale,'▤');
    $h.='</div>';
    if ($available && ($s['contracts_complete']??false)) $h.=self::contracts($s['contract_rows']??[],$sale);
    $h.='<div class="fd-chart-grid"><section class="fd-panel"><div class="fd-panel-head"><div><span class="fd-eyebrow">ONTWIKKELING</span><h3>Omzet & geboekte kosten</h3></div><span class="fd-tag">Excl. btw</span></div>'.self::monthly($c,$today)
      .'<p class="fd-note">Laatste maximaal zes maanden van dit jaar. Geboekte kosten bevatten directe kosten, gewaardeerde uren en overhead. Concepten tellen niet mee.</p>';
    $pending=[];
    if (($c['pending_purchase_count']??0)>0) $pending[]=(int)$c['pending_purchase_count'].($c['pending_purchase_count']===1?' inkoopconcept':' inkoopconcepten');
    if (($c['unpriced_hours_count']??0)>0) $pending[]=(int)$c['unpriced_hours_count'].($c['unpriced_hours_count']===1?' urenregistratie':' urenregistraties').' zonder waardering';
    if ($pending) $h.='<p class="fd-callout">De kosten zijn onvolledig. Nog te verwerken dit jaar · '.implode(' · ',$pending).'.</p>';
    $h.='</section>';
    $open=$v('outstanding_gross_cents');$late=$v('overdue_gross_cents');$h.='<section class="fd-panel"><div class="fd-panel-head"><div><span class="fd-eyebrow">DEBITEUREN</span><h3>Wat staat er nog open?</h3></div><span class="fd-tag">Incl. btw</span></div>';
    if($open!==null&&$late!==null){$notDue=max(0,$open-$late);$pct=$open>0?min(100,100*$late/$open):0;$h.='<div class="fd-donut-layout"><svg class="fd-donut" viewBox="0 0 140 140" role="img" aria-label="'.$e('Vervallen '.self::money($late).'; nog niet vervallen '.self::money($notDue)).'"><circle cx="70" cy="70" r="59" fill="none" stroke="'.($open===0?'#edf1f6':'#2876db').'" stroke-width="16"/><circle cx="70" cy="70" r="59" fill="none" stroke="#c14e56" stroke-width="16" stroke-dasharray="'.number_format(370.708*$pct/100,3,'.','').' 370.708" transform="rotate(-90 70 70)"/><text class="fd-donut-number" x="70" y="72" text-anchor="middle">'.($open===0?'0':number_format($pct,0,',','.').'%').'</text><text x="70" y="91" text-anchor="middle">vervallen</text></svg><div class="fd-donut-values"><p><i class="fd-legend-blue"></i>Nog niet vervallen<strong>'.self::money($notDue).'</strong></p><p><i class="fd-legend-red"></i>Vervallen verkoopfacturen<strong>'.self::money($late).'</strong></p></div></div>';
      $rows=[];foreach($s['ageing']??[] as $label=>$amount)$rows[]=[$label.' dagen',(int)$amount,'red'];$h.='<h4>Ouderdom vervallen facturen</h4>'.self::bars($rows,'Vervallen verkoopfacturen naar ouderdom');
    }else $h.='<div class="fd-empty">Vervallen verkoopfacturen en openstaande bedragen zijn nog niet beschikbaar.</div>';
    $h.='<a class="fd-link" href="'.$sale.'">Naar verkoopfacturen ↗</a></section></div>';
    $h.='<div class="fd-chart-grid"><section class="fd-panel"><div class="fd-panel-head"><div><span class="fd-eyebrow">VOORUITKIJKEN</span><h3>Liquiditeitsprognose</h3></div><span class="fd-tag">30 / 60 / 90 dagen</span></div>';
    $forecast=$bankAllowed?($c['forecast']??null):null;
    if($forecast){$rows=[];foreach([30,60,90] as $days){$f=$forecast['horizons'][$days]??null;if(!$f)continue;$n=(int)$f['ending']['regular'];$rows[]=[$days.' dagen · gewone rekeningen',$n,$n<0?'red':'teal'];}$h.=self::bars($rows,'Verwachte saldi gewone rekeningen').'<p class="fd-note">Bevestigde saldi plus geregistreerde betalingen en volledige betaalplanning. G-rekeningen blijven afzonderlijk.</p><details><summary>Bekijk G-rekeningprognose</summary>';foreach($forecast['horizons'] as $days=>$f)$h.='<p>'.(int)$days.' dagen: '.self::money((int)$f['ending']['g']).'</p>';$h.='</details>';
    }else{$rows=[];if($available)foreach([30,60,90] as $days)$rows[]=[$days.' dagen',(int)($s['receipts_by_days'][$days]??0),'blue'];$h.='<div class="fd-callout"><strong>Ontvangstenplanning</strong><p>Openstaande verkoopfacturen op vervaldatum. Cumulatief, inclusief achterstanden; nog geen volledig liquiditeitssaldo.</p></div>'.($available?self::bars($rows,'Ontvangstenplanning 30 60 en 90 dagen'):'<div class="fd-empty">30 dagen · 60 dagen · 90 dagen<br>Niet beschikbaar</div>');if($bankAllowed&&!empty($c['forecast_reasons'])){$h.='<details><summary>Wat ontbreekt nog voor de prognose?</summary><ul>';foreach(array_unique($c['forecast_reasons']) as $reason)$h.='<li>'.$e($reason).'</li>';$h.='</ul></details>';}}
    $h.='<a class="fd-link" href="'.$admin.'?tab=planning">Saldo en betaalplanning aanvullen ↗</a></section>';
    $h.='<section class="fd-panel"><div class="fd-panel-head"><div><span class="fd-eyebrow">RESULTAATOPBOUW</span><h3>Van omzet naar resultaat</h3></div><span class="fd-tag">YTD · excl. btw</span></div>';
    if($c){
      $rows=[['Omzet',(int)$c['revenue_cents'],'blue']];
      foreach (['direct_cents'=>['Directe kosten','amber'],'labor_cents'=>['Arbeidskosten','purple'],'overhead_cents'=>['Overhead','neutral']] as $key=>[$title,$tone]) {
        if (!isset($c[$key])) continue;
        $amount=(int)$c[$key];
        $rows[]=[$title,$amount===0 && empty($c['cost_review_ready']) ? null : $amount,$tone];
      }
      if($result!==null)$rows[]=['Bedrijfsresultaat',$result,$result<0?'red':'green'];
      $h.=self::bars($rows,'Opbouw resultaat: omzet directe kosten arbeid en overhead');
      if(!isset($c['labor_cents']))$h.='<p class="fd-callout">Arbeidskosten niet beschikbaar: controleer de aansluiting met de goedgekeurde urenbron.</p>';
      if($result===null)$h.='<div class="fd-callout"><strong>Kostengrondslag aanvullen</strong><p>De getoonde bedragen zijn voorlopig. Marge en resultaat verschijnen na bevestiging van alle kosten en uren.</p></div>';}else $h.='<div class="fd-empty">Bevestig de kostengrondslag in de financiële administratie.</div>';
    $h.='<a class="fd-link" href="'.$admin.'?tab=review">Naar administratiecontrole ↗</a></section></div>';
    if(!empty($data['finance_unlinked_project'])&&getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'){
      $h.=self::nativeWork($c,$admin);
    }else{
      $h.='<section class="fd-panel"><div class="fd-panel-head"><div><span class="fd-eyebrow">ACTIES</span><h3>Inkoopfacturen verwerken</h3></div><a class="fd-link" href="'.$e($url('finance/betaalcentrum')).'">Inkoopfacturen ↗</a></div><div class="fd-work">';
      foreach(['to_code'=>['Te coderen','blue'],'blocked'=>['Geblokkeerd','red'],'to_approve'=>['Ter goedkeuring','amber'],'ready_to_pay'=>['Goedgekeurde vrijgave','green']] as $key=>[$label,$tone]){$h.='<a class="fd-work-item fd-'.$tone.'" href="'.$e($url('finance/betaalcentrum',['queue'=>$key])).'"><span>'.$label.'</span><strong>'.(!empty($data['finance_unlinked_project'])?'—':(int)($data['counts'][$key]??0)).'</strong><small>'.(!empty($data['finance_unlinked_project'])?'Inkoopbron niet gekoppeld':self::e(self::decimalMoney($data['amounts_inc_vat'][$key]??'0')).' incl. btw').'</small></a>';}
      $h.='</div><p class="fd-note">Geen bewijs van bankbetaling. Betalingen worden afzonderlijk geregistreerd.</p></section>';
    }
    $h.='<div class="fd-actions"><a href="'.$sale.'">Naar verkoopfacturen</a><a href="'.$admin.'">Financiële administratie openen</a><a href="'.$e($url('finance/nieuw')).'">Nieuwe inkoopfactuur</a></div></div>';return $h;
  }
  /** Work items from the already authorized Office ledger, with no legacy queue guesses. */
  private static function nativeWork(array $center,string $admin):string {
    $h='<section class="fd-panel"><div class="fd-panel-head"><div><span class="fd-eyebrow">ACTIES</span><h3>Inkoop en kosten verwerken</h3></div><a class="fd-link" href="'.$admin.'?tab=purchases">Inkoopfacturen ↗</a></div>';
    if(!isset($center['pending_purchase_count'],$center['unpriced_hours_count'],$center['postings'],$center['as_of'])){
      return $h.'<p class="fd-empty">De financiële werkvoorraad is nog niet beschikbaar.</p></section>';
    }
    $openCount=0;$openCents=0;$lateCount=0;$lateCents=0;$complete=true;
    foreach($center['postings'] as $posting){
      if(!isset($posting['status'],$posting['cash_due'],$posting['gross_cents'],$posting['paid_cents'])){
        $complete=false;break;
      }
      if ($posting['status']!=='booked') continue;
      if (($posting['source_kind']??'')==='purchase_credit') {$complete=false;break;}
      if ((int)$posting['cash_due']!==1) continue;
      $outstanding=max(0,(int)$posting['gross_cents']-(int)$posting['paid_cents']);
      if($outstanding===0)continue;
      ++$openCount;$openCents+=$outstanding;
      if(!empty($posting['due_date'])&&$posting['due_date']<$center['as_of']){
        ++$lateCount;$lateCents+=$outstanding;
      }
    }
    $cards=[
      ['Inkoopconcepten',(string)(int)$center['pending_purchase_count'],'Te controleren en boeken · dit jaar',$admin.'?tab=purchases','blue'],
      ['Openstaande kosten',$complete?(string)$openCount:'—',$complete?self::money($openCents).' incl. btw':'Stand niet beschikbaar',$admin.'?tab=purchases','amber'],
      ['Vervallen kosten',$complete?(string)$lateCount:'—',$complete?self::money($lateCents).' incl. btw · met vervaldatum':'Stand niet beschikbaar',$admin.'?tab=purchases',$lateCount>0?'red':'neutral'],
      ['Uren nog te waarderen',(string)(int)$center['unpriced_hours_count'],'Goedgekeurde registraties · dit jaar',$admin.'?tab=hours','purple'],
    ];
    $h.='<div class="fd-work">';
    foreach($cards as [$title,$count,$note,$href,$tone]){
      $h.='<a class="fd-work-item fd-'.$tone.'" href="'.self::e($href).'"><span>'.self::e($title).'</span><strong>'.self::e($count).'</strong><small>'.self::e($note).'</small></a>';
    }
    if (!$complete) return $h.'</div><p class="fd-note">Controleer de boekingen en de verrekening van eventuele creditnota’s voordat de betaalstand wordt gebruikt.</p></section>';
    return $h.'</div><p class="fd-note">Openstaande kosten zijn geboekte inkoop en overige kosten die nog betaald moeten worden. Registreer een bankbetaling bij de betreffende boeking.</p></section>';
  }

  private static function decimalMoney(mixed $v):string{return '€ '.number_format((float)$v,2,',','.');}
}
