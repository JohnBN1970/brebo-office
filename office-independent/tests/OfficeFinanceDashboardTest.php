<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Intake/OfficeMount.php';require dirname(__DIR__).'/src/Finance/OfficeFinanceBankPanel.php';require dirname(__DIR__).'/src/Finance/OfficeFinanceView.php';require dirname(__DIR__).'/src/Finance/OfficeFinanceDashboard.php';
use Brebo\Office\Finance\{OfficeFinanceDashboard as D,OfficeFinanceView as V};
set_error_handler(static function(int $n,string $s):never{throw new RuntimeException($s);});
function dashboardCheck(bool $v,string $s):void{if(!$v)throw new RuntimeException($s);}
putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_FINANCE_PRESENTATION_MODE=disabled');
$keys=array_keys(V::QUEUES);$data=['counts'=>array_fill_keys($keys,0),'amounts_inc_vat'=>array_fill_keys($keys,'0.00'),'queues'=>array_fill_keys($keys,[]),'generated_at'=>1,'bank_read_allowed'=>true,'sales_overview'=>['available'=>true,'as_of'=>'2026-11-08','ytd_net_cents'=>1000000,'outstanding_gross_cents'=>121000,'overdue_gross_cents'=>21000,'draft_count'=>2,'draft_gross_cents'=>50000,'unbilled_net_cents'=>900000,'ageing'=>['1–30'=>21000,'31–60'=>0,'61–90'=>0,'90+'=>0],'receipts_by_days'=>[30=>10000,60=>20000,90=>30000],'center'=>['revenue_cents'=>1000000,'direct_cents'=>200000,'labor_cents'=>300000,'overhead_cents'=>600000,'gross_margin_cents'=>500000,'operating_result_cents'=>-100000,'sales'=>[['invoice_date'=>'2026-11-01','invoice_number'=>'1','status'=>'sent','net_cents'=>1000000],['invoice_date'=>'2026-11-02','invoice_number'=>null,'status'=>'draft','net_cents'=>9999999]],'postings'=>[['booking_date'=>'2026-11-03','status'=>'booked','net_cents'=>200000],['booking_date'=>'2026-11-04','status'=>'reversed','net_cents'=>8888888]],'forecast'=>null,'forecast_reasons'=>['Controleer <script>data</script>']]],'bank_snapshot'=>['provider'=>'moneybird','balances_available'=>false,'period'=>'this_month','accounts'=>[['id'=>'1','name'=>'PRIVATE_BANK','identifier'=>'PRIVATE_IBAN','currency'=>'EUR'],['id'=>'2','name'=>'PRIVATE_G','identifier'=>'PRIVATE_G_IBAN','currency'=>'EUR']],'transactions'=>[['booking_date'=>'2026-11-01','description'=>'PRIVATE_TRANSACTION','amount'=>'9999','currency'=>'EUR']],'booked_balances'=>['source'=>'moneybird_bank_balance_report','period'=>'this_month','retrieved_at'=>'2026-11-08T08:00:00.000Z','accounts'=>[['financial_account_id'=>'1','amount'=>'1000.0040'],['financial_account_id'=>'2','amount'=>'-100.0000']]]]];
$data['sales_overview']['center']+=['as_of'=>'2026-11-08','monthly'=>[
  '2026-10'=>['revenue'=>0,'costs'=>600000],
  '2026-11'=>['revenue'=>1000000,'costs'=>500000],
]];
dashboardCheck(D::bankTotal($data)[0]===90000,'Sum signed account balances with exact four-decimal precision');
$html=V::render($data,'dashboard');dashboardCheck(str_contains($html,'/office-test/assets/office-finance-dashboard.css')&&!str_contains($html,'<style>'),'Dashboard CSS loaded from central head asset');foreach(['Totaal banksaldo','€ 900,00','-€ 1.000,00','role="img"','aria-labelledby="fd-month-title fd-month-desc"','Omzet & geboekte kosten','Van omzet naar resultaat','Liquiditeitsprognose','Naar administratiecontrole','Goedgekeurde vrijgave'] as $v)dashboardCheck(str_contains($html,$v),'Missing visual evidence: '.$v);
foreach(['PRIVATE_BANK','PRIVATE_IBAN','PRIVATE_G','PRIVATE_TRANSACTION','<script>data</script>','aria-label="Bankgegevens"','99.999,99','88.888,88'] as $v)dashboardCheck(!str_contains($html,$v),'Sensitive list or excluded source leaked: '.$v);
dashboardCheck(str_contains(V::render($data,'payments'),'PRIVATE_TRANSACTION'),'Bank detail still available in payments');
dashboardCheck(str_contains($html,'<td>2026-11</td><td>€ 10.000,00</td><td>€ 5.000,00</td>'),'Monthly table uses approved labour and booked costs once');
dashboardCheck(str_contains($html,'<td>2026-10</td><td>€ 0,00</td><td>€ 6.000,00</td>'),'Overhead in its own month');
dashboardCheck(substr_count($html,'<span>Conceptfacturen</span>')===1 && str_contains($html,'Resterende contractwaarde')
  && !str_contains($html,'<span>Te factureren</span>'),'Bank permission never replaces concepts or implies contract release');
$credit=$data;
$credit['sales_overview']['center']['monthly']=['2026-11'=>['revenue'=>0,'costs'=>-4095]];
$creditHtml=V::render($credit,'dashboard');
dashboardCheck(str_contains($creditHtml,'<td>2026-11</td><td>€ 0,00</td><td>-€ 40,95</td>') && !str_contains($creditHtml,'height="-'),'Standalone credit remains signed, with a nonnegative SVG height');
$unknown=$data;
unset($unknown['sales_overview']['center']['monthly']);
dashboardCheck(!str_contains(V::render($unknown,'dashboard'),'fd-month-desc'),'No fallback to header sums for unavailable labour months');
if(($n=array_search('--fixture',$argv,true))!==false&&isset($argv[$n+1]))file_put_contents($argv[$n+1],$html);
$partial=$data;$partial['bank_snapshot']['booked_balances']['accounts']=[$partial['bank_snapshot']['booked_balances']['accounts'][0]];dashboardCheck(D::bankTotal($partial)[0]===null,'Incomplete balance rows never become company total');
$duplicate=$data;$duplicate['bank_snapshot']['booked_balances']['accounts'][]=$duplicate['bank_snapshot']['booked_balances']['accounts'][0];dashboardCheck(D::bankTotal($duplicate)[0]===null,'Duplicate balance blocks total');
$fx=$data;$fx['bank_snapshot']['accounts'][1]['currency']='USD';dashboardCheck(D::bankTotal($fx)[0]===null,'No sum of different currencies');
$none=$data;$none['bank_snapshot']['booked_balances']=null;dashboardCheck(D::bankTotal($none)[0]===null,'Transactions cannot stand in for balance');
foreach([false,1,'true',null] as $grant){$scope=$data;$scope['bank_read_allowed']=$grant;dashboardCheck(!str_contains(V::render($scope,'dashboard'),'Totaal banksaldo'),'Explicit bank grant required');}
$scope=$data;$scope['project']=['office_project_id'=>10,'title'=>'<script>PROJECT</script>'];dashboardCheck(!str_contains(V::render($scope,'dashboard'),'Totaal banksaldo')&&!str_contains(V::render($scope,'dashboard'),'<script>PROJECT</script>'),'Company bank total not a project balance');
$incomplete=$data;$incomplete['sales_overview']['center']['operating_result_cents']=null;$incomplete['sales_overview']['center']['gross_margin_cents']=null;dashboardCheck(str_contains(V::render($incomplete,'dashboard'),'Kostengrondslag nog te bevestigen'),'Missing results stay unavailable');
$stale=$incomplete;$stale['sales_overview']['center']['labor_cents']=null;$staleHtml=V::render($stale,'dashboard');dashboardCheck(str_contains($staleHtml,'Arbeidskosten niet beschikbaar: controleer de aansluiting'),'Unverified labour costs are not plotted as zero');
dashboardCheck(!str_contains($staleHtml,'fd-month-desc') && str_contains($staleHtml,'Maandcijfers niet beschikbaar'),'Stale valuation must block the chart');
$unlinked=$data;$unlinked['finance_unlinked_project']=true;dashboardCheck(str_contains(V::render($unlinked,'dashboard'),'Inkoopbron niet gekoppeld'),'Unlinked purchasing source does not appear as zero work');
putenv('OFFICE_FINANCE_PRESENTATION_MODE=enabled');$masked=V::render($data,'dashboard');foreach(['€ 900,00','€ 10.000,00','€ 1.210,00','fd-month-title','conic-gradient('] as $secret)dashboardCheck(!str_contains($masked,$secret),'Presentation hides money and graphs');putenv('OFFICE_FINANCE_PRESENTATION_MODE=disabled');
// Native work items use the authorized ledger and exact remaining amounts,
// never the unavailable historical approval queue or unknown-as-zero values.
putenv('OFFICE_FINANCE_CENTER_ENABLED=enabled');
$native=$data;$native['finance_unlinked_project']=true;
$basePosting=['booking_date'=>'2026-11-01','status'=>'booked','net_cents'=>10000,'cash_due'=>1,'gross_cents'=>10000,'paid_cents'=>1000,'due_date'=>'2026-11-07'];
$native['sales_overview']['center']['as_of']='2026-11-08';
$native['sales_overview']['center']['pending_purchase_count']=3;
$native['sales_overview']['center']['unpriced_hours_count']=2;
$native['sales_overview']['center']['postings']=[
  $basePosting,
  array_replace($basePosting,['gross_cents'=>20000,'paid_cents'=>0,'due_date'=>'2026-12-01']),
  array_replace($basePosting,['gross_cents'=>5000,'paid_cents'=>0,'due_date'=>null]),
  array_replace($basePosting,['status'=>'reversed','gross_cents'=>999000]),
  array_replace($basePosting,['cash_due'=>0,'gross_cents'=>888000]),
  array_replace($basePosting,['paid_cents'=>10000]),
];
$nativeHtml=V::render($native,'dashboard');
foreach(['Inkoopconcepten','Openstaande kosten','Vervallen kosten','Uren nog te waarderen','€ 340,00 incl. btw','€ 90,00 incl. btw · met vervaldatum'] as $expected){
  dashboardCheck(str_contains($nativeHtml,$expected),'Native work evidence missing: '.$expected);
}
foreach(['Betaalcentrum','queue=to_approve','Inkoopbron niet gekoppeld'] as $absent){
  dashboardCheck(!str_contains($nativeHtml,$absent),'Native work exposes obsolete processing path: '.$absent);
}
$pending=$native;
$pending['sales_overview']['center']=array_replace($pending['sales_overview']['center'],[
  'direct_cents'=>0,'overhead_cents'=>0,'labor_cents'=>0,'operating_result_cents'=>null,'gross_margin_cents'=>null,
  'monthly'=>['2026-11'=>['revenue'=>0,'costs'=>0]],'cost_review_ready'=>false,
]);
$pendingHtml=V::render($pending,'dashboard');
dashboardCheck(str_contains($pendingHtml,'De kosten zijn onvolledig') && str_contains($pendingHtml,'Directe kosten</span><strong>Nog niet bevestigd') && !str_contains($pendingHtml,'Directe kosten</span><strong>€ 0,00'),'Unconfirmed costs are not a verified zero');
$pending['sales_overview']['center']['cost_review_ready']=true;
$pending['sales_overview']['center']['pending_purchase_count']=0;
$pending['sales_overview']['center']['unpriced_hours_count']=0;
dashboardCheck(str_contains(V::render($pending,'dashboard'),'Directe kosten</span><strong>€ 0,00'),'Reviewed real zero retained');
$creditWork=$native;
$creditWork['sales_overview']['center']['postings'][]=['source_kind'=>'purchase_credit','status'=>'booked','cash_due'=>0,'gross_cents'=>-2000,'paid_cents'=>0];
dashboardCheck(!str_contains(V::render($creditWork,'dashboard'),'€ 340,00 incl. btw'),'No unreconciled gross payables after a credit');
$missing=$native;unset($missing['sales_overview']['center']['pending_purchase_count']);
dashboardCheck(str_contains(V::render($missing,'dashboard'),'financiële werkvoorraad is nog niet beschikbaar'),'Missing ledger does not become an empty work queue');
$bank=V::render($native,'payments');
dashboardCheck(str_contains($bank,'PRIVATE_TRANSACTION')&&str_contains($bank,'Inkoopfacturen openen'),'Native Bank retains bank detail and purchase entrypoint');
dashboardCheck(!str_contains($bank,'Goedgekeurde vrijgave')&&!str_contains($bank,'getoonde nulbedragen'),'Bank must not append unavailable legacy work queues');
$noBank=$native;$noBank['bank_read_allowed']=false;
dashboardCheck(!str_contains(V::render($noBank,'payments'),'PRIVATE_TRANSACTION'),'Native Bank does not weaken bank permission');
putenv('OFFICE_FINANCE_CENTER_ENABLED=disabled');
putenv('OFFICE_BASE_PATH=/office');dashboardCheck(!str_contains(V::render($data,'dashboard'),'fd-kpis'),'New dashboard never activates in production');
echo "OFFICE_FINANCE_DASHBOARD_OK\n";
