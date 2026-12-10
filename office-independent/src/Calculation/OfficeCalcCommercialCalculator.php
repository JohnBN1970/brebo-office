<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

/**
 * Shared tail-cost kernel, moved from RecipeTailCostPreview without a second
 * calculation implementation. Amounts are cents; percentages are basis points.
 */
final class OfficeCalcCommercialCalculator
{
    private static function add(int $left, int $right): int
    {
        if (($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new \InvalidArgumentException('Commercial amount exceeds the supported range.');
        }
        return $left + $right;
    }

    private static function percent(int $cents, int $basisPoints): int
    {
        if ($cents < 0 || $basisPoints < 0 || $basisPoints > 10000
            || ($basisPoints > 0 && $cents > intdiv(PHP_INT_MAX - 5000, $basisPoints))) {
            throw new \InvalidArgumentException('Invalid amount or percentage.');
        }
        return intdiv($cents * $basisPoints + 5000, 10000);
    }

    public function calculate(array $defaults, array $recipes, int $adjustmentCents = 0, string $method = 'tail_costs', int $marginBasisPoints = 0): array
    {
        foreach (['ak', 'risk', 'profit'] as $key) {
            if (!isset($defaults[$key]) || !is_int($defaults[$key]) || $defaults[$key] < 0 || $defaults[$key] > 10000) {
                throw new \InvalidArgumentException('Invalid default percentage: ' . $key);
            }
        }
        if (!in_array($method, ['tail_costs', 'single_margin'], true)
            || $marginBasisPoints < 0 || $marginBasisPoints > 10000) {
            throw new \InvalidArgumentException('Ongeldige commerciële prijsopbouw.');
        }
        $rows = [];
        $totals = ['direct_cents' => 0, 'ak_cents' => 0, 'risk_cents' => 0, 'profit_cents' => 0, 'sale_cents' => 0];
        if ($method === 'single_margin') $totals['margin_cents'] = 0;
        foreach ($recipes as $recipe) {
            $id = (string) ($recipe['id'] ?? '');
            $direct = $recipe['direct_cents'] ?? null;
            if ($id === '' || isset($rows[$id]) || !is_int($direct) || $direct < 0) {
                throw new \InvalidArgumentException('Invalid or duplicate recipe.');
            }
            if ($method === 'single_margin') {
                // In the existing BREBO model a single margin is a single
                // cost-based commercial markup, not gross margin / revenue.
                // Never stack it with AK, risk or profit from the tail model.
                $override = $recipe['overrides']['margin'] ?? null;
                if ($override !== null && (!is_int($override) || $override < 0 || $override > 10000)) {
                    throw new \InvalidArgumentException('Ongeldige marge-afwijking.');
                }
                $rate = $override ?? $marginBasisPoints;
                $margin = self::percent($direct, $rate);
                $row = ['direct_cents'=>$direct, 'ak_cents'=>0, 'risk_cents'=>0,
                    'profit_cents'=>0, 'margin_cents'=>$margin,
                    'sale_cents'=>self::add($direct,$margin),
                    'rates_basis_points'=>['margin'=>$rate],
                    'overrides'=>['margin'=>$override]];
                $rows[$id] = $row;
                foreach ($totals as $key => $_) $totals[$key] = self::add($totals[$key], $row[$key]);
                continue;
            }
            $rates = [];
            foreach (['ak', 'risk', 'profit'] as $key) {
                $override = $recipe['overrides'][$key] ?? null;
                if ($override !== null && (!is_int($override) || $override < 0 || $override > 10000)) {
                    throw new \InvalidArgumentException('Invalid recipe override.');
                }
                $rates[$key] = $override ?? $defaults[$key];
            }
            // Round each layer half up: AK on direct, risk on direct + AK,
            // profit on direct + AK + risk. Never apply another central layer.
            $ak = self::percent($direct, $rates['ak']);
            $afterAk = self::add($direct, $ak);
            $risk = self::percent($afterAk, $rates['risk']);
            $afterRisk = self::add($afterAk, $risk);
            $profit = self::percent($afterRisk, $rates['profit']);
            $row = ['direct_cents' => $direct, 'ak_cents' => $ak, 'risk_cents' => $risk,
                'profit_cents' => $profit, 'sale_cents' => self::add($afterRisk, $profit),
                'rates_basis_points' => $rates, 'overrides' => $recipe['overrides'] ?? []];
            $rows[$id] = $row;
            foreach ($totals as $key => $_) $totals[$key] = self::add($totals[$key], $row[$key]);
        }
        $totals['commercial_adjustment_cents'] = $adjustmentCents;
        $totals['sale_cents'] = self::add($totals['sale_cents'], $adjustmentCents);
        return ['recipes' => $rows, 'totals' => $totals];
    }
}
