<?php
declare(strict_types=1);

namespace Brebo\Office\Quotation;

use DomainException;

final class OfficeQuotationTermSchedule
{
    /** One percentage and description per nonempty line, in contract order. */
    public static function parse(string $input): array
    {
        if (strlen($input) > 16000) throw new DomainException('Termijnschema te lang.');
        $schedule = [];
        foreach (explode("\n", trim($input)) as $line) {
            if (trim($line) === '') continue;
            if (!preg_match('/^(\d{1,3})(?:[.,](\d{1,2}))?\s*%\s+(.+)$/uD', trim($line), $match)) {
                throw new DomainException('Vul per termijn een percentage en omschrijving in.');
            }
            $schedule[] = [
                'basis_points' => (int)$match[1] * 100 + (int)str_pad($match[2], 2, '0'),
                'description' => trim($match[3]),
            ];
        }
        self::validate($schedule);
        return $schedule;
    }

    public static function validate(array $schedule): void
    {
        if (!array_is_list($schedule) || count($schedule) > 100) throw new DomainException('Ongeldig aantal termijnen.');
        $sum = 0;
        foreach ($schedule as $term) {
            if (!is_array($term) || !is_int($term['basis_points'] ?? null)
                || $term['basis_points'] < 1 || $term['basis_points'] > 10000
                || !is_string($term['description'] ?? null) || trim($term['description']) === ''
                || mb_strlen($term['description']) > 255 || preg_match('/[[:cntrl:]]/u', $term['description'])) {
                throw new DomainException('Ongeldige termijn.');
            }
            $sum += $term['basis_points'];
        }
        if ($schedule && $sum !== 10000) throw new DomainException('De termijnen moeten samen 100% bedragen.');
    }

    public static function percentage(int $points): string
    {
        return sprintf('%d.%02d', intdiv($points, 100), $points % 100);
    }

    /** Round cumulative shares so the final term closes the exact contract amount. */
    public static function amounts(array $schedule, int $cents): array
    {
        self::validate($schedule);
        if ($cents < 0 || $cents > 99999999999999) throw new DomainException('Ongeldig termijnbedrag.');
        $points = $previous = 0;
        $amounts = [];
        foreach ($schedule as $term) {
            $points += $term['basis_points'];
            $next = intdiv($cents * $points + 5000, 10000);
            $amounts[] = sprintf('%d.%02d', intdiv($next - $previous, 100), ($next - $previous) % 100);
            $previous = $next;
        }
        return $amounts;
    }
}
