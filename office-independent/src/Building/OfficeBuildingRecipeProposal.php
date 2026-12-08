<?php
declare(strict_types=1);

namespace Brebo\Office\Building;

use InvalidArgumentException;

/**
 * Builds reviewable work-package proposals from a Deal service scope and a
 * building-part snapshot. This is not AI inference and does not price work.
 */
final class OfficeBuildingRecipeProposal
{
    private const APPLICABLE_TYPES = [
        'window_supply' => ['kozijn', 'window'],
        'install' => ['kozijn', 'window'],
        'glass_supply' => ['glas', 'glass'],
        'glass_install' => ['glas', 'glass'],
        'seal' => ['kozijn', 'window', 'glas', 'glass'],
        'equipment' => ['kozijn', 'window', 'glas', 'glass'],
    ];

    public static function fromRouting(array $routing): array
    {
        if (($routing['status'] ?? null) !== 'proposed'
            || ($routing['requires_calculator_approval'] ?? null) !== true
            || !is_array($routing['recipe_candidates'] ?? null)
            || !is_array($routing['building_part_snapshot'] ?? null)) {
            throw new InvalidArgumentException('Unapproved routing proposal required');
        }

        $lines = [];
        $questions = $routing['questions'] ?? [];
        foreach ($routing['building_part_snapshot'] as $part) {
            if (!is_array($part) || !isset($part['id'], $part['type'])
                || !is_scalar($part['id']) || trim((string)$part['id']) === ''
                || !is_string($part['type'])) {
                $questions[] = 'Bouwdeel mist een geldig ID of type';
                continue;
            }
            $type = strtolower(trim($part['type']));
            $quantity = $part['quantity'] ?? null;
            if (!is_string($quantity) || !preg_match('/^(?:[0-9]{1,14})(?:\\.[0-9]{1,4})?$/D', $quantity) || (float)$quantity <= 0) {
                $questions[] = 'Hoeveelheid controleren voor bouwdeel '.(string)$part['id'];
                $quantity = null;
            }
            if (($part['housing_type_id'] ?? null) !== null) {
                $questions[] = 'Bouwdeel '.(string)$part['id'].' is per woningtype; bepaal eerst de totale gebouwhoeveelheid';
                $quantity = null;
            }
            if ($type === 'unclassified') {
                $questions[] = 'Bouwdeel '.(string)$part['id'].' vereist classificatiecontrole';
            }
            foreach ($routing['recipe_candidates'] as $recipe) {
                if (!is_string($recipe) || !isset(self::APPLICABLE_TYPES[$recipe])
                    || !in_array($type, self::APPLICABLE_TYPES[$recipe], true)) {
                    continue;
                }
                // Seal length and equipment use cannot be inferred from window/glass count.
                // Keep those quantities explicitly open for the calculator.
                $lineQuantity = in_array($recipe, ['seal', 'equipment'], true) ? null : $quantity;
                if ($lineQuantity === null && in_array($recipe, ['seal', 'equipment'], true)) {
                    $questions[] = 'Werkpakket '.$recipe.' bij bouwdeel '.(string)$part['id'].' vereist eigen hoeveelheid en eenheid';
                }
                $lines[] = [
                    'building_part_id' => (string)$part['id'],
                    'recipe_code' => $recipe,
                    'quantity' => $lineQuantity,
                    'unit' => in_array($recipe, ['seal', 'equipment'], true) ? null : (is_string($part['unit'] ?? null) ? $part['unit'] : 'st'),
                    'labor_norm' => null,
                    'material_unit_cost_cents' => null,
                    'equipment_unit_cost_cents' => null,
                    'status' => 'requires_review',
                ];
            }
        }
        foreach ($routing['recipe_candidates'] as $recipe) {
            if (!isset(self::APPLICABLE_TYPES[$recipe])) {
                $questions[] = 'Werkpakket '.$recipe.' vereist aparte scopebepaling';
            }
        }
        return [
            'building_id' => $routing['building_id'] ?? null,
            'deal_id' => $routing['deal_id'] ?? null,
            'lines' => $lines,
            'questions' => array_values(array_unique($questions)),
            'status' => 'proposed',
            'requires_calculator_approval' => true,
        ];
    }
}
