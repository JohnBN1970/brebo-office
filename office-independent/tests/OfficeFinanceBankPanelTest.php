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
if (!str_contains($panel, "Deze week (beperkte periode)")) throw new RuntimeException("Missing fallback coverage label");
foreach ([$empty,$panel] as $html) {
  if (!str_contains($html,'<h2>Bankgegevens</h2>') || str_contains($html,'<h2>Bankgegevens ·')) {
    throw new RuntimeException('Bank heading must be provider neutral');
  }
}
echo "OFFICE_FINANCE_BANK_PANEL_OK\n";
