<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficePersonnelAccountStatus
{
    public static function label(
        bool $linked,
        bool $active,
        ?string $invitationStatus,
        ?string $expiresAt
    ): string {
        if (!$linked) {
            return 'Geen gebruikersaccount';
        }


        if ($linked && !$active && $invitationStatus === 'unknown') {
            return 'Verzendstatus onzeker - controle vereist';
        }

        if ($active) {
            return 'Account actief';
        }

        if ($invitationStatus === 'sent') {
            $expiry = $expiresAt === null
                ? false
                : strtotime($expiresAt . ' UTC');

            if ($expiry === false || $expiry <= time()) {
                return 'Uitnodiging verlopen';
            }

            return 'Wacht op activering';
        }

        return match ($invitationStatus) {
            'pending' => 'Uitnodiging klaar voor verzending',
            'sending' => 'Uitnodiging wordt verzonden',
            'failed' => 'Verzending mislukt',
            'accepted' => 'Account gedeactiveerd',
            default => 'Account inactief'
        };
    }
}
