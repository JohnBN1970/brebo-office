<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

final class OnSiteZoneTestDatabase
{
    public static function allows(string $dsn, string $user): bool
    {
        return preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);dbname=(brebo_office_test|u213420663_office_test);charset=utf8mb4$/D', $dsn, $match) === 1
            && $user === $match[1];
    }
}
