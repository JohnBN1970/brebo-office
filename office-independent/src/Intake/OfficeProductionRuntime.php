<?php

declare(strict_types=1);

namespace Brebo\Office\Intake;

final class OfficeProductionRuntime
{
    public const HOST = 'office.brebobv.nl';
    public const ROOT = '/srv/brebo/office';
    public const MOUNT = '/office';

    /**
     * The isolated production release may execute native handlers only through
     * the checked router. Request-local dispatch identity cannot be set by HTTP.
     * Recognize the production root or trusted configuration even if the request
     * host or activation flags are absent/mismatched.
     */
    public static function productionHandlerContext(string $handler, array $server): bool
    {
        $release = dirname($handler, 2);
        $resolved = realpath($release);
        $host = strtolower((string)($server['HTTP_HOST'] ?? ''));
        return $release === self::ROOT || str_starts_with($release, self::ROOT . '/')
            || (is_string($resolved) && ($resolved === self::ROOT || str_starts_with($resolved, self::ROOT . '/')))
            || $host === self::HOST || str_starts_with($host, self::HOST . ':')
            || getenv('OFFICE_PUBLIC_HOST') === self::HOST
            || getenv('OFFICE_PRODUCTION_RUNTIME_ENABLED') === 'enabled'
            || (is_string(getenv('OFFICE_PRODUCTION_RELEASE_SHA')) && getenv('OFFICE_PRODUCTION_RELEASE_SHA') !== '');
    }

    /** Pure route/handler/method contract; only the checked router sets the marker. */
    public static function dispatchMatches(string $handler, array $server, ?string $authorizedHandler): bool
    {
        $path = parse_url((string)($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        return is_string($path)
            && (self::routes()[$path] ?? null) === basename($handler)
            && in_array($server['REQUEST_METHOD'] ?? '', self::allowedMethods($path), true)
            && $authorizedHandler !== null
            && $handler === $authorizedHandler
            && realpath($handler) === $handler;
    }

    public static function requireDispatchedHandler(string $handler, array $server): void
    {
        if (!self::productionHandlerContext($handler, $server)) return;
        $authorized = defined('OFFICE_PRODUCTION_DISPATCH_HANDLER')
            ? constant('OFFICE_PRODUCTION_DISPATCH_HANDLER') : null;
        if (!is_string($authorized) || !self::dispatchMatches($handler, $server, $authorized)) {
            http_response_code(404);
            exit('Pagina niet beschikbaar.');
        }
    }

    public static function allows(
        string $release,
        array $server
    ): bool {
        $root = realpath(self::ROOT);
        $resolved = realpath($release);

        $expected = getenv('OFFICE_PRODUCTION_RELEASE_SHA');

        return $root === self::ROOT
            && is_string($expected)
            && preg_match('/^[a-f0-9]{40}$/D', $expected) === 1
            && $resolved === self::ROOT . '/releases/' . $expected
            && self::releaseIdentityVerified($resolved)
            && self::sandboxSettingsAbsent()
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
            || realpath($release) !== $release
            || basename($release) !== $expected
            || !is_file($marker)
            || is_link($marker)
            || !is_readable($marker)) {
            return false;
        }

        $actual = file_get_contents($marker, false, null, 0, 128);

        return is_string($actual)
            && hash_equals($expected, trim($actual));
    }

    /** Fail closed if a production FPM worker inherited sandbox-only settings. */
    public static function sandboxSettingsAbsent(): bool
    {
        foreach (getenv() as $name => $value) {
            if (str_starts_with($name, 'OFFICE_TEST_')
                && $value !== '' && $value !== 'disabled') {
                return false;
            }
        }
        return true;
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
                    \PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );

            $identity = $pdo->query(
                "SELECT DATABASE() AS db_name, SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AS db_user"
            )->fetch(\PDO::FETCH_ASSOC);

            return is_array($identity)
                && ($identity['db_name'] ?? null) === 'brebo_office_prod'
                && ($identity['db_user'] ?? null) === 'brebo_office_prod';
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

    /**
     * Initial project pilot is deliberately read-only at the HTTP route boundary.
     * Authentication retains its own existing method, origin and CSRF guards.
     * This allowlist is not production-release approval or acceptance of writes.
     */
    public static function allowedMethods(string $path): array
    {
        return match ($path) {
            '/', '/office', '/office/', '/office/home',
            '/office/projecten', '/office/projecten/detail' => ['GET'],
            '/office/inloggen', '/office/wachtwoord-vergeten',
            '/office/wachtwoord-herstellen' => ['GET', 'POST'],
            '/office/uitloggen' => ['POST'],
            default => [],
        };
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
