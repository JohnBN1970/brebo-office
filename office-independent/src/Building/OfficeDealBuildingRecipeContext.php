<?php
declare(strict_types=1);

namespace Brebo\Office\Building;

use Brebo\Office\Crm\OfficeCrmDealBuildingLink;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Read-only adapter for the existing CRM Deal-to-building link and Office
 * building register. Caller must enforce Deal read authorization.
 * Building parts must come from an explicitly supplied, verified reader.
 */
final class OfficeDealBuildingRecipeContext
{
    public function __construct(private PDO $db) {}

    public function propose(int $dealId, array $services, callable $readBuildingParts): array
    {
        if ($dealId < 1 || $services === []) {
            throw new InvalidArgumentException('Deal and services required');
        }
        $link = new OfficeCrmDealBuildingLink($this->db);
        $ids = $link->buildingIds($dealId);
        if ($ids === []) {
            throw new RuntimeException('Deal has no linked buildings');
        }
        $query = $this->db->prepare('SELECT id,building_name FROM office_buildings WHERE id=? AND active=1');
        $proposals = [];
        foreach ($ids as $id) {
            $query->execute([$id]);
            $building = $query->fetch(PDO::FETCH_ASSOC);
            $query->closeCursor();
            if (!is_array($building)) {
                throw new RuntimeException('Linked building unavailable');
            }
            $parts = $readBuildingParts($id);
            if (!is_array($parts)) {
                throw new RuntimeException('Building part reader must return an array');
            }
            $routing = OfficeBuildingServiceRouter::propose(
                ['id' => $id, 'parts' => $parts],
                ['id' => $dealId, 'services' => $services]
            );
            $proposal = OfficeBuildingRecipeProposal::fromRouting($routing);
            $proposal['building_name'] = $building['building_name'];
            $proposals[] = $proposal;
        }
        return [
            'deal_id' => $dealId,
            'buildings' => $proposals,
            'status' => 'proposed',
            'requires_calculator_approval' => true,
        ];
    }
}
