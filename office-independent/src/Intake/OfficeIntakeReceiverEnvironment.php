<?php
declare(strict_types=1);
namespace Brebo\Office\Intake;

/** Exact isolated receiver database identities; production is never accepted. */
final class OfficeIntakeReceiverEnvironment
{
    public static function databaseName(string $dsn, string $user, string $host, bool $vpsRouter): ?string
    {
        $database = match (true) {
            $host === 'office-test.brebobv.nl' && $vpsRouter => 'brebo_office_test',
            $host === 'brebobv.nl' && !$vpsRouter => 'u213420663_office_test',
            default => null,
        };
        if ($database === null || $user !== $database) return null;
        return preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);dbname='
            .preg_quote($database, '/').';charset=utf8mb4$/D', $dsn) === 1 ? $database : null;
    }
}
