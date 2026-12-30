<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

require_once __DIR__.'/OnSitePresenceIntervalProjector.php';

final class OfficeManualHoursOverlapGuard
{
    public function __construct(private PDO $db) {}

    public function assertNoOnSiteOverlap(
        int $person,
        int $start,
        int $end
    ): void {
        $q = $this->db->prepare(
            'SELECT event_id,person_id,project_id,
                    zone_id,event_kind,occurred_at_utc
             FROM office_onsite_event_inbox
             WHERE person_id=?
             ORDER BY occurred_at_utc,event_id
             LIMIT 10001'
        );

        $q->execute([$person]);
        $events = $q->fetchAll(PDO::FETCH_ASSOC);

        if (count($events) > 10000) {
            throw new DomainException(
                'OnSite geschiedenis vereist aanvullende controle'
            );
        }

        $projection =
            (new OnSitePresenceIntervalProjector())
            ->project($events);

        if ($projection['exceptions'] !== []) {
            throw new DomainException(
                'Los eerst de OnSite afwijkingen op'
            );
        }

        $utc = new DateTimeZone('UTC');

        foreach ($projection['intervals'] as $interval) {
            $from = (new DateTimeImmutable(
                $interval['entered_at'],$utc
            ))->getTimestamp();

            $until = (new DateTimeImmutable(
                $interval['left_at'],$utc
            ))->getTimestamp();

            if ($from < $end && $until > $start) {
                throw new DomainException(
                    'Registratie overlapt met OnSite uren'
                );
            }
        }

        foreach ($projection['active'] as $active) {
            $from = (new DateTimeImmutable(
                $active['entered_at'],$utc
            ))->getTimestamp();

            if ($from < $end) {
                throw new DomainException(
                    'Registratie overlapt met open OnSite sessie'
                );
            }
        }
    }
}
