<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use LogicException;

final class OfficePersonnelAccountAudit
{
    public static function record(
        PDO $db,
        int $personId,
        int $accountId,
        ?int $actorId,
        string $event
    ): void {
        if (!$db->inTransaction()) {
            throw new LogicException('Account audit requires transaction');
        }

        if ($personId < 1 || $accountId < 1
            || ($actorId !== null && $actorId < 1)) {
            throw new DomainException('Invalid audit identity');
        }

        $allowed = [
            'account_registered',
            'invitation_reserved',
            'invitation_sent',
            'invitation_unknown',
            'invitation_revoked',
            'account_activated',
            'account_deactivated', 'account_reactivated',
            'permissions_changed'
        ];

        if (!in_array($event, $allowed, true)) {
            throw new DomainException('Invalid audit event');
        }

        $q = $db->prepare(
            'INSERT INTO office_personnel_account_audit
             (person_id,operator_id,actor_operator_id,event_type,created_at)
             VALUES (?,?,?,?,UTC_TIMESTAMP())'
        );

        $q->execute([
            $personId,
            $accountId,
            $actorId,
            $event
        ]);
    }
}
