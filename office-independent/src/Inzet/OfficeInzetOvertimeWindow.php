<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Pure projection of an approved overtime end. This is NOT an approval store
 * or permission check. Callers must supply only authorized, non-revoked grants.
 */
final class OfficeInzetOvertimeWindow
{
    /**
     * @param array<int,array{scope:string,end:string}> $grants
     * @return array{end:int,end_label:string,overtime:bool}
     */
    public static function resolve(DateTimeImmutable $day, string $standardEnd, array $grants): array
    {
        $zone = new DateTimeZone('Europe/Brussels');
        $day = $day->setTimezone($zone);
        $standard = self::at($day, $standardEnd);
        $team = null;
        $individual = null;
        foreach ($grants as $grant) {
            $scope = $grant['scope'] ?? '';
            if ($scope !== 'team' && $scope !== 'individual') {
                throw new DomainException('Ongeldige overwerkscope');
            }
            $end = self::at($day, (string)($grant['end'] ?? ''));
            if ($end <= $standard) {
                throw new DomainException('Overwerkeindtijd moet na standaard eindtijd liggen');
            }
            if ($scope === 'individual') {
                if ($individual !== null) throw new DomainException('Meerdere individuele overwerkvrijgaven');
                $individual = $end;
            } else {
                if ($team !== null) throw new DomainException('Meerdere ploegvrijgaven');
                $team = $end;
            }
        }
        $chosen = $individual ?? $team ?? $standard;
        return [
            'end' => $chosen->getTimestamp(),
            'end_label' => $chosen->format('H:i'),
            'overtime' => $chosen > $standard,
        ];
    }

    private static function at(DateTimeImmutable $day, string $time): DateTimeImmutable
    {
        if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
            throw new DomainException('Ongeldige lokale eindtijd');
        }
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $result = $day->setTime($hour, $minute);
        if ($result->format('H:i') !== $time) {
            throw new DomainException('Niet-bestaande lokale eindtijd');
        }
        return $result;
    }
}
