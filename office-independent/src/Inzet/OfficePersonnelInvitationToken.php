<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficePersonnelInvitationToken
{
    public static function issue(): array
    {
        $token = bin2hex(random_bytes(32));

        return [
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'expires_at' => (
                new \DateTimeImmutable(
                    '+48 hours',
                    new \DateTimeZone('UTC')
                )
            )->format('Y-m-d H:i:s')
        ];
    }

    public static function matches(
        string $token,
        string $storedHash
    ): bool {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return false;
        }

        return hash_equals(
            $storedHash,
            hash('sha256', $token)
        );
    }
}
