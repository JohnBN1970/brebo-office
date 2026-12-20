<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;

final class OfficeCalcProfileCuttingPlan
{
    /** The result is exact when the search completes. Abort on excessive combinations. */
    private const SEARCH_LIMIT = 100000;

    public static function calculate(array $pieces, array $variants, int $kerf): array
    {
        if ($pieces === [] || count($pieces) > 1000 || $variants === [] || count($variants) > 30
            || $kerf < 1 || $kerf > 100) {
            throw new DomainException('Gebruik 1–1.000 zaagstukken, maximaal 30 prijsvarianten en een bekende zaagsnede van 1–100 mm.');
        }

        $byLength = [];
        foreach ($pieces as $piece) {
            $byLength[$piece['length_mm']][] = $piece;
        }
        krsort($byLength, SORT_NUMERIC);
        $lengths = array_keys($byLength);
        $demand = array_map('count', array_values($byLength));
        $packing = [];
        foreach ($variants as $variant) {
            $size = $variant['stock_length_mm'];
            $pack = $variant['pack_size'];
            // 10^-7 euro keeps the reviewed four-decimal metre price exact in millimetres.
            $quantity = match ($variant['price_basis']) {
                'm' => $size * $pack,
                'stock' => 1000 * $pack,
                'package' => 1000,
            };
            $price = bcmul($variant['unit_price'], (string)($quantity * 10000), 0);
            if (bccomp($price, '1000000000000000', 0) > 0) {
                throw new DomainException('De verpakkingsprijs valt buiten het rekenbereik.');
            }
            $packing[] = ['capacity' => $size, 'pack' => $pack, 'price' => (int)$price];
        }

        $credits = array_fill(0, count($packing), 0);
        $memo = [];
        $visited = 0;
        $best = self::solve($demand, $credits, $lengths, $packing, $kerf, $memo, $visited);
        if ($best === null) {
            throw new DomainException('Minstens één zaagstuk past niet op de beoordeelde handelslengtes.');
        }
        $used = array_fill(0, count($packing), 0);
        $sticks = [];
        $offsets = array_fill_keys($lengths, 0);
        while (array_sum($demand) > 0) {
            $step = $memo[self::key($demand, $credits)];
            $variant = $step['variant'];
            $stickPieces = [];
            $occupied = 0;
            foreach ($step['pattern'] as $index => $count) {
                $length = $lengths[$index];
                for ($i = 0; $i < $count; $i++) {
                    $stickPieces[] = $byLength[$length][$offsets[$length]++];
                }
                $occupied += ($length + $kerf) * $count;
                $demand[$index] -= $count;
            }
            $credits[$variant] = ($credits[$variant] ?: $packing[$variant]['pack']) - 1;
            $used[$variant]++;
            $remaining = $packing[$variant]['capacity'] - $occupied;
            $sticks[] = [
                'variant' => $variant,
                'pieces' => $stickPieces,
                'rest_mm' => max(0, $remaining),
                'cuts' => count($stickPieces) - (int)($remaining === -$kerf),
            ];
        }
        $purchased = [];
        foreach ($packing as $index => $stock) {
            $packs = intdiv($used[$index] + $stock['pack'] - 1, $stock['pack']);
            $purchased[$index] = [
                'packs' => $packs,
                'sticks' => $packs * $stock['pack'],
                'used' => $used[$index],
                'cost' => $packs * $stock['price'],
            ];
        }
        return ['cost' => $best, 'net_mm' => array_sum(array_column($pieces, 'length_mm')),
            'sticks' => $sticks, 'purchased' => $purchased];
    }

    private static function key(array $demand, array $credits): string
    {
        return implode(',', $demand).'/'.implode(',', $credits);
    }

    private static function solve(
        array $demand, array $credits, array $lengths, array $packing, int $kerf, array &$memo, int &$visited
    ): ?int {
        $key = self::key($demand, $credits);
        if (array_key_exists($key, $memo)) {
            return $memo[$key]['cost'] ?? null;
        }
        $first = null;
        foreach ($demand as $index => $count) {
            if ($count > 0) {
                $first = $index;
                break;
            }
        }
        if ($first === null) {
            return 0;
        }

        $best = null;
        foreach ($packing as $variant => $stock) {
            $charge = $credits[$variant] === 0 ? $stock['price'] : 0;
            $nextCredits = $credits;
            $nextCredits[$variant] = ($credits[$variant] ?: $stock['pack']) - 1;
            foreach (self::patterns($demand, $lengths, $first, $stock['capacity'] + $kerf, $kerf, $visited, true) as $pattern) {
                if ($best !== null && $best['cost'] <= $charge) {
                    break;
                }
                $after = $demand;
                foreach ($pattern as $index => $count) {
                    $after[$index] -= $count;
                }
                $next = self::solve($after, $nextCredits, $lengths, $packing, $kerf, $memo, $visited);
                if ($next !== null && ($best === null || $next + $charge < $best['cost'])) {
                    $best = ['cost' => $next + $charge, 'variant' => $variant, 'pattern' => $pattern];
                }
            }
        }
        $memo[$key] = $best;
        return $best['cost'] ?? null;
    }

    private static function patterns(
        array $demand, array $lengths, int $index, int $room, int $kerf, int &$visited, bool $first = false
    ): \Generator {
        if (++$visited > self::SEARCH_LIMIT) {
            throw new DomainException('Het goedkoopste plan kon binnen de rekenlimiet niet worden bewezen. Verklein de partij of het aantal profielvarianten.');
        }
        if (!isset($demand[$index]) || $room === 0) {
            // The final kerf may remove an offcut narrower than the blade.
            yield [];
            return;
        }

        $minimum = (int)$first;
        $chargedLength = $lengths[$index] + $kerf;
        $maximum = min($demand[$index], intdiv($room, $chargedLength));
        for ($count = $maximum; $count >= $minimum; $count--) {
            foreach (self::patterns($demand, $lengths, $index + 1, $room - $count * $chargedLength, $kerf, $visited) as $tail) {
                yield $count === 0 ? $tail : [$index => $count] + $tail;
            }
        }
    }

    public static function labourCents(int $lengthMm, int $minutesPerMetreTimes10000, int $hourRateCents): int
    {
        $cost = bcmul(bcmul((string)$lengthMm, (string)$minutesPerMetreTimes10000, 0), (string)$hourRateCents, 0);
        return (int)bcdiv(bcadd($cost, '300000000', 0), '600000000', 0);
    }
}
