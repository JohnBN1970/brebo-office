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
            && is_file($resolved . '/.office-source-sha')
            && ($server['HTTP_HOST'] ?? '') === self::HOST
            && ($server['HTTPS'] ?? '') === 'on'
            && getenv('OFFICE_BASE_PATH') === self::MOUNT
            && getenv('OFFICE_PUBLIC_HOST') === self::HOST
            && getenv('OFFICE_PRODUCTION_RUNTIME_ENABLED') === 'enabled';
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
            '/office/uitloggen' => 'office-logout.php',
            '/office/projecten' => 'office-projects.php',
            '/office/projecten/detail' => 'office-project.php',
        ];
    }
}
