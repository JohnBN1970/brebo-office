<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use InvalidArgumentException;

/** Building is canonical owner; Deal and project are contextual references. */
final class OfficeEngineeringBuildingScope
{
    public static function requireBuilding(array $context): array
    {
        $buildingId = filter_var($context['building_id'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if (!is_int($buildingId)) {
            throw new InvalidArgumentException('Engineering vereist een expliciet gebouw');
        }
        return [
            'building_id' => $buildingId,
            'deal_id' => $context['deal_id'] ?? null,
            'project_id' => $context['project_id'] ?? null,
            'zone_ref' => $context['zone_ref'] ?? null,
            'building_part_ref' => $context['building_part_ref'] ?? null,
        ];
    }
}
