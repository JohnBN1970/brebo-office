<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceBankPanel.php';
use Brebo\Office\Finance\OfficeFinanceBankPanel;
$empty = OfficeFinanceBankPanel::render(null);
if (!str_contains($empty, 'nog niet verbonden')) throw new RuntimeException('Missing offline status');
$panel = OfficeFinanceBankPanel::render([
 'provider'=>'moneybird','balances_available'=>false,'period'=>'this_week',
 'accounts'=>[['name'=>'Bank','identifier'=>'NL00TEST','currency'=>'EUR']],
 'transactions'=>[['booking_date'=>'2026-11-05','description'=>'<script>alert(1)</script>','amount'=>'5.00','currency'=>'EUR']],
]);
if (str_contains($panel,'<script>') || !str_contains($panel,'&lt;script&gt;')) throw new RuntimeException('Unsafe output');
if (!str_contains($panel,'Niet beschikbaar') || !str_contains($panel,'Niet geverifieerd')) throw new RuntimeException('Unsafe balance/payment claim');
if (!str_contains($panel,'<th scope="col" class="office-bank-date">Datum</th><th scope="col" class="office-bank-amount">Bedrag</th><th scope="col">Omschrijving</th>')
    || !str_contains($panel,'<td class="office-bank-date">2026-11-05</td><td class="office-bank-amount">€ 5,00</td><td>&lt;script&gt;'))
  throw new RuntimeException('Mutation amount must precede the description and use the exact formatted provider value');
if (!str_contains($panel, "Deze week (beperkte periode)")) throw new RuntimeException("Missing fallback coverage label");
foreach ([$empty,$panel] as $html) {
  if (!str_contains($html,'<h2>Bankgegevens</h2>') || str_contains($html,'<h2>Bankgegevens ·')) {
    throw new RuntimeException('Bank heading must be provider neutral');
  }
}

require_once dirname(__DIR__).'/src/Finance/OfficeMoneybirdBankSnapshot.php';
use Brebo\Office\Finance\OfficeMoneybirdBankSnapshot;
$raw=['status'=>'ok','provider'=>'moneybird','bank'=>['balances_available'=>false,'period'=>'this_week',
  'accounts'=>[
    ['id'=>'1','name'=>'Fixture A','currency'=>'EUR','balance'=>'999999.00'],
    ['id'=>'2','name'=>'Fixture B','currency'=>'EUR'],
    ['id'=>'3','name'=>'Fixture C','currency'=>'EUR'],
  ],
  'transactions'=>[['id'=>'9','financial_account_id'=>'1','amount'=>'-1234.5600','date'=>'2026-12-01']],
  'booked_balances'=>['source'=>'moneybird_bank_balance_report','period'=>'this_month','retrieved_at'=>'2026-12-17T12:00:00.000Z',
    'accounts'=>[['financial_account_id'=>'1','amount'=>'-1234.5678'],['financial_account_id'=>'2','amount'=>'0.00']]]]];
$snapshot=OfficeMoneybirdBankSnapshot::fromIntegrationApi($raw);
if(($snapshot['booked_balances']??null)!==$raw['bank']['booked_balances']||$snapshot['balances_available']!==false)
  throw new RuntimeException('Booked report must survive projection without a live-balance claim');
$html=OfficeFinanceBankPanel::render($snapshot);
foreach(['Boeksaldo deze maand','-€ 1.234,5678','€ 0,00','-€ 1.234,56','Niet beschikbaar','Geen live banksaldo','Deze week (beperkte periode)'] as $label)
  if(!str_contains($html,$label))throw new RuntimeException('Missing exact labelled balance: '.$label);
if(str_contains($html,'999999')||str_contains($html,'Moneybird'))throw new RuntimeException('Unexpected account balance field or provider label');
foreach(['untrusted','duplicate','numeric','unknown_account','duplicate_account','mixed_currency','bad_timestamp','missing_report'] as $case){
  $invalid=$raw;
  switch($case){
    case 'untrusted':$invalid['bank']['booked_balances']['source']='other';break;
    case 'duplicate':$invalid['bank']['booked_balances']['accounts'][]=$invalid['bank']['booked_balances']['accounts'][0];break;
    case 'numeric':$invalid['bank']['booked_balances']['accounts'][0]['amount']=1234.5;break;
    case 'unknown_account':$invalid['bank']['booked_balances']['accounts'][0]['financial_account_id']='9';break;
    case 'duplicate_account':$invalid['bank']['accounts'][]=$invalid['bank']['accounts'][0];break;
    case 'mixed_currency':$invalid['bank']['accounts'][1]['currency']='USD';break;
    case 'bad_timestamp':$invalid['bank']['booked_balances']['retrieved_at']='2026-02-31T12:00:00.000Z';break;
    case 'missing_report':unset($invalid['bank']['booked_balances']);break;
  }
  $projection=OfficeMoneybirdBankSnapshot::fromIntegrationApi($invalid);
  if(isset($projection['booked_balances'])||!$projection['transactions'])throw new RuntimeException('Unsafe or destructive report handling: '.$case);
}

echo "OFFICE_FINANCE_BANK_PANEL_OK\n";
