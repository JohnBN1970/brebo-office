<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__.'/OfficePersonnelInvitationReservation.php';
require_once __DIR__.'/OfficePersonnelInvitationTransport.php';
require_once __DIR__.'/OfficePersonnelAccountAudit.php';

final class OfficePersonnelInvitationDispatch
{
    public function __construct(private PDO $db)
    {
    }

    public function dispatch(
        int $personId,
        string $operatorId
    ): string {
        $transport = OfficePersonnelInvitationTransport::create();

        $reservation = (
            new OfficePersonnelInvitationReservation($this->db)
        )->reserve($personId,$operatorId);

        try {
            $transport->send(
                $reservation['email'],
                $reservation['token']
            );

        } catch (Throwable $error) {
            unset($reservation['token']);

            $this->finish(
                $reservation,
                $operatorId,
                false
            );

            throw new RuntimeException(
                'Verzendstatus onzeker. Controle vereist.'
            );
        }

        unset($reservation['token']);

        $this->finish(
            $reservation,
            $operatorId,
            true
        );

        return 'sent';
    }

    private function finish(
        array $reservation,
        string $actorId,
        bool $sent
    ): void {
        $this->db->beginTransaction();

        try {
            $status = $sent ? 'sent' : 'unknown';

            $q = $this->db->prepare(
                "UPDATE office_personnel_account_invitations
                 SET status=?,
                     sent_at=CASE
                         WHEN ?=1 THEN UTC_TIMESTAMP()
                         ELSE NULL
                     END
                 WHERE id=?
                   AND person_id=?
                   AND operator_id=?
                   AND token_hash=?
                   AND status='sending'"
            );

            $q->execute([
                $status,
                $sent ? 1 : 0,
                $reservation['invitation_id'],
                $reservation['person_id'],
                $reservation['operator_id'],
                $reservation['token_hash']
            ]);

            if ($q->rowCount() !== 1) {
                throw new RuntimeException(
                    'Uitnodigingsstatus gewijzigd.'
                );
            }

            OfficePersonnelAccountAudit::record(
                $this->db,
                $reservation['person_id'],
                $reservation['operator_id'],
                (int)$actorId,
                $sent
                    ? 'invitation_sent'
                    : 'invitation_unknown'
            );

            $this->db->commit();

        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
