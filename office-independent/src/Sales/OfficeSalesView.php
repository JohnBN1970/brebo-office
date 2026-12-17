<?php
declare(strict_types=1);
namespace Brebo\Office\Sales;
require_once __DIR__.'/OfficeSalesBilling.php';
require_once __DIR__.'/OfficeSalesApproval.php';
final class OfficeSalesView {
  private static function e(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
  public static function money(int $cents): string {return '€ '.number_format(intdiv($cents,100),0,',','.').','.sprintf('%02d',$cents%100);}
  private const LABELS=['draft'=>'Concept','archived'=>'Gearchiveerd','sending'=>'Verzending gestart','sent'=>'Verzonden','overdue'=>'Vervallen','partially_paid'=>'Deels betaald','paid'=>'Betaald','reminder_sending'=>'Herinnering wordt verstuurd','reconciliation_required'=>'Verzenduitkomst controleren'];
  private static function statusBadge(array $row,string $today,bool $large=false): string {
    $status=OfficeSalesService::displayStatus($row,$today);
    $labels=['draft'=>'Concept','approval_pending'=>'Wacht op goedkeuring','approved'=>'Goedgekeurd','sent'=>'Openstaand','sending'=>'Uitgifte in behandeling','reminder_sending'=>'Herinnering in behandeling','reconciliation_required'=>'Uitgifte onzeker'];
    $tone=match($status){'approval_pending','approved'=>'blue','sent'=>'orange','partially_paid'=>'yellow','overdue','reconciliation_required'=>'red','paid'=>'green','sending','reminder_sending'=>'orange',default=>'gray'};
    return '<span class="sales-financial-status status-'.$tone.($large?' status-large':'').'">'.self::e($labels[$status]??self::LABELS[$status]??$status).'</span>';
  }

  private static function moneybirdFlag(array $row): string {
    $m=OfficeSalesService::moneybirdStatus($row);
    return '<details class="sales-moneybird"><summary><span class="moneybird-flag flag-'.self::e($m['tone']).'" aria-hidden="true">⚑</span> '.self::e($m['label']).'</summary><p>'.self::e($m['detail']).'</p></details>';
  }

  private static function factInfo(array $row,?array $customer,array $projects,string $today): string {
    $issued=!empty($row['invoice_number'])&&in_array($row['status'],['sent','reminder_sending','reconciliation_required'],true);
    $project='';
    foreach($projects as $p)if((string)$p['id']===(string)$row['office_project_id']){$project=(string)$p['title'];break;}
    $debtor=(string)($customer['display_name']??'');
    $h='<dl class="sales-fact-info">';
    foreach(['Factuurnummer'=>$row['invoice_number']??'Nog niet uitgegeven','Debiteur'=>$debtor?:'Nog niet geselecteerd','Project'=>$project?:(!empty($row['office_project_id'])?'Project #'.(int)$row['office_project_id']:'Losse factuur'),'Factuurdatum'=>$row['invoice_date'],'Vervaldatum'=>$row['due_date'],'Factuurbedrag incl. btw'=>self::money((int)$row['gross_cents']),'Ontvangen'=>$issued?self::money((int)$row['paid_cents']):'—','Openstaand'=>$issued?self::money(max(0,(int)$row['gross_cents']-(int)$row['paid_cents'])):'—'] as $label=>$value)$h.='<dt>'.self::e($label).'</dt><dd>'.self::e($value).'</dd>';
    if($issued&&(int)$row['gross_cents']>(int)$row['paid_cents']){
      $start=\DateTimeImmutable::createFromFormat('!Y-m-d',(string)$row['invoice_date']);
      $end=\DateTimeImmutable::createFromFormat('!Y-m-d',$today);
      if($start&&$end)$h.='<dt>Dagen open (vanaf factuurdatum)</dt><dd>'.max(0,(int)$start->diff($end)->format('%r%a')).'</dd>';
      $due=\DateTimeImmutable::createFromFormat('!Y-m-d',(string)$row['due_date']);
      if($due&&$end&&$due<$end)$h.='<dt>Dagen achterstallig</dt><dd>'.(int)$due->diff($end)->format('%a').'</dd>';
    }
    return $h.'<dt>Moneybird</dt><dd>'.self::moneybirdFlag($row).'</dd></dl>';
  }

  public static function lineScript(): string {
    return <<<'JS'
(() => {
  'use strict';
  const body = document.getElementById('sales-lines');
  const add = document.getElementById('sales-add-line');
  const status = document.getElementById('sales-lines-status');
  if (!body || !add) return;
  let next = body.rows.length;
  const debtor=document.querySelector('[name="relation_id"]'),project=document.querySelector('select[name="office_project_id"]'),contact=document.querySelector('[name="contact_id"]'),preview=document.getElementById('sales-party-preview');
  const party=()=>{try{return JSON.parse(debtor.selectedOptions[0]?.dataset.party||'{}');}catch{return {};}};
  const fillParty=(selected)=>{
    if(!debtor||!contact||!preview)return;
    const customer=party();
    contact.replaceChildren(new Option('Geen contactpersoon','0'));
    for(const person of customer.contacts||[]){
      contact.add(new Option((person.given_name+' '+person.family_name).trim(),String(person.id)));
    }
    contact.value=String(selected||customer.contact_id||0);
    if(!contact.value)contact.value='0';
    preview.replaceChildren();
    const lines=customer.id
      ? [customer.legal_name||customer.display_name,customer.street,[customer.postal_code,customer.city].filter(Boolean).join(' '),customer.email]
      : ['Kies een debiteur voor het factuuradres.'];
    if(customer.id&&(!customer.street||!customer.postal_code||!customer.city)){
      lines.push('Factuuradres ontbreekt of is onvolledig in CRM.');
    }
    for(const line of lines){
      if(!line)continue;
      const paragraph=document.createElement('p');
      paragraph.textContent=line;
      preview.append(paragraph);
    }
  };
  if(debtor&&contact){debtor.addEventListener('change',()=>fillParty());if(project)project.addEventListener('change',()=>{let b={};try{b=JSON.parse(project.selectedOptions[0]?.dataset.billing||'{}');}catch{}debtor.value=String(b.relation_id||'');fillParty(b.contact_id);if(!b.relation_id&&preview)preview.textContent='Leg de factuurdebiteur bij het project vast of kies deze hier.';});fillParty(contact.dataset.selected);}
  const invoiceDate=document.getElementById('sales-invoice-date'),paymentDays=document.getElementById('sales-payment-days'),dueDate=document.getElementById('sales-due-date');
  const updateDueDate=()=>{
    const raw=paymentDays.value,date=invoiceDate.value;
    paymentDays.setCustomValidity('');
    if(!/^\d{1,4}$/.test(raw)||Number(raw)>3650){dueDate.value='';paymentDays.setCustomValidity('Vul 0 tot en met 3650 hele dagen in.');return;}
    if(!/^\d{4}-\d{2}-\d{2}$/.test(date)){dueDate.value='';return;}
    const parsed=new Date(date+'T00:00:00Z');
    if(!Number.isFinite(parsed.getTime())||parsed.toISOString().slice(0,10)!==date){dueDate.value='';return;}
    parsed.setUTCDate(parsed.getUTCDate()+Number(raw));
    const result=parsed.toISOString();dueDate.value=result.length===24?result.slice(0,10):'';
  };
  if(invoiceDate&&paymentDays&&dueDate){for(const field of [invoiceDate,paymentDays]){field.addEventListener('input',updateDueDate);field.addEventListener('change',updateDueDate);}updateDueDate();}
  const mode=document.getElementById('sales-price-mode'), term=document.getElementById('sales-term-basis'), termPercent=document.getElementById('sales-term-percent');
  const labor=document.getElementById('sales-labor'), gPercent=document.getElementById('sales-g-percent');
  const fixed=cents=>{const s=cents.toString().padStart(3,'0');return s.slice(0,-2)+'.'+s.slice(-2);};
  const decimal = (value, whole, places) => {
    value = value.trim().replace(',', '.');
    if (!(new RegExp('^\\d{1,' + whole + '}(?:\\.\\d{1,' + places + '})?$')).test(value)) return null;
    const [a, b = ''] = value.split('.');
    return BigInt(a + b.padEnd(places, '0'));
  };
  const money = cents => {
    const digits = cents.toString().padStart(3, '0');
    return '€ ' + digits.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',' + digits.slice(-2);
  };
  const update = () => {
    add.disabled = body.rows.length >= 100 || !!term;
    let termValid=true;
    if(term){
      const p=termPercent.value.trim()===''?null:decimal(termPercent.value,3,4);
      termValid=termPercent.value.trim()===''||(p!==null&&p>0n&&p<=1000000n);
      const recorded=term.dataset.plannedPercent===''?null:BigInt(term.dataset.plannedPercent);
      const amount=termValid?(p===null||p===recorded?BigInt(term.dataset.plannedNet):(BigInt(term.dataset.contractNet)*p+500000n)/1000000n):0n;
      body.rows[0].querySelector('[name$="[price]"]').value=fixed(amount);
    }
    let net = 0n, vat = 0n, valid = termValid;
    const taxes=new Map();
    for (const row of body.rows) {
      row.querySelector('[data-remove-line]').disabled = body.rows.length === 1 || !!term;
      const fields = suffix => row.querySelector('[name$="[' + suffix + ']"]');
      const description = fields('description').value.trim();
      const price = fields('price').value.trim();
      const empty = description === '' && price === '';
      const quantity = decimal(fields('quantity').value, 6, 3);
      const cents = decimal(price, 7, 2);
      const rate = fields('vat').value;
      const ok = empty || (quantity !== null && quantity > 0n && cents !== null && ['0', '9', '21'].includes(rate));
      let amount = 0n;
      if (!ok) valid = false;
      else if (!empty) {
        amount=(quantity*cents+500n)/1000n;
        let tax;
        if(mode.value==='incl'){const gross=amount,denominator=100n+BigInt(rate);amount=(gross*100n+denominator/2n)/denominator;tax=gross-amount;}
        else tax=(amount*BigInt(rate)+50n)/100n;
        net+=amount;vat+=tax;
        const subtotal=taxes.get(rate)||[0n,0n];taxes.set(rate,[subtotal[0]+amount,subtotal[1]+tax]);
      }
      row.querySelector('[data-line-net]').textContent = ok ? money(amount) : '—';
    }
    if (net + vat > 999999999999n) valid = false;
    for (const [id, cents] of [['sales-net', net], ['sales-vat', vat], ['sales-gross', net + vat]]) {
      document.getElementById(id).textContent = valid ? money(cents) : '—';
    }
    for(const rate of ['21','9','0']){
      const row=document.getElementById('sales-tax-'+rate),values=taxes.get(rate)||[0n,0n];row.hidden=!taxes.has(rate);
      row.querySelector('[data-tax-base]').textContent=valid?money(values[0]):'—';row.querySelector('[data-tax-amount]').textContent=valid?money(values[1]):'—';
    }
    document.getElementById('sales-price-label').textContent=mode.value==='incl'?'Prijs incl.':'Prijs excl.';
    const laborCents=labor.value.trim()===''?0n:decimal(labor.value,10,2),rate=gPercent.value.trim()===''?0n:decimal(gPercent.value,3,2);
    const allocationValid=valid&&laborCents!==null&&laborCents<=net&&rate!==null&&rate<=10000n&&(rate===0n||laborCents>0n);
    const g=allocationValid?(laborCents*rate+5000n)/10000n:0n;
    document.getElementById('sales-g-split').hidden=rate===0n&&allocationValid;
    document.getElementById('sales-g-amount').textContent=allocationValid?money(g):'—';document.getElementById('sales-ordinary-amount').textContent=allocationValid?money(net+vat-g):'—';
    if(term){
      document.getElementById('sales-summary-term-net').textContent=valid?money(net):'—';
      document.getElementById('sales-summary-percent').textContent=termPercent.value.trim()===''?'':'('+termPercent.value.trim().replace('.',',')+'%)';
      const remaining=BigInt(term.dataset.contractNet)-BigInt(term.dataset.previousNet)-net;
      document.getElementById('sales-summary-unbilled').textContent=valid&&remaining>=0n&&term.dataset.complete==='1'?money(remaining):'—';
      document.getElementById('sales-summary-due').textContent=valid&&term.dataset.complete==='1'?money(BigInt(term.dataset.previousOpen)+net+vat):'—';
    }
    status.textContent=!valid?'Controleer aantallen, prijzen en termijnpercentage.':!allocationValid?'Bepaal de arbeidsprijs en controleer het G-rekeningpercentage.':'';
  };
  add.addEventListener('click', () => {
    if (body.rows.length >= 100 || term) return;
    const row = body.rows[0].cloneNode(true);
    for (const field of row.querySelectorAll('input, select')) {
      field.name = field.name.replace(/lines\[\d+\]/, 'lines[' + next + ']');
      field.setAttribute('aria-label', field.getAttribute('aria-label').replace(/\d+/, String(next + 1)));
      field.value = field.name.endsWith('[quantity]') ? '1' : field.name.endsWith('[vat]') ? '21' : '';
    }
    row.querySelector('[data-remove-line]').setAttribute('aria-label', 'Regel ' + (next + 1) + ' verwijderen');
    next++;
    body.append(row);
    update();
    row.querySelector('input').focus();
  });
  body.addEventListener('click', event => {
    const button = event.target.closest('[data-remove-line]');
    if (!button || body.rows.length <= 1 || term) return;
    button.closest('tr').remove();
    update();
    add.focus();
  });
  body.addEventListener('input', update);
  body.addEventListener('change', update);
  for(const field of [mode,labor,gPercent,termPercent].filter(Boolean)){field.addEventListener('input',update);field.addEventListener('change',update);}
  update();
})();
JS;
  }
  private static function logo(): string {
    $asset=json_decode(file_get_contents(__DIR__.'/brebo-logo-web.json'),true,8,JSON_THROW_ON_ERROR);
    return '<img class="brand-logo" alt="BREBO" width="180" height="54" src="data:image/png;base64,'.self::e($asset['png']).'">';
  }
  private static function hidden(array $row,string $csrf,string $action): string {
    return '<input type="hidden" name="csrf" value="'.self::e($csrf).'"><input type="hidden" name="action" value="'.self::e($action).'"><input type="hidden" name="id" value="'.(int)$row['id'].'"><input type="hidden" name="revision" value="'.(int)$row['revision'].'">';
  }
  public static function render(array $rows,?array $invoice,array $customers,array $projects,array $history,string $csrf,bool $canWrite,bool $canSend,string $today,string $error='',bool $new=false,bool $canRemind=false,array $receipts=[],string $scriptNonce='',?array $draftPreview=null,array $terms=[],bool $termSelector=false,string $search='',string $statusFilter='',bool $canBankMatch=false): string {
    $e=self::e(...);$money=self::money(...);$base='/office-test/finance/verkoop';$editor=$invoice!==null||$new||$draftPreview!==null;
    $h='<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Verkoopfacturen · BREBO Office</title><link rel="stylesheet" href="/office-test/assets/office-sales.css"></head><body><main><nav class="sales-nav" aria-label="Finance"><a href="/office-test/finance">Finance-overzicht</a><a href="'.$base.'">Verkoopfacturen</a><a href="/office-test/finance/betaalcentrum">Bank</a>'.(OfficeSalesApproval::enabled()?'<a href="/office-test/finance/administratie">Administratie</a>':'').'</nav><header class="sales-heading"><div><p class="eyebrow">BREBO Office · Verkoop</p><h1>'.($editor?($new?'Nieuwe verkoopfactuur':'Verkoopfactuur'):'Verkoopfacturen').'</h1></div>'.($editor?'<a class="button secondary" href="'.$base.'">Terug naar overzicht</a>':($canWrite?'<div><a class="button" href="'.$base.'?terms=1">Factuur uit termijn</a> <a class="button secondary" href="'.$base.'?new=1">+ Losse factuur</a></div>':'')).'</header>';
    if($error!=='')$h.='<p class="error" role="alert">'.$e($error).'</p>';
    if($editor){
      $row=$draftPreview??$invoice??['id'=>0,'revision'=>0,'status'=>'draft','invoice_date'=>$today,'due_date'=>(new \DateTimeImmutable($today))->modify('+14 days')->format('Y-m-d'),'relation_id'=>'','office_project_id'=>'','reference'=>'','lines_json'=>'[]','net_cents'=>0,'vat_cents'=>0,'gross_cents'=>0];
      $row=OfficeSalesBilling::defaults($row);$source=$row['source_snapshot']===null?null:json_decode($row['source_snapshot'],true,32,JSON_THROW_ON_ERROR);$summary=$row['summary_json']===null?null:json_decode($row['summary_json'],true,32,JSON_THROW_ON_ERROR);
      $editable=$row['status']==='draft'&&$canWrite;$status=OfficeSalesService::status($row,$today);$lines=json_decode($row['lines_json'],true,32,JSON_THROW_ON_ERROR);$customer=$invoice===null?null:json_decode($invoice['customer_json'],true,32,JSON_THROW_ON_ERROR);if($invoice!==null&&(string)$invoice['relation_id']!==(string)$row['relation_id'])$customer=null;
      $h.='<div class="sales-workspace"><article class="invoice-paper" aria-label="Factuurdocument">';
      if($editable)$h.='<form id="sales-draft" method="post">'.self::hidden($row,$csrf,'save').'<input type="hidden" name="source_term_id" value="'.(int)($row['source_term_id']??0).'">';
      $h.='<header class="paper-heading">'.self::logo().'<div class="issuer"><p><strong>BREBO Bouw en Advies B.V.</strong><br>Plaza 25A<br>4782 SL Moerdijk</p><p>085 - 500 38 38<br>info@brebobv.nl<br>brebobv.nl</p><p>KvK: 92123139<br>BTW: NL865894607.B01<br>IBAN: NL19 ABNA 0894 3515 67</p></div></header><div class="invoice-customer">';
      if($editable){$h.='<label>Debiteur<select name="relation_id" required><option value="">Kies debiteur</option>';foreach($customers as $c)$h.='<option data-party="'.$e(json_encode($c,JSON_THROW_ON_ERROR)).'" value="'.(int)$c['id'].'" '.((string)$c['id']===(string)$row['relation_id']?'selected':'').'>'.$e($c['display_name']).'</option>';$h.='</select></label>';}
      if($editable){$selectedContact=$row['_contact_input']??($customer['contact_id']??0);$h.='<label>Contactpersoon<select name="contact_id" data-selected="'.$e($selectedContact).'"><option value="0">Geen contactpersoon</option></select></label><div id="sales-party-preview" aria-live="polite"></div>';}
      if($customer!==null&&!$editable)$h.='<p><strong>'.$e($customer['legal_name']?:$customer['display_name']).'</strong></p><p>'.(!empty($customer['contact_name'])?'T.a.v. '.$e($customer['contact_name']).'<br>':'').$e($customer['street']).'<br>'.$e($customer['postal_code'].' '.$customer['city']).'</p>';
      elseif (!$editable) $h.='<p class="small">Factuuradres niet beschikbaar.</p>';
      $h.='</div><h2 class="invoice-title">'.$e($row['invoice_number']??((int)$row['id']>0?'Concept #'.$row['id']:'Conceptfactuur')).'</h2>';
      if($editable){
        $days='14';
        try{$from=\DateTimeImmutable::createFromFormat('!Y-m-d',(string)$row['invoice_date'],new \DateTimeZone('UTC'));$to=\DateTimeImmutable::createFromFormat('!Y-m-d',(string)$row['due_date'],new \DateTimeZone('UTC'));if($from&&$to)$days=$from->diff($to)->format('%r%a');}catch(\Throwable){}
        $days=(string)($row['_payment_days_input']??$days);
        $h.='<fieldset class="edit-block"><legend>Factuurgegevens</legend><div class="invoice-meta"><div><label>Project<select name="office_project_id"'.($source!==null?' disabled':'').'><option value="">Losse factuur</option>';
        foreach($projects as $p)$h.='<option data-billing="'.$e(json_encode($p['billing']??[],JSON_THROW_ON_ERROR)).'" value="'.(int)$p['id'].'" '.((string)$p['id']===(string)$row['office_project_id']?'selected':'').'>'.$e($p['title']).'</option>';
        $h.='</select></label><label>Uw kenmerk / referentie<input name="reference" maxlength="255" value="'.$e($row['reference']).'"></label></div><div><label>Factuurdatum<input id="sales-invoice-date" type="date" name="invoice_date" required value="'.$e($row['invoice_date']).'"></label><label>Betalingstermijn (dagen)<input id="sales-payment-days" type="number" name="payment_days" min="0" max="3650" step="1" required value="'.$e($days).'"></label><label>Vervaldatum<input id="sales-due-date" type="date" name="due_date" readonly required value="'.$e($row['due_date']).'"></label></div></div></fieldset>';
        if($source!==null)$h.='<input type="hidden" name="office_project_id" value="'.(int)$row['office_project_id'].'">';
      }else {$context=OfficeSalesBilling::documentContext($row);$h.='<div class="invoice-meta"><div>'.($context['project']!==''?'<p>Project: '.$e($context['project']).'</p>':'').($context['contract']!==''?'<p>Contract: '.$e($context['contract']).'</p>':'').($row['reference']!==''?'<p>Uw kenmerk: '.$e($row['reference']).'</p>':'').'</div><div><p>Factuurdatum: '.$e($row['invoice_date']).'</p><p>Vervaldatum: '.$e($row['due_date']).'</p></div></div>';}
      if($editable){
        if($source!==null){
          $h.='<fieldset class="edit-block" id="sales-term-basis" data-contract-net="'.(int)$summary['contract_net_cents'].'" data-planned-net="'.OfficeSalesBilling::cents((string)$source['amount']).'" data-planned-percent="'.(isset($source['percentage']) ? OfficeSalesBilling::percent((string)$source['percentage'],4) : '').'" data-previous-net="'.(int)$summary['previous_net_cents'].'" data-previous-open="'.(int)$summary['previous_open_gross_cents'].'" data-complete="'.($summary['coverage_complete']?'1':'0').'"><legend>Project en termijn</legend><p>Contract: '.$e($source['contract_number']).'</p><p><strong>Aanneemsom excl. btw: '.$money((int)$summary['contract_net_cents']).'</strong></p><p>Termijn '.(int)$source['term_number'].' · '.$e($source['description']).'</p><label>Percentage van de aanneemsom<input id="sales-term-percent" name="term_percent" inputmode="decimal" value="'.$e($row['_term_percent_input']??($row['term_percent_units']===null?'':OfficeSalesBilling::percentText((int)$row['term_percent_units'],4))).'"></label><p class="small">Zonder percentage wordt het vastgelegde termijnbedrag gebruikt. Het termijnschema zelf blijft behouden.</p><input type="hidden" id="sales-price-mode" name="price_mode" value="excl"></fieldset>';
        }else $h.='<label>Prijsinvoer<select id="sales-price-mode" name="price_mode"><option value="excl" '.($row['price_mode']==='excl'?'selected':'').'>Exclusief btw</option><option value="incl" '.($row['price_mode']==='incl'?'selected':'').'>Inclusief btw</option></select></label>';
      }
      $h.=($editable?'<fieldset class="edit-block"><legend>Factuurregels</legend>':'').'<div class="scroll" role="region" aria-label="Factuurregels" tabindex="0"><table class="invoice-lines"><thead><tr><th>Omschrijving</th><th>Aantal</th><th id="sales-price-label">Prijs '.$e($row['price_mode']).'.</th><th>Btw %</th><th>Bedrag excl.</th><th><span class="small">'.($editable?'':'').'</span></th></tr></thead><tbody'.($editable?' id="sales-lines"':'').'>';
      for($i=0;$i<($editable?max(1,count($lines)):count($lines));$i++){
        $l=$lines[$i]??[];
        if($editable){
          $h.='<tr><td><input aria-label="Omschrijving regel '.($i+1).'" name="lines['.$i.'][description]" maxlength="1000" '.($source!==null?'readonly':'').' value="'.$e($l['description']??'').'"></td><td><input aria-label="Aantal regel '.($i+1).'" name="lines['.$i.'][quantity]" inputmode="decimal" '.($source!==null?'readonly':'').' value="'.$e($l['quantity']??'1').'"></td><td><input aria-label="Prijs regel '.($i+1).'" name="lines['.$i.'][price]" inputmode="decimal" '.($source!==null?'readonly':'').' value="'.$e($l['price']??'').'"></td><td><select aria-label="Btw regel '.($i+1).'" name="lines['.$i.'][vat]">';
          foreach(['21','9','0'] as $rate)$h.='<option '.(($l['vat']??'21')===$rate?'selected':'').'>'.$rate.'</option>';
          $h.='</select></td><td class="amount" data-line-net>'.$money((int)($l['net_cents']??0)).'</td><td><button class="remove-line" type="button" data-remove-line aria-label="Regel '.($i+1).' verwijderen">×</button></td></tr>';
        }else $h.='<tr><td>'.$e($l['description']).'</td><td>'.$e($l['quantity']).'</td><td>€ '.$e(str_replace('.',',',$l['price'])).'</td><td>'.$e($l['vat']).'%</td><td class="amount">'.$money((int)$l['net_cents']).'</td><td></td></tr>';
      }
      $h.='</tbody></table></div>';
      if($editable)$h.='<div class="lines-tools"><button class="secondary" type="button" id="sales-add-line">+ Regel toevoegen</button><span class="small" id="sales-lines-status" role="status" aria-live="polite"></span></div><p class="small">0% is het normale nultarief. Verlegd en vrijgesteld worden nog niet ondersteund.</p></fieldset>';
      if($editable)$h.='<fieldset class="edit-block"><legend>Arbeid en G-rekening</legend><div class="billing-fields"><label>Arbeidsprijs excl. btw<input id="sales-labor" name="labor_amount" inputmode="decimal" value="'.$e($row['_labor_input']??((int)$row['labor_cents']===0?'':OfficeSalesBilling::decimal((int)$row['labor_cents']))).'"></label><label>G-rekeningpercentage van arbeid<input id="sales-g-percent" name="g_percent" inputmode="decimal" value="'.$e($row['_g_percent_input']??((int)$row['g_rate_units']===0?'':OfficeSalesBilling::percentText((int)$row['g_rate_units']))).'"></label></div><label>Bevestigd G-rekeningnummer<input name="g_iban" maxlength="34" value="'.$e($row['g_iban']).'"></label><p class="small">Het percentage geldt alleen voor de arbeidsprijs van deze factuur, exclusief btw. Laat het percentage leeg als de G-rekening niet wordt gebruikt.</p></fieldset>';
      $taxes=OfficeSalesBilling::taxes($lines);
      $h.='<div class="invoice-totals"><div><span>Subtotaal excl. btw</span><span id="sales-net">'.$money((int)$row['net_cents']).'</span></div>';
      foreach(['21','9','0'] as $rate){$tax=$taxes[$rate]??['net_cents'=>0,'vat_cents'=>0];$h.='<div id="sales-tax-'.$rate.'"'.(!isset($taxes[$rate])?' hidden':'').'><span>Btw '.$rate.'% <small>over <span data-tax-base>'.$money((int)$tax['net_cents']).'</span></small></span><span data-tax-amount>'.$money((int)$tax['vat_cents']).'</span></div>';}
      $h.='<div><span>Totaal btw</span><span id="sales-vat">'.$money((int)$row['vat_cents']).'</span></div><div class="grand"><span>Totaal</span><span id="sales-gross">'.$money((int)$row['gross_cents']).'</span></div><div class="g-split" id="sales-g-split"'.((int)$row['g_cents']===0?' hidden':'').'><div><span>Naar G-rekening</span><span id="sales-g-amount">'.$money((int)$row['g_cents']).'</span></div><div><span>Naar gewone rekening</span><span id="sales-ordinary-amount">'.$money((int)$row['gross_cents']-(int)$row['g_cents']).'</span></div></div></div>';
      if($summary!==null&&$source!==null){
        $complete=(bool)$summary['coverage_complete'];
        $h.='<section class="contract-summary"><h3>Aanneemsom en termijnen</h3><dl><dt>Aanneemsom excl. btw</dt><dd>'.$money((int)$summary['contract_net_cents']).'</dd><dt>Deze termijn <span id="sales-summary-percent">'.($row['term_percent_units']===null?'':'('.$e(OfficeSalesBilling::percentText((int)$row['term_percent_units'],4)).'%)').'</span> excl. btw</dt><dd id="sales-summary-term-net">'.$money((int)$row['net_cents']).'</dd><dt>Eerder gefactureerd excl. btw</dt><dd>'.$money((int)$summary['previous_net_cents']).'</dd><dt>Geregistreerd betaald incl. btw</dt><dd>'.$money((int)$summary['paid_gross_cents']).'</dd><dt>Openstaand incl. deze termijn, incl. btw</dt><dd id="sales-summary-due">'.($complete?$money((int)$summary['due_including_current_gross_cents']):'Niet volledig beschikbaar').'</dd><dt>Nog te factureren na deze termijn, excl. btw</dt><dd id="sales-summary-unbilled">'.($complete?$money((int)$summary['unbilled_after_net_cents']):'Niet volledig beschikbaar').'</dd></dl><p class="small">Stand van gekoppelde termijnfacturen en geregistreerde ontvangsten bij opslaan.'.(!$complete?' Eerdere gefactureerde termijnen zijn nog niet allemaal gekoppeld.':'').'</p></section>';
      }
      $closing=in_array($row['status'],['draft','archived'],true)?'Dit is een '.($row['status']==='archived'?'gearchiveerde ':'').'conceptfactuur. Nog niet verzonden; geen betaalverzoek.':((int)$row['g_cents']>0?'Betaal '.$money((int)$row['g_cents']).' naar G-rekening '.$e($row['g_iban']).' en '.$money((int)$row['gross_cents']-(int)$row['g_cents']).' naar NL19 ABNA 0894 3515 67, onder vermelding van het factuurnummer.':'Wij verzoeken u het bedrag voor de vervaldatum over te maken op rekeningnummer NL19 ABNA 0894 3515 67 onder vermelding van het factuurnummer.');
      $h.='<div class="closing"><strong>Afsluiting</strong><p>'.$closing.'</p></div><footer class="paper-footer">Op onze facturen zijn onze algemene voorwaarden van toepassing.</footer>';
      if($editable)$h.='</form>';
      $h.='</article><aside class="invoice-sidebar" aria-label="Factuurinformatie en acties"><section class="side-card"><h2>Factuurstatus</h2>'.self::statusBadge($row,$today,true).'<h2 class="sales-info-title">Factuurinformatie</h2>'.self::factInfo($row,$customer,$projects,$today).'</section><section class="side-card"><h2>Factuuracties</h2>';
      if($editable)$h.='<p>Wijzigingen bewaren met Concept opslaan.</p><button type="submit" form="sales-draft">Concept opslaan</button>';
      if($invoice!==null)$h.='<a class="button secondary" href="'.$base.'?id='.(int)$row['id'].'&amp;preview=pdf" target="_blank" rel="noopener">PDF inzien</a><a class="button secondary" href="'.$base.'?id='.(int)$row['id'].'&amp;download=pdf">PDF downloaden</a><p>'.(!empty($invoice['_issued_document'])?'Vastgezette Office-uitgifte-PDF · '.$e($invoice['_issued_document']['archived_at']):(!empty($invoice['invoice_number'])?'Gereconstrueerde Office-PDF; geen vastgezette uitgifte beschikbaar.':'PDF van de laatst opgeslagen conceptversie.')).'</p>';
      else $h.='<p>Sla het concept op om een PDF te downloaden.</p>';
      if($canBankMatch&&$invoice!==null&&in_array($invoice['status']??null,['sent','reminder_sending','reconciliation_required'],true))$h.='<p><a class="button secondary" href="/office-test/finance/betaalcentrum?match_type=sale&amp;match_id='.(int)$invoice['id'].'#bank-matches">Zoek bankmutaties</a></p>';
      if($invoice!==null&&($invoice['status']??null)==='sent'&&!empty($invoice['invoice_number']))$h.='<a class="button secondary" href="'.$base.'?id='.(int)$invoice['id'].'&amp;download=ubl">UBL downloaden (XML)</a><p class="small">Lokale UBL 2.1-export; geen Peppol. Controleer import en eventuele G-rekeningsplitsing bij de ontvanger.</p>';
      if($invoice!==null&&$editable&&!isset($row['_unsaved'])&&empty($row['source_term_id'])&&empty($row['source_contract_id']))$h.='<details><summary>Concept verwijderen</summary><form method="post">'.self::hidden($row,$csrf,'archive_draft').'<p>Verwijdert het concept uit de actieve lijst; de historie blijft behouden.</p><label>Reden<input name="reason" maxlength="500" required></label><label><input type="checkbox" name="confirmed" value="yes" required> Concept archiveren</label><button>Concept verwijderen</button></form></details>';
      if($invoice!==null&&$editable&&!empty($row['source_term_id']))$h.='<p>Termijnconcept verwijderen vereist controle van de contractreservering.</p>';
      if($invoice!==null)$h.=self::actions($row,$customer??json_decode($invoice['customer_json'],true,32,JSON_THROW_ON_ERROR),$csrf,$canWrite,$canSend&&!isset($row['_unsaved']),$canRemind,$status,$today);
      $h.='</section><section class="side-card"><h2>Interne notitie</h2><p>Alleen intern zichtbaar; niet op de factuur of in Moneybird.</p>';
      if($invoice!==null&&$canWrite&&!isset($row['_unsaved']))$h.='<form method="post">'.self::hidden($row,$csrf,'internal_note').'<label>Notitie<textarea name="note" maxlength="2000" required></textarea></label><button>Notitie toevoegen</button></form>';
      elseif($invoice===null)$h.='<p>Sla eerst het concept op.</p>';
      $h.='</section><section class="side-card"><h2>Historie</h2>';
      if($invoice===null)$h.='<p>Nieuw concept. Nog niet opgeslagen.</p>';
      elseif(!empty($invoice['_office_history'])){
        $names=['draft_saved'=>'Concept opgeslagen','approval_requested'=>'Goedkeuring aangevraagd','invoice_approved'=>'Factuur goedgekeurd','invoice_requested'=>'Factuuruitgifte gestart','invoice_sent'=>'Factuuruitgifte bevestigd','reminder_requested'=>'Herinnering gestart','reminder_sent'=>'Herinnering bevestigd','issued_pdf_archived'=>'Definitieve PDF gearchiveerd','manual_receipt_recorded'=>'Ontvangst vastgelegd','internal_note_added'=>'Interne notitie','reconciliation_required'=>'Verzendstatus controleren','draft_archived'=>'Concept gearchiveerd'];
        $h.='<ul class="activity">';
        foreach($invoice['_office_history'] as $event){
          $h.='<li><strong>'.$e($names[$event['event']]??$event['event']).'</strong><time>'.$e($event['created_at']).'</time><span>Medewerker #'. $e($event['operator_id']).'</span>';
          if($event['event']==='internal_note_added'){$detail=json_decode($event['detail_json'],true);$h.='<p class="sales-message">'.$e($detail['note']??'').'</p>';}
          $h.='</li>';
        }
        $h.='</ul>';
        // Audit events identify the actor and action; the dedicated records retain the actual evidence.
        if($history!==[]){
          $h.='<details><summary>Verzendpogingen ('.count($history).')</summary><ul class="activity">';
          foreach($history as $event)$h.='<li><strong>'.$e($event['operation']==='invoice'?'Factuur':'Herinnering').' · '.$e(self::LABELS[$event['status']]??$event['status']).'</strong><time>'.$e($event['created_at']).'</time>'.$e($event['recipient']).'</li>';
          $h.='</ul></details>';
        }
        if($receipts!==[]){
          $h.='<h3>Ontvangsten</h3><ul class="activity">';
          foreach($receipts as $receipt)$h.='<li><strong>Ontvangst '.$money((int)$receipt['amount_cents']).'</strong><time>'.$e($receipt['receipt_date']).'</time>'.$e($receipt['evidence_reference']).' · Handmatig vastgelegd'.(isset($receipt['operator_id'])?'<span>Medewerker #'.$e($receipt['operator_id']).'</span>':'').'</li>';
          $h.='</ul>';
        }
      }else{
        $h.='<ul class="activity"><li><strong>Factuur aangemaakt</strong>'.(isset($row['created_at'])?'<time>'.$e($row['created_at']).'</time>':'').'</li>';
        foreach($history as $event)$h.='<li><strong>'.$e($event['operation']==='invoice'?'Factuur':'Herinnering').' · '.$e(self::LABELS[$event['status']]??$event['status']).'</strong><time>'.$e($event['created_at']).'</time>'.$e($event['recipient']).'</li>';
        foreach($receipts as $receipt)$h.='<li><strong>Ontvangst '.$money((int)$receipt['amount_cents']).'</strong><time>'.$e($receipt['receipt_date']).'</time>'.$e($receipt['evidence_reference']).' · Handmatig vastgelegd</li>';
        $h.='</ul>';if($history===[])$h.='<p>Nog niet verzonden.</p>';
      }
      $h.='</section></aside></div><div class="save-bar"><a class="button secondary" href="'.$base.'">Terug naar overzicht</a>'.($editable?'<button type="submit" form="sales-draft">Concept opslaan</button>':'').'</div>';
    }elseif($termSelector){
      $h.='<section class="overview"><h2>Factuur uit projecttermijn</h2><p class="small">Kies een beschikbare termijn uit een toegankelijk project.</p><div class="scroll"><table><thead><tr><th>Project</th><th>Contract</th><th>Termijn</th><th>Bedrag excl. btw</th><th></th></tr></thead><tbody>';
      foreach($terms as $term)$h.='<tr><td>'.$e($term['project_title']).'</td><td>'.$e($term['contract_number']).'</td><td>'.(int)$term['term_number'].' · '.$e($term['description']).'</td><td>'.$money(OfficeSalesBilling::cents((string)$term['amount'])).'</td><td><a class="button secondary" href="'.$base.'?from_term='.(int)$term['id'].'">Factuur maken</a></td></tr>';
      if($terms===[])$h.='<tr><td class="empty" colspan="5">Geen beschikbare termijnen. Leg eerst een project, contract en termijnschema vast.</td></tr>';
      $h.='</tbody></table></div></section>';
    }else{
      $filters=[''=>'Actieve facturen','draft'=>'Concept','approval_pending'=>'Wacht op goedkeuring','approved'=>'Goedgekeurd','sent'=>'Openstaand','overdue'=>'Vervallen','partially_paid'=>'Deels betaald','paid'=>'Betaald','sending'=>'Verzending gestart','reminder_sending'=>'Herinnering wordt verstuurd','reconciliation_required'=>'Verzenduitkomst controleren','archived'=>'Archief'];
      if(!array_key_exists($statusFilter,$filters))$statusFilter='';
      $h.='<section class="overview"><h2>Facturenoverzicht</h2><p class="small">De laatste 200 toegankelijke facturen. Concepten zijn nog geen omzet.</p><form class="sales-filters" method="get" action="'.$base.'"><label>Zoeken<input type="search" name="q" maxlength="150" value="'.$e($search).'" placeholder="Factuurnummer of debiteur"></label><label>Status<select name="status">';
      foreach($filters as $key=>$label)$h.='<option value="'.$e($key).'"'.($key===$statusFilter?' selected':'').'>'.$e($label).'</option>';
      $h.='</select></label><button type="submit">Zoeken</button><a class="button secondary" href="'.$base.'">Wis filters</a></form><div class="scroll"><table><thead><tr><th>Factuur</th><th>Debiteur</th><th>Factuurdatum</th><th>Vervalt</th><th>Incl. btw</th><th>Betaald</th><th>Openstaand</th><th>Status</th><th>Moneybird</th><th>Acties</th></tr></thead><tbody>';
      $shown=0;
      foreach($rows as $row){
        $c=json_decode($row['customer_json'],true,32,JSON_THROW_ON_ERROR);$status=OfficeSalesService::status($row,$today);
        if($statusFilter===''?$status==='archived':(in_array($statusFilter,['sending','reminder_sending','reconciliation_required'],true)?$status!==$statusFilter:OfficeSalesService::displayStatus($row,$today)!==$statusFilter))continue;
        $number=$row['invoice_number']??('Concept #'.$row['id']);
        if($search!==''&&stripos($number.' '.$c['display_name'].' '.($c['legal_name']??'').' '.$row['reference'],$search)===false)continue;
        $shown++;$url=$base.'?id='.(int)$row['id'];
        $issued=!empty($row['invoice_number'])&&in_array($row['status'],['sent','reminder_sending','reconciliation_required'],true);
        $h.='<tr><td><a href="'.$url.'">'.$e($number).'</a></td><td>'.$e($c['display_name']).'</td><td>'.$e($row['invoice_date']).'</td><td>'.$e($row['due_date']).'</td><td>'.$money((int)$row['gross_cents']).'</td><td>'.($issued?$money((int)$row['paid_cents']):'—').'</td><td>'.($issued?$money(max(0,(int)$row['gross_cents']-(int)$row['paid_cents'])):'—').'</td><td>'.self::statusBadge($row,$today).'</td><td>'.self::moneybirdFlag($row).'</td><td><div class="sales-row-actions"><a class="button secondary" href="'.$url.'">'.($canWrite&&$status==='draft'?'Openen / bewerken':'Openen').'</a><a class="button secondary" href="'.$url.'&amp;preview=pdf" target="_blank" rel="noopener">PDF inzien</a><a class="button secondary" href="'.$url.'&amp;download=pdf">PDF</a></div></td></tr>';
      }
      if($shown===0)$h.='<tr><td class="empty" colspan="10">Geen verkoopfacturen gevonden.</td></tr>';
      $h.='</tbody></table></div></section>';
    }
    $h.='</main>';
    if($canWrite&&($new||($invoice['status']??'')==='draft'))$h.='<script nonce="'.$e($scriptNonce).'">'.self::lineScript().'</script>';
    return $h.'</body></html>';
  }
  private static function actions(array $row,array $customer,string $csrf,bool $canWrite,bool $canSend,bool $canRemind,string $status,string $today): string {
    $e=self::e(...);$money=self::money(...);$h='';
    if($canWrite&&$status==='draft'&&OfficeSalesApproval::enabled()&&!isset($row['_unsaved'])){
      $a=$row['_approval']??null;$message=$a['message']??"Geachte heer/mevrouw,\n\nHierbij ontvangt u onze factuur.\n\nMet kleurrijke groet,\nBREBO Bouw en Advies B.V.";
      $h.='<h3>Goedkeuring en verzending</h3><p>'.($a?($a['state']==='approved'?'Concept goedgekeurd.':'Wacht op goedkeuring.'):'Vraag goedkeuring voor deze opgeslagen conceptversie.').'</p>';
      if($a){$h.='<p>Ontvanger: '.$e($a['recipient']).'</p><p class="sales-message">'.$e($a['message']).'</p>';if($a['state']==='pending')$h.='<form method="post">'.self::hidden($row,$csrf,'approve').'<label><input type="checkbox" name="confirmed" value="yes" required> Factuur, ontvanger en bericht gecontroleerd</label><button>Concept goedkeuren</button></form>';elseif($canSend)$h.='<form method="post">'.self::hidden($row,$csrf,'invoice').'<input type="hidden" name="recipient" value="'.$e($a['recipient']).'"><input type="hidden" name="message" value="'.$e($a['message']).'"><label><input type="checkbox" name="confirmed" value="yes" required> Goedgekeurde factuur nu per e-mail verzenden</label><button>Factuur verzenden</button></form>';}
      if(!$canSend)$h.='<p>Verzenden wordt beschikbaar nadat de verzendkoppeling en btw-koppeling zijn gecontroleerd.</p>';
      $h.='<details><summary>'.($a?'Ontvanger of bericht aanpassen':'Goedkeuring aanvragen').'</summary><form method="post">'.self::hidden($row,$csrf,'request_approval').'<label>Factuur e-mailadres<input type="email" name="recipient" required value="'.$e($a['recipient']??$customer['email']).'"></label><label>Bericht<textarea name="message" maxlength="10000" required>'.$e($message).'</textarea></label><button>Ter goedkeuring aanbieden</button></form></details>';
    }
    if($canWrite&&in_array($status,['draft','overdue'],true)&&!($status==='draft'&&OfficeSalesApproval::enabled())){
      $operation=$status==='draft'?'invoice':'reminder';$caption=$operation==='invoice'?'Factuur verzenden':'Herinnering versturen';
      if(!$canSend||($operation==='reminder'&&!$canRemind))$h.='<p>Verzenden wordt beschikbaar nadat de verzendkoppeling en btw-koppeling zijn gecontroleerd.</p>';
      else{
        $message=$operation==='invoice'?"Geachte heer/mevrouw,\n\nHierbij ontvangt u onze factuur.\n\nMet kleurrijke groet,\nBREBO Bouw en Advies B.V.":"Geachte heer/mevrouw,\n\nVolgens onze administratie staat factuur ".$row['invoice_number'].' met vervaldatum '.$row['due_date'].' nog open voor '.$money((int)$row['gross_cents']-(int)$row['paid_cents']).". Wilt u deze voldoen?\n\nMet kleurrijke groet,\nBREBO Bouw en Advies B.V.";
        $h.='<details><summary>'.$caption.'</summary><form method="post">'.self::hidden($row,$csrf,$operation).'<label>Verzenden naar<input type="email" required name="recipient" value="'.$e($customer['email']).'"></label><label>Bericht<textarea name="message" maxlength="10000">'.$e($message).'</textarea></label><label><input type="checkbox" name="confirmed" value="yes" required> Ontvanger, factuurregels, btw en bedrag gecontroleerd</label><button>'.$caption.'</button></form></details>';
      }
    }
    if($canWrite&&in_array($status,['sent','overdue','partially_paid'],true)){
      $outstanding=(int)$row['gross_cents']-(int)$row['paid_cents'];
      $h.='<details><summary>Ontvangst vastleggen</summary><p>Leg alleen een bedrag vast dat je in de bankadministratie hebt gecontroleerd.</p><form method="post">'.self::hidden($row,$csrf,'receipt').'<label>Ontvangen bedrag<input name="receipt_amount" inputmode="decimal" required value="'.intdiv($outstanding,100).'.'.sprintf('%02d',$outstanding%100).'"></label><label>Ontvangstdatum<input type="date" name="receipt_date" required value="'.$e($today).'"></label>'.(OfficeSalesApproval::enabled()?'<label>Rekeningsoort<select name="account_bucket"><option value="regular">Gewone rekening</option><option value="g">G-rekening</option></select></label>':'').'<label>Bankreferentie<input name="evidence_reference" maxlength="128" required></label><label><input type="checkbox" name="confirmed" value="yes" required> Ontvangst en factuur gecontroleerd in de bankadministratie</label><button>Ontvangst vastleggen</button></form></details>';
    }
    return $h;
  }
}
