<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;
use PDO;
use Brebo\Office\Sales\OfficeSalesBilling;
use Brebo\Office\Sales\OfficeSalesService;
/** Office-native sales only. No provider calls, journal writes or bank balance inference. */
final class OfficeFinanceSalesOverview {
  private static function scope(string $alias): string {
    return "(($alias.office_project_id IS NULL AND $alias.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_memberships m WHERE m.project_id=$alias.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage')))";
  }
  public static function read(PDO $db,string $operatorId,?int $projectId,string $today): array {
    if(!(new OfficeFinanceAccess($db,$operatorId))->allows())throw new \DomainException('Finance access required');
    $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$today,new \DateTimeZone('UTC'));
    if(!$date||$date->format('Y-m-d')!==$today)throw new \InvalidArgumentException('Invalid reporting date');
    if($projectId!==null){$q=$db->prepare("SELECT 1 FROM office_project_memberships WHERE project_id=? AND operator_id=? AND permission IN ('read','manage') LIMIT 1");$q->execute([$projectId,$operatorId]);if(!$q->fetchColumn())throw new \DomainException('Project unavailable');}
    $where=self::scope('i');$args=[$operatorId,$operatorId];if($projectId!==null){$where.=' AND i.office_project_id=?';$args[]=$projectId;}
    // Aggregate every accessible record, rather than the 200-item sales list.
    $q=$db->prepare("SELECT i.invoice_date,i.due_date,i.net_cents,i.gross_cents,i.paid_cents,i.status,i.invoice_number FROM office_finance_sales_invoice i WHERE $where");$q->execute($args);
    $result=['receipts_by_days'=>[30=>0,60=>0,90=>0],'available'=>true,'as_of'=>$today,'year'=>substr($today,0,4),'ytd_net_cents'=>0,'outstanding_gross_cents'=>0,'overdue_gross_cents'=>0,'paid_gross_cents'=>0,'draft_gross_cents'=>0,'draft_net_cents'=>0,'draft_count'=>0,'outstanding_count'=>0,'overdue_count'=>0,'unbilled_net_cents'=>null,'contracts_complete'=>false,'ageing'=>['1–30'=>0,'31–60'=>0,'61–90'=>0,'90+'=>0]];
    while($i=$q->fetch(PDO::FETCH_ASSOC)){
      if($i['status']==='draft'){$result['draft_net_cents']+=(int)$i['net_cents'];$result['draft_gross_cents']+=(int)$i['gross_cents'];$result['draft_count']++;continue;}
      if(($i['invoice_number']??'')===''||!in_array($i['status'],['sent','reminder_sending','reconciliation_required'],true))continue;
      if(substr($i['invoice_date'],0,4)===$result['year']&&$i['invoice_date']<=$today)$result['ytd_net_cents']+=(int)$i['net_cents'];
      $result['paid_gross_cents']+=(int)$i['paid_cents'];$open=max(0,(int)$i['gross_cents']-(int)$i['paid_cents']);
      if($open===0)continue;$result['outstanding_gross_cents']+=$open;$result['outstanding_count']++;
      foreach([30,60,90] as $days)if($i['due_date']<=$date->modify('+'.$days.' days')->format('Y-m-d'))$result['receipts_by_days'][$days]+=$open;
      if($i['due_date']<$today){$result['overdue_gross_cents']+=$open;$result['overdue_count']++;$age=(int)$date->diff(new \DateTimeImmutable($i['due_date'],new \DateTimeZone('UTC')))->days;$bucket=$age<=30?'1–30':($age<=60?'31–60':($age<=90?'61–90':'90+'));$result['ageing'][$bucket]+=$open;}
    }
    try{
      require_once dirname(__DIR__).'/Project/OfficeProjectContractRepository.php';
      require_once dirname(__DIR__).'/Sales/OfficeSalesService.php';
      $result=array_replace($result,self::contracts($db,$operatorId,$projectId));
    }catch(\PDOException){/* Native invoices stay readable when the contract source is absent. */}
    require_once __DIR__.'/OfficeFinanceCostReadiness.php';
    $result['costs']=OfficeFinanceCostReadiness::read($db,$operatorId,$projectId,$today);
    if($projectId===null&&getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'){require_once __DIR__.'/Center/Report.php';$result['center']=(new \Brebo\Office\Finance\Center\Report($db,$operatorId))->read($today);}
    return $result;
  }
  /** Contract balances span all invoice years. A draft reserves a term but earns no revenue. */
  private static function contracts(PDO $db,string $operatorId,?int $projectId): array {
    $billable=\Brebo\Office\Project\OfficeProjectContractRepository::billableStatusesSql();
    $where="c.currency='EUR' AND c.status IN ($billable,'draft')
      AND EXISTS (SELECT 1 FROM office_project_memberships m WHERE m.project_id=c.office_project_id
        AND m.operator_id=? AND m.permission IN ('read','manage'))";
    $args=[$operatorId];
    if ($projectId!==null) {$where.=' AND c.office_project_id=?';$args[]=$projectId;}
    $issued="i.invoice_number IS NOT NULL AND i.invoice_number<>'' AND i.status IN ('sent','reminder_sending','reconciliation_required')";
    // EXISTS counts each invoice once, even with repeated membership or link evidence.
    $linked="FROM office_finance_sales_invoice i WHERE i.office_project_id=c.office_project_id
      AND EXISTS (SELECT 1 FROM office_finance_sales_context x WHERE x.invoice_id=i.id AND x.source_contract_id=c.id)";
    $q=$db->prepare("SELECT c.id,c.office_project_id,c.contract_amount,c.status,
      (SELECT COALESCE(SUM(i.net_cents),0) $linked AND $issued) AS issued_net,
      (SELECT COALESCE(SUM(i.net_cents),0) $linked AND i.status='draft') AS draft_net,
      (SELECT COALESCE(SUM(i.net_cents),0) $linked) AS reserved_net,
      EXISTS (SELECT 1 FROM office_project_terms t WHERE t.contract_id=c.id AND t.status IN ('invoiced','paid')
        AND NOT EXISTS (SELECT 1 FROM office_finance_sales_context x JOIN office_finance_sales_invoice i ON i.id=x.invoice_id
          WHERE x.source_term_id=t.id AND x.source_contract_id=c.id AND i.office_project_id=c.office_project_id AND $issued)) AS missing
      FROM office_project_contracts c WHERE $where ORDER BY c.office_project_id,c.id");
    $q->execute($args);
    $contracts=$q->fetchAll(PDO::FETCH_ASSOC);
    try {
      $terms=(new OfficeSalesService($db,$operatorId))->selectableTermAmounts($projectId);
    } catch (\PDOException) {
      // A missing schedule or invalid term must never become a zero or hide the contract.
      $terms=null;
    }
    $rows=[];$drafts=0;$complete=true;$sum=0;
    foreach ($contracts as $c) {
      if ($c['status']==='draft') {++$drafts;continue;}
      $id=(int)$c['id'];
      if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D',(string)$c['contract_amount'])) {$complete=false;continue;}
      $amount=OfficeSalesBilling::cents((string)$c['contract_amount'],13);
      $issuedNet=(int)$c['issued_net'];
      $remaining=$amount-$issuedNet;
      if ((int)$c['missing'] || $issuedNet<0 || $remaining<0 || $remaining>PHP_INT_MAX-$sum
          || (int)$c['draft_net']<0 || (int)$c['draft_net']>$remaining) {
        $complete=false;continue;
      }
      $sum+=$remaining;
      $free=$terms===null ? null : (array_key_exists($id,$terms) ? $terms[$id] : 0);
      $reserved=(int)$c['reserved_net'];
      if ($reserved<$issuedNet || $reserved>$amount || ($free!==null && $free>$amount-$reserved)) $free=null;
      $rows[]=['project_id'=>(int)$c['office_project_id'],'contract_id'=>$id,'amount'=>$amount,
        'issued'=>$issuedNet,'remaining'=>$remaining,'draft'=>(int)$c['draft_net'],'selectable'=>$free];
    }
    if (!$rows && $drafts>0) $complete=false;
    return ['draft_contract_count'=>$drafts,'contract_rows'=>$complete ? $rows : null,
      'contracts_complete'=>$complete,'unbilled_net_cents'=>$complete ? $sum : null];
  }

  private static function money(int $cents): string {$sign=$cents<0?'-':'';$cents=abs($cents);return $sign.'€ '.number_format(intdiv($cents,100),0,',','.').','.sprintf('%02d',$cents%100);}
  public static function cards(array $sales,string $salesUrl): string {
    $e=static fn(mixed $v): string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$ok=($sales['available']??false)===true;
    $definitions=[
      ['Omzet YTD','ytd_net_cents','Verzonden Office-verkoopfacturen met factuurdatum in dit jaar, exclusief btw. Concepten tellen niet mee.'],
      ['Openstaande verkoopfacturen','outstanding_gross_cents','Verzonden facturen minus geregistreerde ontvangsten, inclusief btw.'],
      ['Vervallen verkoopfacturen','overdue_gross_cents','Openstaande bedragen waarvan de vervaldatum is verstreken, inclusief btw.'],
      ['Conceptfacturen','draft_gross_cents','Nog niet verzonden. Inclusief btw; geen omzet of ontvangen betaling.'],
      ['Resterende contractwaarde','unbilled_net_cents','Vrijgegeven aanneemsommen min gekoppelde verkoopfacturen, excl. btw. Inclusief gekoppelde concepten en toekomstige termijnen. Meerwerk buiten het contract is uitgesloten.'],
      ['Brutomarge','gross_margin_cents','Managementmarge na geboekte directe kosten en gewaardeerde goedgekeurde uren; bevestig eerst de complete kostengrondslag.'],
      ['Bedrijfsresultaat YTD','operating_result_cents','Managementresultaat na geboekte directe kosten, arbeid en overhead; bevestig eerst de complete kostengrondslag.'],
    ];$html='';
    foreach(['gross_margin_cents','operating_result_cents'] as $metric)if(isset($sales['center'][$metric]))$sales[$metric]=$sales['center'][$metric];
    foreach($definitions as [$label,$key,$reason]){
      $value=$ok&&$key!==null&&isset($sales[$key])?self::money((int)$sales[$key]):'Niet beschikbaar';
      if(!$ok&&$key!==null)$reason='Office-verkoopadministratie is nog niet beschikbaar.';
      if($ok&&$key==='unbilled_net_cents'&&($sales['contracts_complete']??false)!==true)$reason='Contractbron ontbreekt of eerdere termijnfacturen zijn nog niet volledig gekoppeld.';
      if(in_array($key,['gross_margin_cents','operating_result_cents'],true)&&isset($sales['center'][$key]))$reason='Bevestigde kostengrondslag tot en met '.$sales['as_of'].'. Exclusief btw.';
      $metricUrl=in_array($key,['gross_margin_cents','operating_result_cents'],true)?'/office-test/finance/administratie?tab=review':$salesUrl.($key==='unbilled_net_cents'?'?terms=1':'');
      $html.='<div class="card"><span>'.$e($label).'</span><strong>'.$e($value).'</strong><small>'.$e($reason).'</small>'.($key!==null?'<p><a href="'.$e($metricUrl).'">'.(in_array($key,['gross_margin_cents','operating_result_cents'],true)?'Naar administratiecontrole':($key==='unbilled_net_cents'?'Naar termijnfacturen':'Naar verkoopfacturen')).'</a></p>':'').'</div>';
    }
    require_once __DIR__.'/OfficeFinanceCostReadiness.php';
    $html.=OfficeFinanceCostReadiness::cards(($sales['costs']??[])+['complete'=>(bool)($sales['center']['cost_review_ready']??false)]);
    if($ok){$html.='<div class="card"><span>Ouderdom vervallen facturen</span>';foreach($sales['ageing'] as $bucket=>$cents)$html.='<p>'.$e($bucket).' dagen: '.$e(self::money((int)$cents)).'</p>';$html.='<small>Inclusief btw; stand '.$e($sales['as_of']).'. Geregistreerd betaald over alle factuurjaren: '.$e(self::money((int)$sales['paid_gross_cents'])).'.</small></div>';}
    return $html;
  }
}
