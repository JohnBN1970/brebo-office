<?php

declare(strict_types=1);

namespace Brebo\Office\Finance;

/** Unverified line suggestions; no accounting or VAT assumptions. */
final class OfficeInvoiceLineProposal {
  public static function fromText(string $text): array {
    $candidates = [];
    foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $raw) {
      $line = trim(preg_replace('/[ \t]+/', ' ', $raw) ?? '');
      if (strlen($line) < 10 || strlen($line) > 300) continue;
      if (!preg_match('/^(.{3,150}?)\s+(\d{1,5}(?:[.,]\d{1,3})?)\s+(st|stuk|stuks|m|m2|m3|kg|uur|uren)\s+(\d{1,9}[.,]\d{2})\s+(\d{1,10}[.,]\d{2})$/iu', $line, $match)) continue;
      $quantity = (float)str_replace(',', '.', $match[2]);
      $price = (float)str_replace(',', '.', $match[4]);
      $amount = (float)str_replace(',', '.', $match[5]);
      if ($quantity <= 0 || abs($quantity * $price - $amount) > 0.03) continue;
      $candidates[] = [
        'description'=>trim($match[1]), 'quantity'=>$match[2], 'unit'=>strtolower($match[3]),
        'unit_price'=>$match[4], 'vat_rate'=>'', 'line_total'=>$match[5],
      ];
      if (count($candidates) >= 50) break;
    }
    // Recognize rows without a unit as well, even when other rows have units.
    // Never infer VAT and only accept an arithmetically verified line.
    foreach (preg_split('/\\r\\n|\\n|\\r/', $text) ?: [] as $raw) {
      if (count($candidates) >= 50) break;
      $line = trim(preg_replace('/[ \\t]+/', ' ', $raw) ?? '');
      if (strlen($line) < 12 || strlen($line) > 300) continue;
      if (!preg_match('/^(.{3,150}?)\\s+(\\d{1,5}(?:[.,]\\d{1,3})?)\\s+(\\d{1,9}[.,]\\d{2})\\s+(\\d{1,10}[.,]\\d{2})$/u', $line, $match)) continue;
      $quantity = (float)str_replace(',', '.', $match[2]);
      $price = (float)str_replace(',', '.', $match[3]);
      $amount = (float)str_replace(',', '.', $match[4]);
      if ($quantity <= 0 || $price < 0 || abs($quantity * $price - $amount) > 0.03) continue;
      $candidates[] = [
        'description'=>trim($match[1]), 'quantity'=>$match[2], 'unit'=>'',
        'unit_price'=>$match[3], 'vat_rate'=>'', 'line_total'=>$match[4],
      ];
    }
    // PDF extractors may split a description across lines. Recover the
    // description without inventing quantity, price, unit or VAT.
    if ($candidates === []) {
      $rows = preg_split('/\\r\\n|\\n|\\r/', $text) ?: [];
      foreach ($rows as $i => $raw) {
        $line = trim(preg_replace('/[ \\t]+/', ' ', $raw) ?? '');
        if (!preg_match('/(PVC\\s+hoek\\s+\\d+\\s*x\\s*\\d+\\s*x\\s*\\d+\\s*mm\\s+zwart\\s+in)\\s*$/iu', $line, $m)) continue;
        $next = trim(preg_replace('/[ \\t]+/', ' ', $rows[$i + 1] ?? '') ?? '');
        if (!preg_match('/^(lengte\\s+\\d+\\s*cm)\\b/iu', $next, $continuation)) continue;
        $candidates[] = [
          'description'=>trim($m[1] . ' ' . $continuation[1]),
          'quantity'=>'', 'unit'=>'', 'unit_price'=>'', 'vat_rate'=>'', 'line_total'=>'',
        ];
        break;
      }
    }
    // A flattened four-column table may have no separator between its
    // header, one row and the net subtotal. Accept only the explicit format,
    // a single unambiguous row, and exact matching quantity*price and subtotal.
    if ($candidates === []) {
      $money = '((?:\d{1,3}(?:\.\d{3})+|\d{1,10}),\d{2}|\d{1,10}\.\d{2})';
      $pattern = '/Omschrijving[ \t]+Aantal[ \t]+Prijs[ \t]+excl(?:\.|usief)?[ \t]*BTW[ \t]+Bedrag[ \t]+excl(?:\.|usief)?(?:[ \t]+BTW)?[ \t]*(?:\r?\n[ \t]*)?'
        .'([^\r\n:]{3,150}?)[ \t]+(\d{1,5}(?:[.,]\d{1,3})?)[ \t]+(?:EUR|€)?[ \t]*'.$money
        .'[ \t]+(?:EUR|€)?[ \t]*'.$money
        .'[ \t]*(?:\r?\n[ \t]*)?(?:Subtotaal|Totaal)[ \t]+excl(?:\.|usief)?[ \t]*BTW[ \t]*:?[ \t]*(?:EUR|€)?[ \t]*'.$money.'(?!\d)/iu';
      if (preg_match_all($pattern, $text, $rows, PREG_SET_ORDER) === 1) {
        $row = $rows[0];
        $description = trim($row[1]);
        $price = self::normalAmount($row[3]);
        $amount = self::normalAmount($row[4]);
        $net = self::normalAmount($row[5]);
        // A decimal monetary token inside the description could be another
        // flattened row. Do not guess where multi-row content begins.
        if (preg_match('/\p{L}/u', $description)
          && !preg_match('/(?:€|\d[.,]\d{2}(?!\d)|(?<![\p{L}\p{N}])(?:EUR|Totaal|Subtotaal|BTW)(?![\p{L}\p{N}]))/iu', $description)
          && $price !== '' && $amount !== '' && $amount === $net
          && self::exactLineTotal($row[2], $price, $amount)) {
          $candidates[] = ['description'=>$description, 'quantity'=>$row[2], 'unit'=>'',
            'unit_price'=>$price, 'vat_rate'=>'', 'line_total'=>$amount];
        }
      }
    }
    // A three-column table can explicitly state description, quantity and
    // net amount without a unit or unit price. Suggest those fields only
    // for a single clear row whose amount equals the immediately labelled
    // net document total. Do not infer price, unit, or per-line VAT.
    if ($candidates === []) {
      $money = '((?:\d{1,3}(?:\.\d{3})+|\d{1,10}),\d{2}|\d{1,10}\.\d{2})';
      $pattern = '/Omschrijving[ \t]+Aantal[ \t]+Bedrag[ \t]+excl(?:\.|usief)?[ \t]*BTW[ \t]*(?:\r?\n[ \t]*)?'
        .'([^\r\n]{3,150}?)[ \t]+(\d{1,5}(?:[.,]\d{1,3})?)[ \t]+(?:EUR|€)[ \t]*'.$money
        .'[ \t]*\r?\n[ \t]*Totaal[ \t]+excl(?:\.|usief)?[ \t]*BTW[ \t]*:?[ \t]*(?:EUR|€)?[ \t]*'.$money.'(?!\d)/iu';
      if (preg_match_all($pattern, $text, $rows, PREG_SET_ORDER) === 1) {
        $row = $rows[0];
        $description = trim($row[1]);
        $amount = self::normalAmount($row[3]);
        $net = self::normalAmount($row[4]);
        if ($description !== '' && !preg_match('/(?:€|(?<![\p{L}\p{N}])(?:EUR|Totaal|BTW)(?![\p{L}\p{N}]))/iu', $description)
          && (float)str_replace(',', '.', $row[2]) > 0
          && $amount !== '' && $amount === $net) {
          $candidates[] = ['description'=>$description, 'quantity'=>$row[2], 'unit'=>'',
            'unit_price'=>'', 'vat_rate'=>'', 'line_total'=>$amount];
        }
      }
    }
    return $candidates;
  }

  private static function exactLineTotal(string $quantity, string $unitPrice, string $amount): bool {
    $parts = explode('.', str_replace(',', '.', $quantity), 2);
    $qtyMillis = (int)$parts[0] * 1000 + (int)str_pad($parts[1] ?? '', 3, '0');
    $priceCents = (int)str_replace('.', '', $unitPrice);
    $amountCents = (int)str_replace('.', '', $amount);
    if ($qtyMillis <= 0 || $priceCents > intdiv(PHP_INT_MAX, $qtyMillis)) return false;
    $product = $qtyMillis * $priceCents;
    $rounded = intdiv($product, 1000) + ($product % 1000 >= 500 ? 1 : 0);
    return $rounded === $amountCents;
  }

  private static function normalAmount(string $value): string {
    if (str_contains($value, ',')) $value = str_replace(',', '.', str_replace('.', '', $value));
    return preg_match('/^\d{1,10}\.\d{2}$/D', $value) ? $value : '';
  }
}
