<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;

/** Straight cuts on one stock format, with the piece length parallel to the sheet length. */
final class OfficeCalcSheetCuttingPlan
{
    public const REFERENCE_MINUTES = 72;
    public const MAX_INPUT_BYTES = 4000;
    private const MAX_PIECES = 300;

    public static function calculate(string $pieceList, int $sheetLength, int $sheetWidth, int $kerf, int $priceCentsPerM2): array
    {
        if ($sheetLength < 1 || $sheetLength > 6000 || $sheetWidth < 1 || $sheetWidth > 3000
            || $kerf < 1 || $kerf > 25 || $priceCentsPerM2 < 1 || $priceCentsPerM2 > 10000000) {
            throw new DomainException('Controleer plaatmaten, zaagsnede en plaatprijs.');
        }
        if (strlen($pieceList) > self::MAX_INPUT_BYTES) {
            throw new DomainException('De stuklijst is te lang.');
        }

        $byWidth = [];
        $netLength = 0;
        $netArea = 0;
        $pieceCount = 0;
        foreach (preg_split('/\R/u', trim($pieceList)) ?: [] as $index => $line) {
            if (trim($line) === '') continue;
            if (preg_match('/^ *([1-9][0-9]{0,3})[ \t]+([1-9][0-9]{0,3})[ \t]+([1-9][0-9]{0,2}) *$/D', $line, $match) !== 1) {
                throw new DomainException('Regel '.($index + 1).': voer breedte, lengte en aantal in als hele getallen.');
            }
            [, $width, $length, $count] = array_map('intval', $match);
            if (self::remaining($sheetWidth, $width, $kerf) === null
                || self::remaining($sheetLength, $length, $kerf) === null) {
                throw new DomainException('Regel '.($index + 1).': de strook past met deze zaagsnede niet op de plaat.');
            }
            $pieceCount += $count;
            if ($pieceCount > self::MAX_PIECES) {
                throw new DomainException('Splits de invoer in partijen van maximaal '.self::MAX_PIECES.' stroken.');
            }
            for ($piece = 0; $piece < $count; $piece++) {
                $byWidth[$width][] = $length;
            }
            $netLength += $count * $length;
            $netArea += $count * $length * $width;
        }
        if ($pieceCount === 0) throw new DomainException('Voer ten minste één strookmaat in.');

        krsort($byWidth, SORT_NUMERIC);
        $lanes = [];
        foreach ($byWidth as $width => $lengths) {
            rsort($lengths, SORT_NUMERIC);
            foreach (self::pack($lengths, $sheetLength, $kerf, static fn(int $length): int => $length) as $bin) {
                $lanes[] = ['width_mm' => $width, 'lengths_mm' => $bin['items'], 'remaining_mm' => $bin['remaining_mm'], 'finished_at_edge' => $bin['finished_at_edge']];
            }
        }
        $sheets = self::pack($lanes, $sheetWidth, $kerf, static fn(array $lane): int => $lane['width_mm']);
        $cutCount = 0;
        $cutLength = 0;
        foreach ($sheets as $sheet) {
            $rips = count($sheet['items']) - (int)$sheet['finished_at_edge'];
            $cutCount += $rips;
            $cutLength += $rips * $sheetLength;
            foreach ($sheet['items'] as $lane) {
                $crosscuts = count($lane['lengths_mm']) - (int)$lane['finished_at_edge'];
                $cutCount += $crosscuts;
                $cutLength += $crosscuts * $lane['width_mm'];
            }
        }
        $grossArea = count($sheets) * $sheetLength * $sheetWidth;
        $costNumerator = $grossArea * $priceCentsPerM2;

        return [
            'sheets' => $sheets,
            'piece_count' => $pieceCount,
            'net_length_mm' => $netLength,
            'net_area_mm2' => $netArea,
            'gross_area_mm2' => $grossArea,
            'cut_count' => $cutCount,
            'cut_length_mm' => $cutLength,
            'material_cents' => intdiv($costNumerator + 500000, 1000000),
            'material_cents_per_m' => intdiv($costNumerator + 500 * $netLength, 1000 * $netLength),
        ];
    }

    /** No new cut when the uncut edge already gives the exact remaining dimension. */
    private static function remaining(int $available, int $piece, int $kerf): ?int
    {
        if ($piece === $available) return 0;
        return $piece + $kerf <= $available ? $available - $piece - $kerf : null;
    }

    /** Best fit over the supplied decreasing sequence. A bin is a strip or a sheet width. */
    private static function pack(array $items, int $capacity, int $kerf, callable $sizeOf): array
    {
        $bins = [];
        foreach ($items as $item) {
            $size = $sizeOf($item);
            $best = null;
            $left = $capacity + 1;
            foreach ($bins as $index => $bin) {
                $remaining = self::remaining($bin['remaining_mm'], $size, $kerf);
                if ($remaining !== null && $remaining < $left) {
                    $best = $index;
                    $left = $remaining;
                }
            }
            if ($best === null) {
                $best = count($bins);
                $bins[] = ['remaining_mm' => $capacity, 'items' => []];
                $left = self::remaining($capacity, $size, $kerf);
            }
            $bins[$best]['finished_at_edge'] = $bins[$best]['remaining_mm'] === $size;
            $bins[$best]['remaining_mm'] = $left;
            $bins[$best]['items'][] = $item;
        }
        return $bins;
    }

    public static function partySeconds(array $plan, int $setupMinutes, int $feedMmPerSecond, int $handlingSecondsPerCut): int
    {
        if ($setupMinutes < 0 || $setupMinutes > 600 || $feedMmPerSecond < 1 || $feedMmPerSecond > 10000
            || $handlingSecondsPerCut < 0 || $handlingSecondsPerCut > 600) {
            throw new DomainException('Controleer insteltijd, zaagsnelheid en handlingtijd.');
        }
        return $setupMinutes * 60
            + intdiv($plan['cut_length_mm'] + $feedMmPerSecond - 1, $feedMmPerSecond)
            + $plan['cut_count'] * $handlingSecondsPerCut;
    }
}
