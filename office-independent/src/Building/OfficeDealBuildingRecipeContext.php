<?php
declare(strict_types=1);

namespace Brebo\Office\Building;

use Brebo\Office\Crm\OfficeCrmDealBuildingLink;
use Brebo\Office\Project\OfficeBuildingElementRepository;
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

    /** Read actual Office building elements; never writes to the building register. */
    public function proposeFromOfficeElements(int $dealId, array $services): array
    {
        if (getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED') !== 'enabled'
            || getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED') !== 'enabled') {
            throw new RuntimeException('Building element schema not verified');
        }
        require_once dirname(__DIR__).'/Project/OfficeBuildingElementRepository.php';
        $reader = new OfficeBuildingElementRepository($this->db);
        return $this->propose($dealId, $services, static function (int $buildingId) use ($reader): array {
            $parts = [];
            foreach ($reader->forBuilding($buildingId) as $element) {
                $parts[] = [
                    'id' => (string)$element['id'],
                    'code' => (string)$element['element_code'],
                    'revision' => (int)($element['revision'] ?? 0),
                    'housing_type_id' => $element['housing_type_id'] ?? null,
                    'classification_code' => (string)$element['classification_code'],
                    'type' => self::classifyElement((string)$element['description']),
                    'quantity' => (string)$element['quantity'],
                    'unit' => (string)$element['unit'],
                    'source_kind' => $element['source_kind'] ?? null,
                    'source_reference' => $element['source_reference'] ?? null,
                ];
            }
            return $parts;
        });
    }

    /** Classification is conservative: ambiguous descriptions require review. */
    private static function classifyElement(string $description): string
    {
        $value = strtolower($description);
        if (str_contains($value, 'kozijn')) return 'kozijn';
        if (str_contains($value, 'glas') || str_contains($value, 'beglazing')) return 'glas';
        return 'unclassified';
    }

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
