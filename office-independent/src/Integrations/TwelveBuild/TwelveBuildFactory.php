<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** Build a read-only connector from the existing private runtime boundary. */
final class TwelveBuildFactory
{
    public static function fromPrivateConfig(string $configPath): TwelveBuildClient
    {
        return self::client(TwelveBuildPrivateConfig::load($configPath));
    }

    public static function invitationsFromProcessEnvironment(): TwelveBuildInvitations
    {
        $config = TwelveBuildPrivateConfig::fromProcessEnvironment();
        [$request, $parse] = self::authCallbacks($config);
        return new TwelveBuildInvitations(self::client($config), $request, $parse);
    }

    private static function client(#[\SensitiveParameter] array $config): TwelveBuildClient
    {
        return new TwelveBuildClient($config['base_url'], $config['api_key'], '/tokens', new TwelveBuildHttpTransport());
    }

    public static function authCallbacks(#[\SensitiveParameter] array $config): array
    {
        $login = $config['login'] ?? '';
        if (!is_string($login) || trim($login) === '') {
            throw new \InvalidArgumentException('Missing 12Build login.');
        }
        return [
            static fn (#[\SensitiveParameter] string $key): array => TwelveBuildAuthentication::request($login, $key),
            static fn (#[\SensitiveParameter] array $response): array => TwelveBuildAuthentication::parse($response),
        ];
    }
}
