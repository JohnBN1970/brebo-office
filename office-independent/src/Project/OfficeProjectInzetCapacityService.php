<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use InvalidArgumentException;
use PDO;
use RuntimeException;

require_once __DIR__ . '/OfficeProjectInzetAvailabilityReader.php';
require_once __DIR__ . '/OfficeProjectInzetCapacityBridge.php';

/**
 * Read-only operational composition for the native Office planning service.
 * The calling controller must verify personnel visibility and project scope
 * using authoritative Office identities before invoking this service.
 */
final class OfficeProjectInzetCapacityService
{
    public function __construct(private PDO $db) {}

    /**
     * @param list<int> $authorizedPersonIds Office Inzet person IDs, verified by caller
     * @param list<int> $authorizedProjectIds Office project IDs, verified by caller
     * @return list<array<string,mixed>>
     */
    public function readForAuthorizedScope(
        string $fromDate,
        string $throughDate,
        array $authorizedPersonIds,
        array $authorizedProjectIds
    ): array {
        if (!$authorizedPersonIds || !$authorizedProjectIds) {
            throw new InvalidArgumentException('EMPTY_AUTHORIZED_SCOPE');
        }
        foreach ([$authorizedPersonIds, $authorizedProjectIds] as $ids) {
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new InvalidArgumentException('INVALID_AUTHORIZED_SCOPE');
                }
            }
        }

        // The reader and bridge are read-only; restrict at the SQL boundary
        // to avoid exposing another team's people or projects in aggregates.
        $people = array_values(array_unique($authorizedPersonIds));
        $projects = array_values(array_unique($authorizedProjectIds));
        $personMarks = implode(',', array_fill(0, count($people), '?'));
        $projectMarks = implode(',', array_fill(0, count($projects), '?'));
        $db = $this->db;
        // This service currently requires a pre-authorized isolated database view
        // or an adapter with row-level access constraints. Do not run unscoped
        // reads and filter the resulting personnel data in application memory.
        throw new RuntimeException('SCOPED_INZET_QUERY_ADAPTER_REQUIRED');
    }
}
