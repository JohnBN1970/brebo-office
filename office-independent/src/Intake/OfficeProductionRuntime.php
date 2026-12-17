<?php

declare(strict_types=1);

namespace Brebo\Office\Intake;

final class OfficeProductionRuntime
{
    public const HOST = 'office.brebobv.nl';
    public const ROOT = '/srv/brebo/office';
    public const MOUNT = '/office';

    public static function allows(
        string $release,
        array $server
    ): bool {
        $root = realpath(self::ROOT);
        $resolved = realpath($release);

        return $root !== false
            && $resolved !== false
            && str_starts_with($resolved, $root . '/releases/')
            && self::releaseIdentityVerified($resolved)
            && ($server['HTTP_HOST'] ?? '') === self::HOST
            && ($server['HTTPS'] ?? '') === 'on'
            && getenv('OFFICE_BASE_PATH') === self::MOUNT
            && getenv('OFFICE_PUBLIC_HOST') === self::HOST
            && getenv('OFFICE_PRODUCTION_RUNTIME_ENABLED') === 'enabled';
    }

    public static function releaseIdentityVerified(string $release): bool
    {
        $marker = $release . '/.office-source-sha';
        $expected = getenv('OFFICE_PRODUCTION_RELEASE_SHA');

        if (!is_string($expected)
            || preg_match('/^[a-f0-9]{40}$/D', $expected) !== 1
            || !is_file($marker)
            || is_link($marker)
            || !is_readable($marker)) {
            return false;
        }

        $actual = file_get_contents($marker);

        return is_string($actual)
            && hash_equals($expected, trim($actual));
    }

    public static function databaseConnectionVerified(): bool
    {
        if (!self::databaseIsolated()) {
            return false;
        }

        try {
            $pdo = new \PDO(
                getenv('OFFICE_INTAKE_PDO_DSN'),
                getenv('OFFICE_INTAKE_DB_USER'),
                getenv('OFFICE_INTAKE_DB_PASSWORD'),
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_TIMEOUT => 3,
                ]
            );

            return $pdo->query('SELECT DATABASE()')
                ->fetchColumn() === 'brebo_office_prod';
        } catch (\Throwable $exception) {
            return false;
        }
    }

    public static function databaseIsolated(): bool
    {
        $dsn = getenv('OFFICE_INTAKE_PDO_DSN');
        $user = getenv('OFFICE_INTAKE_DB_USER');
        $password = getenv('OFFICE_INTAKE_DB_PASSWORD');

        return is_string($dsn)
            && in_array($dsn, [
                'mysql:host=localhost;dbname=brebo_office_prod;charset=utf8mb4',
                'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_office_prod;charset=utf8mb4',
            ], true)
            && $user === 'brebo_office_prod'
            && is_string($password)
            && $password !== '';
    }

    public static function storageIsolated(): bool
    {
        $expected = self::ROOT . '/shared/documents';
        $configured = getenv('OFFICE_DOCUMENT_STORAGE_ROOT');

        if ($configured !== $expected) {
            return false;
        }

        return realpath($expected) === $expected
            && is_dir($expected)
            && is_readable($expected)
            && is_writable($expected);
    }

    public static function projectsEnabled(): bool
    {
        return getenv('OFFICE_PRODUCTION_RUNTIME_ENABLED') === 'enabled'
            && getenv('OFFICE_NATIVE_PROJECTS_ENABLED') === 'enabled'
            && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') === 'enabled';
    }

    public static function routes(): array
    {
        return [
            '/office/inloggen' => 'office-login.php',
            '/office/wachtwoord-vergeten' => 'office-password-reset.php',
            '/office/wachtwoord-herstellen' => 'office-password-reset.php',
            '/office/uitloggen' => 'office-logout.php',
            '/office/projecten' => 'office-projects.php',
            '/office/projecten/detail' => 'office-project.php',
        ];
    }
}
