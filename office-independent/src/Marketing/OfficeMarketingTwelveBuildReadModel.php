<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use PDO;
use PDOException;

/**
 * Read-only 12Build intake projection for an authorized company CRM reader.
 * The caller supplies verified intake/schema readiness; this model never probes
 * credentials, activates a source, contacts 12Build or imports a CRM record.
 */
final class OfficeMarketingTwelveBuildReadModel
{
    private const RECENT_LIMIT = 20;

    public function __construct(private readonly PDO $db) {}

    public function snapshot(bool $intakeReady = false): array
    {
        $result = [
            'owner' => 'Marketing',
            'integration' => [
                'state' => 'unverified',
                'credentials_state' => 'unknown',
                'sync_state' => 'unknown',
            ],
            'intake' => $this->unavailableIntake(),
        ];
        if (!$intakeReady) return $result;

        try {
            $source = $this->exactText('r.source');
            $parameter = $this->exactText('?');
            $from = ' FROM office_intake_requests r'
                .' LEFT JOIN office_intake_lead_links k ON k.intake_id = r.id AND k.lead_id > 0'
                ." AND TRIM(k.verified_by) <> '' AND k.verified_at IS NOT NULL"
                .' LEFT JOIN office_crm_leads l ON l.id = k.lead_id AND l.id > 0'
                .' WHERE r.id > 0 AND '.$source.' IN ('.$parameter.', '.$parameter.')';
            $sources = ['twelvebuild', '12build'];
            $counts = $this->rows(
                'SELECT COUNT(DISTINCT r.id) AS requests,'
                .' COUNT(DISTINCT CASE WHEN '.$source.' = '.$this->exactText("'twelvebuild'").' THEN r.id END) AS canonical_requests,'
                .' COUNT(DISTINCT CASE WHEN '.$source.' = '.$this->exactText("'12build'").' THEN r.id END) AS legacy_requests,'
                .' COUNT(DISTINCT CASE WHEN l.id IS NOT NULL THEN r.id END) AS linked_requests,'
                .' COUNT(DISTINCT l.id) AS linked_leads, MAX(r.received_at) AS last_received_at'
                .$from,
                $sources
            )[0];
            $recent = $this->rows(
                'SELECT r.id, r.source, r.source_request_id, r.received_at, r.status, l.id AS lead_id'
                .$from.' ORDER BY r.received_at DESC, r.id DESC LIMIT '.self::RECENT_LIMIT,
                $sources
            );
            foreach ($recent as &$request) {
                $request['id'] = (int)$request['id'];
                $request['lead_id'] = $request['lead_id'] !== null && (int)$request['lead_id'] > 0
                    ? (int)$request['lead_id'] : null;
            }
            unset($request);
            $requests = (int)$counts['requests'];
            $linked = (int)$counts['linked_requests'];
            $result['intake'] = [
                'available' => true,
                'state' => $requests === 0 ? 'empty' : 'available',
                'scope' => 'stored_requests',
                'requests' => $requests,
                'canonical_requests' => (int)$counts['canonical_requests'],
                'legacy_requests' => (int)$counts['legacy_requests'],
                'linked_requests' => $linked,
                'unlinked_requests' => $requests - $linked,
                'linked_leads' => (int)$counts['linked_leads'],
                'last_received_at' => $counts['last_received_at'],
                'recent_requests' => $recent,
            ];
        } catch (PDOException) {
            // A stale readiness flag or incomplete schema must never become a
            // zero count or expose database/connection details to the screen.
        }
        return $result;
    }

    private function unavailableIntake(): array
    {
        return [
            'available' => false, 'state' => 'unavailable', 'scope' => 'stored_requests',
            'requests' => null, 'canonical_requests' => null, 'legacy_requests' => null,
            'linked_requests' => null, 'unlinked_requests' => null, 'linked_leads' => null,
            'last_received_at' => null, 'recent_requests' => [],
        ];
    }

    private function exactText(string $expression): string
    {
        // Avoid MySQL case-insensitive/PAD SPACE aliases widening the source.
        return 'CAST('.$expression.' AS '.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'BINARY' : 'BLOB').')';
    }

    private function rows(string $sql, array $parameters): array
    {
        $statement = $this->db->prepare($sql);
        if ($statement === false || !$statement->execute($parameters)) {
            throw new PDOException('12Build intake projection is unavailable.');
        }
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
