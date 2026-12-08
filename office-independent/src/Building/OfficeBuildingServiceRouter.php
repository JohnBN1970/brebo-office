<?php
declare(strict_types=1);

namespace Brebo\Office\Building;

use InvalidArgumentException;

/**
 * Deterministic service routing. Building data is read-only input; the deal
 * defines the commissioned scope. AI may suggest recipes, never approve them.
 */
final class OfficeBuildingServiceRouter
{
    private const SERVICES = [
        'montage' => ['install', 'seal', 'equipment'],
        'kozijnen_leveren' => ['window_supply', 'transport'],
        'kozijnen_leveren_plaatsen' => ['window_supply', 'transport', 'install', 'seal', 'equipment'],
        'glas_leveren' => ['glass_supply', 'transport'],
        'glas_plaatsen' => ['glass_install', 'seal', 'equipment'],
        'glas_leveren_plaatsen' => ['glass_supply', 'transport', 'glass_install', 'seal', 'equipment'],
        'bouw' => ['construction_scope'],
        'mjop' => ['condition_survey', 'maintenance_measures', 'long_term_plan'],
        'bouwadvies' => ['document_review', 'site_survey', 'technical_report'],
        'bouwbegeleiding' => ['preparation', 'site_supervision', 'quality_review', 'handover'],
    ];

    public static function propose(array $building, array $deal): array
    {
        $buildingId = $building['id'] ?? null;
        $dealId = $deal['id'] ?? null;
        $services = $deal['services'] ?? null;
        if ((!is_int($buildingId) && !is_string($buildingId)) || (string)$buildingId === ''
            || (!is_int($dealId) && !is_string($dealId)) || (string)$dealId === ''
            || !is_array($services) || $services === []) {
            throw new InvalidArgumentException('Building, deal and commissioned services required');
        }

        $recipes = [];
        $unknown = [];
        foreach ($services as $service) {
            if (!is_string($service) || !isset(self::SERVICES[$service])) {
                throw new InvalidArgumentException('Unknown commissioned service');
            }
            foreach (self::SERVICES[$service] as $recipe) {
                $recipes[$recipe] = true;
            }
        }
        $parts = $building['parts'] ?? [];
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Building parts must be an array');
        }
        foreach ($parts as $part) {
            if (!is_array($part) || !isset($part['id'], $part['type'])) {
                $unknown[] = 'Bouwdeel zonder identificatie of type';
            }
        }
        if ($parts === []) {
            $unknown[] = 'Geen bouwdelen geregistreerd; hoeveelheden nog te controleren';
        }
        return [
            'building_id' => $buildingId,
            'deal_id' => $dealId,
            'services' => array_values(array_unique($services)),
            'recipe_candidates' => array_keys($recipes),
            'building_part_snapshot' => $parts,
            'questions' => $unknown,
            'status' => 'proposed',
            'requires_calculator_approval' => true,
        ];
    }
}
