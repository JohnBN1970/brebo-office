<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class OfficePersonnelNumberGenerator
{
    public static function format(int $number): string
    {
        if ($number < 1) {
            throw new InvalidArgumentException(
                'Invalid personnel number'
            );
        }

        return sprintf('BREBO-P-%04d', $number);
    }

    public static function next(PDO $pdo): string
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException(
                'Personnel registration requires a transaction'
            );
        }

        $stmt = $pdo->query(
            "SELECT last_number
             FROM office_personnel_number_sequence
             WHERE sequence_key = 'BREBO-P'
             FOR UPDATE"
        );

        $current = $stmt->fetchColumn();

        if ($current === false) {
            throw new RuntimeException(
                'Personnel sequence not initialized'
            );
        }

        $existing = $pdo->query(
            "SELECT COALESCE(MAX(
                CAST(SUBSTRING(personnel_number, 9) AS UNSIGNED)
             ), 0)
             FROM office_inzet_people
             WHERE personnel_number REGEXP '^BREBO-P-[0-9]+$'"
        )->fetchColumn();

        $next = max((int) $current, (int) $existing) + 1;

        $stmt = $pdo->prepare(
            "UPDATE office_personnel_number_sequence
             SET last_number = ?
             WHERE sequence_key = 'BREBO-P'"
        );

        $stmt->execute([$next]);

        return self::format($next);
    }
}
