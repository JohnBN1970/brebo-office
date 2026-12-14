<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/**
 * Deterministic role-based labor cost preview. No writes or rate mutation.
 * Rates are purchase prices; surcharge is a percentage of purchase cost,
 * not a gross-margin percentage. Tail costs must not reapply this surcharge.
 */
final class OfficeCalcRoleLaborPricing
{
    public static function calculate(array $lines): array
    {
        if (!extension_loaded('bcmath')) throw new DomainException('BCMath vereist.');
        $items = [];
        $costTotal = 0;
        $salesTotal = 0;
        foreach ($lines as $line) {
            $role = $line['role_code'] ?? null;
            if (!is_string($role) || !preg_match('/^[A-Z][A-Z0-9_-]{0,15}$/D', $role)) {
                throw new DomainException('Ongeldige arbeidstariefrol.');
            }
            $hours = self::decimal($line['hours'] ?? null, 'uren');
            $purchaseRate = self::decimal($line['purchase_hourly_rate'] ?? null, 'inkoop-uurtarief');
            $surcharge = self::decimal($line['surcharge_pct'] ?? '0', 'opslagpercentage');
            if (bccomp($surcharge, '1000', 4) > 0) {
                throw new DomainException('Opslagpercentage boven 1000 is niet toegestaan.');
            }
            // Round once per labor line in euro cents; keep input snapshot.
            $exactCost = bcadd(bcmul(bcmul($hours, $purchaseRate, 8), '100', 8), '0.5', 0);
            $exactSales = bcadd(bcmul($exactCost, bcadd('1', bcdiv($surcharge, '100', 8), 8), 8), '0.5', 0);
            if (bccomp($exactSales, (string)PHP_INT_MAX, 0) > 0
                || bccomp(bcadd($exactSales, (string)$salesTotal, 0), (string)PHP_INT_MAX, 0) > 0)
                throw new DomainException('Arbeidsbedrag buiten bereik.');
            $cost = (int)$exactCost;
            $sales = (int)$exactSales;
            $costTotal += $cost;
            $salesTotal += $sales;
            $items[] = [
                'role_code' => $role,
                'hours' => (string) $line['hours'],
                'purchase_hourly_rate' => (string) $line['purchase_hourly_rate'],
                'surcharge_pct' => (string) ($line['surcharge_pct'] ?? '0'),
                'purchase_cost_cents' => $cost,
                'surcharge_cents' => $sales - $cost,
                'sales_cents' => $sales,
            ];
        }
        return ['lines' => $items, 'purchase_cost_cents' => $costTotal,
            'surcharge_cents' => $salesTotal - $costTotal, 'sales_cents' => $salesTotal];
    }

    private static function decimal(mixed $value, string $field): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new DomainException('Ongeldige waarde voor '.$field.'.');
        }
        $raw = (string) $value;
        if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,4})?$/D', $raw)) {
            throw new DomainException('Ongeldige waarde voor '.$field.'.');
        }
        return bcadd($raw, '0', 4);
    }
}
