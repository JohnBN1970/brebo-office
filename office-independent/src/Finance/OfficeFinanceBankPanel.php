<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

/** Safe read-only bank panel: no inferred balances or confirmed payments. */
final class OfficeFinanceBankPanel {
  private static function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
  public static function render(?array $snapshot,?array $referenceCheck=null): string {
    $html = '<section aria-label="Bankgegevens"><h2>Bankgegevens · Moneybird</h2>';
    if ($snapshot === null) {
      return $html . '<p>Bankgegevens nog niet verbonden. Geen saldo beschikbaar.</p></section>';
    }
    if (($snapshot['provider'] ?? null) !== 'moneybird' || ($snapshot['balances_available'] ?? null) !== false) {
      throw new \InvalidArgumentException('Unverified bank snapshot');
    }
    $html .= '<p class="muted">Alleen lezen · Saldi niet geverifieerd · Geen automatische betalingsbevestiging.</p>';
    if($referenceCheck!==null)$html.='<p>Office-controle op exact dezelfde bankreferentie, bedrag, richting en datum, uitsluitend binnen jouw financiële rechten. Rekeningsoort, factuurtoewijzing en volledige bankdekking zijn hiermee niet vastgesteld. Geen registratie betekent niet dat een factuur onbetaald is.</p><p><a href="/office-test/finance/administratie?tab=payments">Ontvangsten controleren</a> · <a href="/office-test/finance/administratie?tab=purchases">Uitgaande betalingen controleren</a></p>';
    $html .= '<h3>Bankrekeningen</h3><div class="table"><table><thead><tr><th>Rekening</th><th>Identificatie</th><th>Valuta</th><th>Saldo</th></tr></thead><tbody>';
    foreach (($snapshot['accounts'] ?? []) as $account) {
      $html .= '<tr><td>'.self::e($account['name'] ?? '').'</td><td>'.self::e($account['identifier'] ?? '').'</td><td>'.self::e($account['currency'] ?? '').'</td><td>Niet beschikbaar</td></tr>';
    }
    $html .= '</tbody></table></div><h3>Bankmutaties</h3><div class="table"><table><thead><tr><th>Datum</th><th>Omschrijving</th><th>Bedrag</th><th>Office-bankreferentie</th><th>Controle</th></tr></thead><tbody>';
    $labels=[
      'exact'=>'Zichtbare registratie komt overeen',
      'receipt_only'=>'Ontvangst komt overeen; rekeningsoort niet vastgesteld',
      'no_visible_reference'=>'Geen zichtbare registratie op deze referentie',
      'different'=>'Afwijkende registratie; controleren',
      'not_verifiable'=>'Niet controleerbaar',
    ];
    foreach (array_values(array_slice($snapshot['transactions'] ?? [],0,100)) as $index=>$transaction) {
      $row=$referenceCheck['rows'][$index]??null;
      $ref=is_array($row)&&is_string($row['reference']??null)&&($row['reference']===($transaction['transaction_id']??null))?$row['reference']:'';
      $label=is_array($row)&&isset($labels[$row['status']??''])&&($ref!==''||$row['status']==='not_verifiable')?$labels[$row['status']]:'Niet geverifieerd';
      $html .= '<tr><td>'.self::e($transaction['booking_date'] ?? '').'</td><td>'.self::e($transaction['description'] ?? '').'</td><td>'.self::e($transaction['amount'] ?? '').' '.self::e($transaction['currency'] ?? '').'</td><td>'.($ref===''?'—':'<code>'.self::e($ref).'</code>').'</td><td>'.self::e($label).'</td></tr>';
    }
    if(count($snapshot['transactions']??[])>100)$html.='</tbody></table></div><p>Maximaal 100 aangeleverde mutaties getoond. Dit is geen volledige bankreconciliatie.</p></section>';
    else $html.='</tbody></table></div></section>';
    return $html;
  }
}
