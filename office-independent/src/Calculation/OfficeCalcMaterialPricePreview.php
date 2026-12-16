<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/**
 * Prices reviewed material take-off lines using explicit immutable price snapshots.
 * No catalog writes. Prices are EUR excluding VAT. Consumption-unit prices apply to purchase quantity, including full packages.
 */
final class OfficeCalcMaterialPricePreview
{
    public static function calculate(array $takeoffLines, array $approvedPrices): array
    {
        $result = [];
        $total = 0;
        $seen = [];
        foreach ($takeoffLines as $line) {
            $code = $line['code'] ?? null;
            if (!is_string($code) || !array_key_exists($code, $approvedPrices)) {
                throw new DomainException('Goedgekeurde materiaalprijs ontbreekt.');
            }
            if (isset($seen[$code])) {
                throw new DomainException('Dubbele materiaalcode in prijsberekening.');
            }
            $seen[$code] = true;
            $price = $approvedPrices[$code];
            if (!is_array($price) || ($price['approved'] ?? false) !== true
                || !in_array($price['basis'] ?? null, ['consumption_unit', 'package'], true)
                || ($price['currency'] ?? null) !== 'EUR'
                || !is_string($price['source_reference'] ?? null)
                || trim($price['source_reference']) === ''
                || !is_string($price['unit_price'] ?? null)
                || !preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,4})?$/D', $price['unit_price'])) {
                throw new DomainException('Ongeldige of niet-goedgekeurde prijsbron.');
            }
            $basis = $price['basis'];
            if ($basis === 'package' && (($line['package_count'] ?? null) === null
                || bccomp((string)($line['package_size'] ?? '0'), '0', 4) <= 0)) {
                throw new DomainException('Verpakkingsprijs zonder verpakking.');
            }
            $quantity = $basis === 'package'
                ? (string) $line['package_count'] : (string) ($line['purchase_quantity'] ?? '');
            if (!preg_match('/^(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,4})?$/D', $quantity)) {
                throw new DomainException('Ongeldige materiaalhoeveelheid.');
            }
            if (!extension_loaded('bcmath')) throw new DomainException('BCMath vereist.');
            $amount = bcmul($quantity, $price['unit_price'], 6);
            // Half-up rounding of the exact decimal line amount.
            $cents = (int) bcadd(bcmul($amount, '100', 6), '0.5', 0);
            $total += $cents;
            $result[] = [
                'code' => $code, 'basis' => $basis, 'priced_quantity' => $quantity,
                'unit_price' => $price['unit_price'], 'source_reference' => $price['source_reference'],
                'cost_cents' => $cents,
            ];
        }
        return ['lines' => $result, 'purchase_cost_cents' => $total];
    }
}
