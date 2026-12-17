<?php
declare(strict_types=1);
namespace Brebo\Office\Finance\Center;
require_once __DIR__.'/Report.php';
require_once __DIR__.'/InvestmentPreview.php';
final class View {
  private static function e(mixed $v): string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
  private static function input(string $name,string $label,string $value='',string $type='text',bool $required=true): string{return '<label>'.self::e($label).'<input name="'.self::e($name).'" type="'.$type.'" value="'.self::e($value).'"'.($required?' required':'').'></label>';}
  private static function start(string $action,string $csrf,array $values=[]): string{$h='<form method="post"><input type="hidden" name="csrf" value="'.self::e($csrf).'"><input type="hidden" name="action" value="'.self::e($action).'">';foreach($values as $k=>$v)$h.='<input type="hidden" name="'.self::e($k).'" value="'.self::e($v).'">';return $h;}
  private static function end(string $caption): string{return '<label class="check"><input type="checkbox" name="confirmed" value="yes" required> Gegevens en bron gecontroleerd</label><button>'.self::e($caption).'</button></form>';}
  private static function projects(array $projects): string{$h='<label>Project<select name="project_id"><option value="">Algemeen / overhead</option>';foreach($projects as $p)$h.='<option value="'.(int)$p['office_project_id'].'">'.self::e($p['title']).'</option>';return $h.'</select></label>';}
  private static function payment(string $type,array $p,string $csrf,string $today): string {
    return '<details><summary>Gecontroleerde betaling registreren</summary><p>Dit registreert een werkelijk ontvangen of betaald bedrag uit de bankadministratie.</p>'.self::start('payment',$csrf,['entity_type'=>$type,'id'=>$p['id'],'revision'=>$p['revision']]).self::input('amount','Bedrag').self::input('date','Betaaldatum',$today,'date').self::input('reference','Unieke banktransactiereferentie').'<label>Rekeningsoort<select name="bucket"><option value="regular">Gewone rekening</option><option value="g">G-rekening</option></select></label>'.self::end('Betaling registreren').'</details>';
  }
  private static function purchaseRegister(array $r,bool $write): string {
    $e=self::e(...);$money=Amounts::money(...);$rows=[];$today=$r['as_of'];
    foreach($r['purchase_choices'] as $p)$rows[]=['key'=>'draft-'.(int)$p['id'],'ref'=>$p['invoice_number'],'supplier'=>$p['supplier_name'],'date'=>$p['invoice_date'],'due'=>$p['due_date']??'','amount'=>Amounts::cents($p['total']),'open'=>null,'currency'=>$p['currency']??'EUR','process'=>'Concept','payment'=>'','status'=>'Concept','url'=>'/office-test/finance/dossier?id='.(int)$p['id']];
    foreach($r['postings'] as $p){
      if($p['source_kind']!=='purchase')continue;
      $snapshot=json_decode((string)($p['snapshot_json']??''),true);if(!is_array($snapshot))$snapshot=[];
      $booked=$p['status']==='booked';$open=$booked&&(int)$p['cash_due']===1?max(0,(int)$p['gross_cents']-(int)$p['paid_cents']):null;
      $due=(string)($p['due_date']??'');
      $process=$booked?'Geboekt':'Tegengeboekt';
      $payment=$open===null?'':($open===0?'Betaald':($due!==''&&$due<$today?'Verlopen':'Openstaand'));
      $rows[]=['key'=>'posting-'.(int)$p['id'],'ref'=>$snapshot['invoice_number']??$p['document_ref'],'supplier'=>$snapshot['supplier_name']??'','date'=>$snapshot['invoice_date']??$p['booking_date'],'due'=>$due,'amount'=>(int)$p['gross_cents'],'open'=>$open,'currency'=>$snapshot['currency']??'EUR','process'=>$process,'payment'=>$payment,'status'=>$payment?:$process,'url'=>'?tab=purchases&posting='.(int)$p['id']];
    }
    $filters=$r['purchase_filters']??[];
    $search=is_string($filters['q']??null)?trim(substr($filters['q'],0,200)):'';
    $states=['Concept','Openstaand','Verlopen','Betaald','Geboekt','Tegengeboekt'];
    $processes=['Concept','Geboekt','Tegengeboekt'];$payments=['Openstaand','Verlopen','Betaald'];
    $state=in_array($filters['status']??null,$states,true)?$filters['status']:'';
    $process=in_array($filters['process']??null,$processes,true)?$filters['process']:'';
    $payment=in_array($filters['payment_status']??null,$payments,true)?$filters['payment_status']:'';
    $sort=in_array($filters['sort']??null,['date_desc','date_asc','supplier','due'],true)?$filters['sort']:'date_desc';
    $total=count($rows);
    $rows=array_values(array_filter($rows,static fn($row)=>($state===''||$row['status']===$state)&&($process===''||$row['process']===$process)&&($payment===''||$row['payment']===$payment)&&($search===''||stripos($row['ref'].' '.$row['supplier'],$search)!==false)));
    usort($rows,static fn($a,$b)=>match($sort){
      'date_asc'=>strcmp($a['date'],$b['date']),
      'supplier'=>strcasecmp($a['supplier'],$b['supplier']),
      'due'=>strcmp($a['due']?:'9999-12-31',$b['due']?:'9999-12-31'),
      default=>strcmp($b['date'],$a['date'])
    }?:strcmp($a['key'],$b['key']));
    $count=count($rows);$size=25;$pages=max(1,(int)ceil($count/$size));
    $page=min($pages,max(1,filter_var($filters['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1));
    $visible=array_slice($rows,($page-1)*$size,$size);
    $params=['tab'=>'purchases','q'=>$search,'status'=>$state,'process'=>$process,'payment_status'=>$payment,'sort'=>$sort];
    $url=static fn(array $extra=[]):string=>'?'.http_build_query(array_replace($params,$extra),'','&',PHP_QUERY_RFC3986);
    $selected=[];$selectionError=false;$requested=$filters['selected']??[];
    $review=($filters['selection']??null)==='review';
    if($review){
      if(!is_array($requested)||!array_is_list($requested)||count($requested)>$size)$selectionError=true;
      else{
        $allowed=array_column($visible,null,'key');
        foreach($requested as $key){
          if(!is_string($key)||!isset($allowed[$key])){$selectionError=true;continue;}
          $selected[$key]=$allowed[$key];
        }
        // Selection is page-scoped, current and explicit; never silently expand it.
        if($selectionError)$selected=[];
      }
    }
    $h='<section class="purchase-register"><header><h2>Inkoopfacturen</h2><p>Concepten en geboekte facturen binnen jouw toegangsrechten.</p></header>';
    if($write)$h.='<p><a class="purchase-add" href="/office-test/finance/nieuw">+ Factuur toevoegen</a></p>';
    $h.='<form class="purchase-filters" method="get" action="/office-test/finance/administratie"><input type="hidden" name="tab" value="purchases"><label>Zoeken<input type="search" name="q" maxlength="200" value="'.$e($search).'" placeholder="Leverancier of factuurnummer"></label>';
    if($state!=='')$h.='<input type="hidden" name="status" value="'.$e($state).'"><p>Oud statusfilter: '.$e($state).' <a href="'.$e($url(['status'=>''])).'">Wissen</a></p>';
    $h.='<label>Verwerking<select name="process"><option value="">Alle verwerkingsstatussen</option>';
    foreach($processes as $option)$h.='<option value="'.$e($option).'"'.($process===$option?' selected':'').'>'.$e($option).'</option>';
    $h.='</select></label><label>Betaling<select name="payment_status"><option value="">Alle betaalstatussen</option>';
    foreach($payments as $option)$h.='<option value="'.$e($option).'"'.($payment===$option?' selected':'').'>'.$e($option).'</option>';
    $h.='</select></label><label>Sorteren<select name="sort">';
    foreach(['date_desc'=>'Nieuwste eerst','date_asc'=>'Oudste eerst','supplier'=>'Leverancier A-Z','due'=>'Vervaldatum'] as $key=>$label)$h.='<option value="'.$key.'"'.($sort===$key?' selected':'').'>'.$e($label).'</option>';
    $h.='</select></label><button type="submit">Filteren</button><a href="?tab=purchases">Wissen</a></form><p role="status">'.$count.' van '.$total.' zichtbare facturen</p>';
    if($review){
      if($selectionError)$h.='<p role="alert">Selectie is niet meer volledig beschikbaar op deze pagina. Selecteer de facturen opnieuw.</p>';
      elseif(!$selected)$h.='<p role="status">Geen facturen geselecteerd.</p>';
      else{
        $h.='<div class="purchase-review-selection"><h3>'.count($selected).' geselecteerde facturen</h3><p>Open de facturen afzonderlijk voor controle. Selectie boekt of betaalt niets.</p><ol>';
        foreach($selected as $row)$h.='<li><a href="'.$e($row['url']).'">'.$e($row['ref']).'</a> · '.$e($row['supplier']).' · '.$e($row['process']).'</li>';
        $h.='</ol><a href="'.$e($url(['page'=>$page])).'">Selectie wissen</a></div>';
      }
    }
    $h.='<form method="get" action="/office-test/finance/administratie" class="purchase-select">';
    foreach(array_replace($params,['page'=>$page,'selection'=>'review']) as $key=>$value)$h.='<input type="hidden" name="'.$e($key).'" value="'.$e($value).'">';
    $h.='<table><thead><tr><th>Selectie</th><th>Factuurnummer</th><th>Leverancier</th><th>Datum</th><th>Vervaldatum</th><th>Bedrag</th><th>Openstaand</th><th>Verwerking</th><th>Betaling</th></tr></thead><tbody>';
    foreach($visible as $row){
      $badge=match($row['payment']){'Verlopen'=>'overdue','Betaald'=>'paid','Openstaand'=>'open',default=>'neutral'};
      $processBadge=$row['process']==='Concept'?'draft':'neutral';
      $format=static fn(int $amount):string=>$row['currency']==='EUR'?$money($amount):$e($row['currency']).' '.$e(number_format($amount/100,2,',','.'));
      $h.='<tr><td><input type="checkbox" name="selected[]" value="'.$e($row['key']).'"'.(isset($selected[$row['key']])?' checked':'').' aria-label="Selecteer '.$e($row['ref']).'"></td><td><a href="'.$e($row['url']).'">'.$e($row['ref']).'</a></td><td>'.$e($row['supplier']).'</td><td>'.$e($row['date']).'</td><td>'.$e($row['due']?:'—').'</td><td class="purchase-money">'.$format($row['amount']).'</td><td class="purchase-money">'.($row['open']===null?'—':$format($row['open'])).'</td><td><span class="purchase-status purchase-status-'.$processBadge.'">'.$e($row['process']).'</span></td><td>'.($row['payment']===''?'—':'<span class="purchase-status purchase-status-'.$badge.'">'.$e($row['payment']).'</span>').'</td></tr>';
    }
    if(!$visible)$h.='<tr><td colspan="9">'.($total?'Geen facturen gevonden met deze filters.':'Geen zichtbare inkoopfacturen.').'</td></tr>';
    $h.='</tbody></table>';
    if($visible)$h.='<button type="submit">Geselecteerde facturen bekijken</button>';
    $h.='</form><div class="purchase-pages">';
    if($page>1)$h.='<a href="'.$e($url(['page'=>$page-1])).'">Vorige pagina</a>';
    $h.='<span>Pagina '.$page.' van '.$pages.'</span>';
    if($page<$pages)$h.='<a href="'.$e($url(['page'=>$page+1])).'">Volgende pagina</a>';
    return $h.'</div></section>';
  }
  private static function purchaseHourChoices(array $rows): string {
    if (!$rows) return '<p>Geen koppelbare uren met geverifieerde leveranciersherkomst. Zonder urenbewijs blijft de bestaande arbeidswaardering ongewijzigd.</p>';
    $h='<details><summary>Goedgekeurde leveranciersuren koppelen (optioneel)</summary><p>Alleen uren met geverifieerde leverancier, medewerker, project, werkdatum en goedkeuringsversie zijn beschikbaar. Selecteer volledige registraties die deze factuur dekt. Uren zijn bewijs; het factuurbedrag blijft gelijk.</p>';
    foreach($rows as $row)$h.='<label class="check"><input type="checkbox" name="approved_hours[]" value="'.self::e($row['token']).'"> '.self::e($row['work_date']).' · '.self::e($row['display_name']).' (#'.(int)$row['person_id'].') · '.number_format((int)$row['approved_seconds']/3600,2,',','.').' uur</label>';
    return $h.'</details>';
  }
  private static function purchaseHourReview(array $data,array $invoice,string $csrf): string {
    if (empty($data['purchase_hour_review_allowed'])) return '';
    $url='?tab=purchases&amp;purchase='.(int)$invoice['id'].'&amp;review_attribution=1';
    if (!isset($data['purchase_hour_review_sources'])) return '<p><a class="button secondary" href="'.$url.'">Leveranciersherkomst beoordelen</a></p>';
    $sources=$data['purchase_hour_review_sources'];$project=(int)$sources['project_id'];
    $h='<section><h3>Afzonderlijke beoordeling leveranciersherkomst</h3><p>Bevestig uitsluitend herkomst uit een gecontroleerd document. Deze beheeractie boekt geen factuur en wijzigt geen goedgekeurde uren. <a href="/office-test/documenten?project_id='.$project.'" target="_blank" rel="noopener">Open projectdocumenten</a></p>';
    if (isset($data['purchase_hour_review_preview'])) {
      $p=$data['purchase_hour_review_preview'];
      $h.='<p><strong>'.self::e($p['supplier_name']).' (#'.self::e($p['supplier_id']).')</strong> · '.self::e($p['display_name']).' (#'.(int)$p['person_id'].') · '.self::e($p['work_date']).' · '.number_format($p['approved_seconds']/3600,2,',','.').' uur</p><p>Bron: '.self::e($p['document_filename']).' · '.self::e($p['source_reference']).' · SHA-256 '.self::e($p['source_sha256']).'</p>';
      $h.=self::start('confirm_hour_attribution',$csrf,['id'=>$invoice['id'],'review_hour_id'=>$p['approved_hours_id'],'review_document_id'=>$p['source_document_id'],'review_source_reference'=>$p['source_reference'],'review_hash'=>$p['review_hash']]);
      $h.=self::input('review_reason','Motivering: hoe zijn leverancier, persoon, project, datum en uren in de bron gecontroleerd?').self::end('Leveranciersherkomst definitief bevestigen').'<p><a href="'.$url.'">Andere bron beoordelen</a></p>';
      return $h.'</section>';
    }
    if (!$sources['hours']||!$sources['documents']) return $h.'<p>Geen goedgekeurde registraties of geschikte originele projectdocumenten beschikbaar.</p></section>';
    $h.=self::start('preview_hour_attribution',$csrf,['id'=>$invoice['id']]).'<label>Goedgekeurde registratie<select name="review_hour_id" required><option value="">Kies registratie</option>';
    foreach($sources['hours'] as $row)$h.='<option value="'.(int)$row['id'].'">'.self::e($row['work_date']).' · '.self::e($row['display_name']).' (#'.(int)$row['person_id'].') · '.number_format($row['approved_seconds']/3600,2,',','.').' uur</option>';
    $h.='</select></label><label>Origineel projectdocument<select name="review_document_id" required><option value="">Kies bron</option>';
    foreach($sources['documents'] as $doc)$h.='<option value="'.(int)$doc['id'].'">'.self::e($doc['original_filename']).' (#'.(int)$doc['id'].')</option>';
    $h.='</select></label>'.self::input('review_source_reference','Exacte bronlocatie (pagina, regel of cel)').self::end('Bron en registratie controleren');
    return $h.'</section>';
  }
  private static function purchaseHourHistory(array $posting): string {
    if ($posting['source_kind']!=='purchase') return '';
    $snapshot=json_decode((string)($posting['snapshot_json']??''),true);
    if (empty($snapshot['approved_hour_evidence'])) return '';
    $h='<h3>Gekoppelde goedgekeurde uren</h3><ul>';
    foreach($snapshot['approved_hour_evidence'] as $row){
      $h.='<li>'.self::e($row[3]).' · Medewerker #'.(int)$row[2].' · '.number_format((int)$row[4]/3600,2,',','.').' uur';
      if(isset($row[6]['source_document_id']))$h.=' · Bron #'.(int)$row[6]['source_document_id'].' · '.self::e($row[6]['source_reference']).' · gecontroleerd '.self::e($row[6]['verified_at']);
      $h.='</li>';
    }
    return $h.'</ul>';
  }
  public static function render(array $r,array $projects,string $csrf,bool $write,string $tab,string $commandKey,string $error='',array $posted=[]): string {
    $e=self::e(...);$money=Amounts::money(...);$today=$r['as_of'];$tabs=['overview'=>'Overzicht','purchases'=>'Inkoopfacturen','hours'=>'Uren & kostprijzen','payments'=>'Ontvangsten verkoop','planning'=>'Liquiditeit','investments'=>'Investeringen','review'=>'Controle','customers'=>'Project & klant'];if(!isset($tabs[$tab]))$tab='overview';
    $h='<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Financiële administratie · BREBO Office</title><link rel="stylesheet" href="/office-test/assets/office-finance-center.css"></head><body class="office-finance-center"><main><nav aria-label="Finance onderdelen"><a href="/office-test/finance">Finance-overzicht</a><a href="/office-test/finance/verkoop">Verkoopfacturen</a><a href="/office-test/finance/betaalcentrum">Bank</a></nav><header><p class="eyebrow">BREBO Office · FinanceCenter</p><h1>Financiële administratie</h1><p>Boekingen, uren en betalingen tot en met '.$e($today).', binnen jouw toegangsrechten.</p></header><nav aria-label="Administratie">';foreach($tabs as $key=>$label)$h.='<a'.($key===$tab?' aria-current="page"':'').' href="?tab='.$key.'">'.$label.'</a>';$h.='</nav>';
    if($error!==''){$h.='<section class="error" role="alert">'.$e($error).'</section>';if($posted){$h.='<details open><summary>Niet opgeslagen invoer</summary><dl>';foreach($posted as $key=>$v)if(!in_array($key,['csrf','command_key'],true))$h.='<dt>'.$e($key).'</dt><dd>'.$e(is_scalar($v)?$v:json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)).'</dd>';$h.='</dl><p>De bron is niet aangepast. Controleer de invoer in het betreffende formulier.</p></details>';}}
    if($tab==='overview'){
      $h.='<div class="metrics">';foreach(['revenue_cents'=>'Omzet excl. btw','direct_cents'=>'Directe kosten excl. btw','labor_cents'=>'Arbeidskosten','overhead_cents'=>'Overhead excl. btw','gross_margin_cents'=>'Brutomarge','operating_result_cents'=>'Bedrijfsresultaat'] as $key=>$label)$h.='<section><h2>'.$label.'</h2><strong>'.($r[$key]===null?'Nog te bevestigen':$money((int)$r[$key])).'</strong></section>';$h.='</div><section><h2>Grondslag</h2><p>Managementoverzicht van dit kalenderjaar: verzonden Office-facturen min geboekte directe kosten, gewaardeerde goedgekeurde uren en overhead. Btw telt niet als opbrengst of kosten.</p><p>Inkoopconcepten te boeken: '.(int)$r['pending_purchase_count'].'. Goedgekeurde uren te waarderen: '.(int)$r['unpriced_hours_count'].'.</p><p>'.($r['cost_review_ready']?'Kostengrondslag bevestigd voor deze stand.':'Bevestig de volledige kostengrondslag bij Controle om marge en resultaat te tonen.').'</p></section>';
      $h.=self::forecast($r);
    }
    if($tab==='purchases'){
      $h.=self::purchaseRegister($r,$write);
      if(isset($r['purchase_preview'])){$p=$r['purchase_preview'];$h.='<section><h2>Boekingscontrole · '.$e($p['supplier_name'].' / '.$p['invoice_number']).'</h2><p>Factuurdatum '.$e($p['invoice_date']).' · vervaldatum '.$e($p['due_date']).' · '.$e($p['currency']).'</p><table><thead><tr><th>Omschrijving</th><th>Project</th><th>Excl. btw</th><th>Btw</th></tr></thead><tbody>';foreach($p['lines'] as $line)$h.='<tr><td>'.$e($line['description']).'</td><td>'.(int)$line['office_project_id'].'</td><td>'.$e($line['net_amount']).'</td><td>'.$e($line['vat_amount']).'</td></tr>';$h.='</tbody></table><p>Totaal '.$e($p['total']).' · <a href="/office-test/finance/dossier?id='.(int)$p['id'].'">Concept aanpassen</a></p>';if(!empty($r['bank_access'])&&getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED')==='enabled')$h.='<p><a href="/office-test/finance/betaalcentrum?match_type=draft&amp;match_id='.(int)$p['id'].'#bank-matches">Zoek bankmutaties bij dit inkoopdocument / bon</a></p>';if(isset($r['purchase_hour_week'])){$h.='<form method="get"><input type="hidden" name="tab" value="purchases"><input type="hidden" name="purchase" value="'.(int)$p['id'].'">'.self::input('hour_week','Filter goedgekeurde uren op werkweek (JJJJ-Www)',$r['purchase_hour_week'],'text',false).'<button>Uren tonen</button></form>';if(isset($r['purchase_hour_message']))$h.='<p role="status">'.$e($r['purchase_hour_message']).'</p>';}if($write)$h.=self::start('book_purchase',$csrf,['id'=>$p['id'],'source_hash'=>Amounts::hash($p)]).self::input('g_amount','Naar G-rekening van leverancier','0').self::purchaseHourChoices($r['purchase_hour_choices']??[]).self::end('Inkoopfactuur definitief boeken');$h.='</section>';if($write)$h.=self::purchaseHourReview($r,$p,$csrf);}
      if($write)$h.='<details class="office-cost-entry"><summary>Overige kosten boeken</summary><p>Gebruik een brondocument. Waardeer OnSite-uren bij Uren; boek die arbeid hier niet opnieuw. Een niet-liquide kostenpost (bijvoorbeeld afschrijving) veroorzaakt geen betaling. Plan loon- en belastingbetalingen afzonderlijk bij Liquiditeit.</p>'.self::start('manual',$csrf,['command_key'=>$commandKey]).self::projects($projects).'<label>Kostensoort<select name="category"><option value="direct">Directe projectkosten</option><option value="overhead">Overhead</option><option value="labor">Arbeid buiten gewaardeerde OnSite-uren</option></select></label>'.self::input('date','Boekingsdatum',$today,'date').self::input('net','Kosten excl. btw').self::input('vat','Btw-bedrag','0').self::input('description','Omschrijving').self::input('reference','Referentie brondocument').'<label class="check"><input type="checkbox" name="cash_due" value="yes"> Deze kostenpost moet nog worden betaald</label>'.self::input('due_date','Vervaldatum indien nog te betalen','','date',false).self::end('Kosten boeken').'</details>';
      $h.='<section><h2>Overige boekingen</h2><table><thead><tr><th>Bron</th><th>Datum</th><th>Excl. btw</th><th>Totaal</th><th>Openstaand</th><th>Status</th></tr></thead><tbody>';foreach($r['postings'] as $p)if($p['source_kind']!=='purchase')$h.='<tr><td><a href="?tab=purchases&amp;posting='.(int)$p['id'].'">'.$e($p['document_ref']).'</a></td><td>'.$e($p['booking_date']).'</td><td>'.$money((int)$p['net_cents']).'</td><td>'.$money((int)$p['gross_cents']).'</td><td>'.($p['status']==='booked'&&(int)$p['cash_due']===1?$money(max(0,(int)$p['gross_cents']-(int)$p['paid_cents'])):'—').'</td><td>'.$e($p['status']==='booked'?'Geboekt':'Tegengeboekt').'</td></tr>';$h.='</tbody></table></section>';
      if(isset($r['posting_preview'])){$p=$r['posting_preview'];$h.='<section><h2>Boeking #'.(int)$p['id'].'</h2><p>'.$e($p['document_ref']).' · '.$e($p['booking_date']).' · '.$money((int)$p['gross_cents']).'</p><dl>';foreach($p['lines'] as $line)$h.='<dt>'.$e($line['description']).' · '.$e($line['category']).'</dt><dd>'.$money((int)$line['net_cents']).' excl. btw</dd>';$h.='</dl>'.self::purchaseHourHistory($p);if($p['status']==='booked'&&(int)$p['cash_due']===1){$remaining=max(0,(int)$p['gross_cents']-(int)$p['paid_cents']);$h.='<p class="payment-balance">Betaald: '.$money((int)$p['paid_cents']).' · Openstaand: '.$money($remaining).'</p>';if(!empty($r['bank_access'])&&getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED')==='enabled')$h.='<p><a href="/office-test/finance/betaalcentrum?match_type=expense&amp;match_id='.(int)$p['id'].'#bank-matches">Zoek bankmutaties</a></p>';if($write&&$remaining>0)$h.=self::payment('expense',$p,$csrf,$today);}if($write&&$p['status']==='booked'&&(int)$p['paid_cents']===0)$h.='<details><summary>Onbetaalde boeking corrigeren</summary><p>De oorspronkelijke boeking en reden blijven bewaard. Een inkoopfactuur wordt weer concept.</p>'.self::start('reverse',$csrf,['id'=>$p['id'],'revision'=>$p['revision']]).self::input('reason','Reden correctie').self::end('Tegenboeken').'</details>';$h.='</section>';}
    }
    if($tab==='hours'){
      $h.='<section><h2>OnSite-uren en arbeidskosten</h2><p>De goedgekeurde uren komen uit Inzet. Arbeidskosten worden uitsluitend via de gecontroleerde Inzet-arbeidskostenketen geboekt. FinanceCenter biedt geen tweede boekingsactie.</p><table><thead><tr><th>Bron</th><th>Medewerker</th><th>Project</th><th>Goedgekeurde uren</th><th>Status</th></tr></thead><tbody>';
      foreach($r['hours'] as $p){$h.='<tr><td>#'.(int)$p['id'].' · '.$e($p['worked_at']).'</td><td>#'.(int)$p['person_id'].'</td><td>'.$e($p['project_id']).'</td><td>'.number_format((int)$p['reviewed_seconds']/3600,2,',','.').'</td><td>Nog niet gewaardeerd in Inzet</td></tr>';}
      $h.='</tbody></table></section>';
    }
    if($tab==='payments'){
      $h.='<section><h2>Ontvangsten verkoopfacturen</h2><p>Registreer uitsluitend geverifieerde banktransacties met een unieke bankreferentie. De registratie verstuurt geen betaalopdracht. Uitgaande betalingen registreer je bij <a href="?tab=purchases">Inkoopfacturen</a>. Bankmutaties staan bij <a href="/office-test/finance/betaalcentrum">Bank</a>.</p></section><div class="columns"><section><h2>Te ontvangen verkoopfacturen</h2>';foreach($r['sales'] as $p)if($p['status']==='sent'&&(int)$p['paid_cents']<(int)$p['gross_cents']){$h.='<h3>'.$e($p['invoice_number']).' · '.$money((int)$p['gross_cents']-(int)$p['paid_cents']).'</h3>';if($write)$h.=self::payment('sale',$p,$csrf,$today);}$h.='</section></div>';
    }
    if($tab==='planning'){
      $h.=self::forecast($r);$h.='<section><h2>Aanvullende betaalplanning</h2><p>Neem bijvoorbeeld loon, belastingen, huur of bevestigde ontvangsten op. Boekingen en verzonden facturen staan al in de prognose: neem die hier niet nogmaals op.</p>';
      foreach($r['plans'] as $p){$h.='<details><summary>'.$e($p['description']).' · '.$e($p['due_date']).' · '.$money((int)$p['amount_cents']-(int)$p['paid_cents']).' · '.$e($p['status']).'</summary><p>'.$e($p['evidence_reference']).' · '.$e($p['direction']==='in'?'Ontvangst':'Betaling').' · '.$e($p['account_bucket']==='g'?'G-rekening':'Gewone rekening').'</p>';if($write&&$p['status']==='planned'){$h.=self::start('settle_plan',$csrf,['id'=>$p['id']]).self::input('amount','Werkelijk betaald / ontvangen').self::input('date','Bankdatum',$today,'date').self::input('reference','Unieke bankreferentie').self::end('Werkelijke betaling registreren');$h.=self::start('cancel_plan',$csrf,['id'=>$p['id']]).self::input('reason','Reden vervallen resterende planning').self::end('Resterende planning laten vervallen');}$h.='</details>';}
      if($write)$h.='<details><summary>Planning toevoegen</summary>'.self::start('plan',$csrf).self::projects($projects).'<label>Richting<select name="direction"><option value="out">Uitgaand</option><option value="in">Inkomend</option></select></label><label>Rekeningsoort<select name="bucket"><option value="regular">Gewone rekening</option><option value="g">G-rekening</option></select></label>'.self::input('amount','Bedrag incl. btw').self::input('due_date','Verwachte bankdatum',$today,'date').self::input('description','Omschrijving').self::input('reference','Unieke bronreferentie').self::end('Aan betaalplanning toevoegen').'</details>';$h.='</section>';
      if($write&&!empty($r['bank_access'])){$h.='<section><h2>Bevestigde beginsaldi</h2><p>Vul de eindsaldi per rekening op de gekozen datum in. Neem alle gewone rekeningen en G-rekeningen op. Nieuwe bevestiging vervangt de gebruikte stand; eerdere bevestigingen blijven bewaard. Moneybird levert hier geen banksaldo.</p>'.self::start('opening',$csrf).self::input('balance_date','Datum eindsaldi',$today,'date').self::input('reference','Bron bankafschrift / saldoverificatie').'<p>Gebruik één regel per rekening: rekeningreferentie | regular of g | saldo. Een roodstand mag negatief zijn. Laat ontbrekende saldi niet als nul staan.</p><label>Rekeningen<textarea name="accounts" required rows="5" placeholder="Rekeningreferentie | regular | bevestigd saldo"></textarea></label>'.self::end('Eindsaldi bevestigen').'</section>';}
    }
    if($tab==='investments')$h.=InvestmentPreview::render($r,$csrf);
    if($tab==='customers'){
      $h.='<section><h2>Factuurdebiteur per project</h2><p>Koppel expliciet de factuurdebiteur. Bij projectkeuze worden het factuuradres en de unieke primaire contactpersoon ingevuld. Wijzigingen gelden voor nieuwe of opnieuw opgeslagen concepten; verzonden facturen behouden hun klantgegevens.</p>';
      foreach($projects as $project){$id=(int)$project['office_project_id'];$parties=$r['project_parties'][$id]??[];$relation=count($parties)===1?(int)$parties[0]['relation_id']:0;$h.='<details><summary>'.$e($project['title']).'</summary>';
        if($write){$h.=self::start('bind_debtor',$csrf,['project_id'=>$id,'source_hash'=>Amounts::hash($parties)]).'<label>Factuurdebiteur<select name="relation_id" required><option value="">Kies een actieve relatie</option>';foreach($r['customers']??[] as $c)$h.='<option value="'.(int)$c['id'].'"'.((int)$c['id']===$relation?' selected':'').'>'.$e($c['display_name']).'</option>';$h.='</select></label>'.self::end('Factuurdebiteur bevestigen');}$h.='</details>';
      }$h.='<p>Factuuradres, factuur e-mail, offerte e-mail en algemene e-mail zijn te beheren bij de betreffende CRM-relatie.</p></section>';
    }
    if($tab==='review'){
      $h.='<section><h2>Administratiecontrole</h2>'.(!empty($r['valuation_stale'])?'<p class="error">Arbeidswaarderingen sluiten niet eenduidig aan op de goedgekeurde urenbron. Controleer gewijzigde, dubbele of historische boekingen voordat de kostengrondslag wordt bevestigd.</p>':'').'<p>Marge en resultaat worden pas berekend wanneer de kostengrondslag compleet is bevestigd. Liquiditeit vereist bovendien bevestigde beginsaldi, een volledige financiële scope en een complete betaalplanning. Een gewijzigde bron maakt deze bevestiging ongeldig.</p><p>Openstaande inkoopconcepten: '.(int)$r['pending_purchase_count'].' · niet gewaardeerde goedgekeurde uren: '.(int)$r['unpriced_hours_count'].'.</p>';
      if($write){$h.=self::start('review',$csrf,['source_hash'=>$r['source_hash']]);foreach(['costs'=>'Alle inkoop en directe kosten in dit kalenderjaar zijn geboekt','hours'=>'Alle goedgekeurde uren in dit kalenderjaar zijn gewaardeerd','overhead'=>'Alle overheadkosten in dit kalenderjaar zijn geboekt','cash'=>'Alle toekomstige ontvangsten en betalingen zijn opgenomen zonder dubbeltellingen'] as $k=>$label)$h.='<label class="check"><input type="checkbox" name="'.$k.'_complete" value="yes"> '.$e($label).'</label>';$h.=self::input('reference','Controle / onderbouwing').self::end('Gecontroleerde stand bevestigen');}$h.='</section>';
    }
    return $h.'</main></body></html>';
  }
  private static function forecast(array $r): string{$e=self::e(...);$money=Amounts::money(...);$h='<section><h2>Liquiditeitsprognose</h2>';if(!$r['forecast']){$h.='<ul>';foreach(array_unique($r['forecast_reasons']) as $reason)$h.='<li>'.$e($reason).'</li>';$h.='</ul><a href="?tab=planning">Saldo en betaalplanning aanvullen</a>';}else{$h.='<p>Uitgaande van de bevestigde eindsaldi op '.$e($r['forecast']['balance_date']).', geregistreerde bankbewegingen daarna en de bevestigde betaalplanning. Gewone rekening en G-rekening blijven gescheiden.</p><table><thead><tr><th>Horizon</th><th>Ontvangsten</th><th>Betalingen</th><th>Gewoon beschikbaar</th><th>G-rekening</th></tr></thead><tbody>';foreach($r['forecast']['horizons'] as $days=>$f)$h.='<tr><td>'.(int)$days.' dagen</td><td>'.$money(array_sum($f['incoming'])).'</td><td>'.$money(array_sum($f['outgoing'])).'</td><td>'.$money($f['ending']['regular']).'</td><td>'.$money($f['ending']['g']).'</td></tr>';$h.='</tbody></table>'; }return $h.'</section>';}

}
