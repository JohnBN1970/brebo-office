<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
require_once __DIR__.'/OfficeCalcTypeQuantities.php';

/** Read-only take-off -> recipe consumption / purchase quantities. */
final class OfficeCalcWindowMaterialTakeoff
{
    public static function preview(array $type, array $housingTypes, array $materials): array
    {
        $geometry = OfficeCalcTypeQuantities::calculate($type, $housingTypes);
        $basisValues = [
            'item' => $geometry['items_total'],
            'perimeter_m' => $geometry['perimeter_total_m'],
            'area_m2' => $geometry['area_total_m2'],
        ];
        $lines = [];
        $seen = [];
        foreach ($materials as $line) {
            $code = $line['code'] ?? null;
            $basis = $line['basis'] ?? null;
            if (!is_string($code) || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $code)
                || isset($seen[$code]) || !isset($basisValues[$basis])) {
                throw new DomainException('Ongeldige materiaalcode of meetbasis.');
            }
            $seen[$code] = true;
            $factor = self::decimal($line['per_basis'] ?? null);
            $loss = self::decimal($line['loss_pct'] ?? '0');
            $package = self::decimal($line['package_size'] ?? '0');
            if (bccomp($loss, '1000', 4) > 0) throw new DomainException('Ongeldig verliespercentage.');
            $base = bcmul($basisValues[$basis], $factor, 4);
            $required = bcmul($base, bcadd('1', bcdiv($loss, '100', 8), 8), 4);
            $packs = null;
            $purchase = $required;
            if (bccomp($package, '0', 4) > 0) {
                $packs = (int) bcdiv($required, $package, 0);
                if (bccomp(bcmul((string)$packs, $package, 4), $required, 4) < 0) $packs++;
                $purchase = bcmul((string)$packs, $package, 4);
            }
            $lines[] = [
                'code' => $code, 'basis' => $basis,
                'unit' => (string)($line['unit'] ?? ''),
                'base_quantity' => $base, 'required_quantity' => $required,
                'package_size' => $package, 'package_count' => $packs,
                'purchase_quantity' => $purchase,
                'price_source' => $line['price_source'] ?? null,
            ];
        }
        return ['geometry' => $geometry, 'lines' => $lines];
    }

    private static function decimal(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,4})?$/D', $value)) {
            throw new DomainException('Ongeldige materiaalfactor, verlies of verpakking.');
        }
        return bcadd($value, '0', 4);
    }
}
