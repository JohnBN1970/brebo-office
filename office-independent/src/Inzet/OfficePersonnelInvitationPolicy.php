<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficePersonnelInvitationPolicy
{
    public static function isAcceptable(
        array $invitation,
        \DateTimeImmutable $now
    ): bool {
        if (($invitation['status'] ?? '') !== 'sent') {
            return false;
        }

        if (empty($invitation['operator_id'])
            || empty($invitation['person_id'])
            || !empty($invitation['accepted_at'])) {
            return false;
        }

        $expiry = $invitation['expires_at'] ?? '';

        if (!is_string($expiry)) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $expiry,
            new \DateTimeZone('UTC')
        );

        return $date !== false
            && $date->format('Y-m-d H:i:s') === $expiry
            && $date > $now;
    }
}
