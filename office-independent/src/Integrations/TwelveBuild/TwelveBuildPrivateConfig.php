<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** Credentials belong to the dedicated CLI worker, never the web process. */
final class TwelveBuildPrivateConfig
{
    public const BASE_URL = 'https://app.12build.com/nl_NL/rest/bs_1.0';

    /**
     * The service manager reads its root-owned EnvironmentFile. The CLI
     * process inherits only the configured values; PHP never opens that file.
     */
    public static function fromProcessEnvironment(): array
    {
        self::requireCli();
        return self::validate([
            'login' => getenv('TWELVEBUILD_LOGIN', true),
            'api_key' => getenv('TWELVEBUILD_API_KEY', true),
            'base_url' => self::BASE_URL,
        ]);
    }

    /** Compatibility for existing private CLI PHP configuration files only. */
    public static function load(string $path): array
    {
        self::requireCli();
        if ($path === '' || !str_starts_with($path, '/') || !is_file($path) || is_link($path)) {
            throw new \RuntimeException('12Build private configuration unavailable.');
        }
        $permissions = fileperms($path);
        if ($permissions === false || ($permissions & 0037) !== 0 || !is_readable($path)) {
            throw new \RuntimeException('12Build private configuration permissions are unsafe.');
        }
        $config = require $path;
        if (!is_array($config)) {
            throw new \RuntimeException('Invalid 12Build private configuration.');
        }
        return self::validate($config);
    }

    private static function requireCli(): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new \RuntimeException('12Build credentials are available only to the CLI worker.');
        }
    }

    private static function validate(#[\SensitiveParameter] array $config): array
    {
        foreach (['login', 'api_key'] as $field) {
            $value = $config[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new \RuntimeException('Missing or invalid 12Build configuration field: ' . $field);
            }
        }
        $base = $config['base_url'] ?? null;
        if (!is_string($base) || rtrim($base, '/') !== self::BASE_URL) {
            throw new \RuntimeException('12Build API base URL does not match the verified endpoint.');
        }
        return ['login' => $config['login'], 'api_key' => $config['api_key'], 'base_url' => self::BASE_URL];
    }
}
