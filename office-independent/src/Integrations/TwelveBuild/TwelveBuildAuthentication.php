<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** Read-only connector authentication: verified POST /tokens query contract. */
final class TwelveBuildAuthentication
{
    public static function request(#[\SensitiveParameter] string $login, #[\SensitiveParameter] string $apiKey): array
    {
        if (trim($login) === '' || trim($apiKey) === '' || preg_match('/[\x00-\x1f\x7f]/', $login . $apiKey)) {
            throw new \InvalidArgumentException('12Build login and API key are required.');
        }
        return ['method' => 'POST', 'query' => ['login' => $login, 'apiKey' => $apiKey]];
    }

    public static function parse(#[\SensitiveParameter] array $response): array
    {
        $token = $response['token'] ?? null;
        if (!is_string($token) || trim($token) === '' || preg_match('/[\x00-\x1f\x7f]/', $token)) {
            throw new \UnexpectedValueException('12Build token missing or invalid.');
        }
        return ['token' => $token, 'expires_in' => 3600];
    }
}
