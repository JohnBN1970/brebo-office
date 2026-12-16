<?php
declare(strict_types=1);

namespace Brebo\Office\Building;

/**
 * Read-only technical glass proposal overlay for the existing building recipes.
 * No AI inference, technical certification, pricing or approval is performed.
 */
final class OfficeGlassAgentProposal
{
    public static function enrich(array $recipeProposal, array $glassPositions): array
    {
        $positions = [];
        foreach ($glassPositions as $position) {
            if (!is_array($position) || !isset($position['building_part_id'])) {
                continue;
            }
            $positions[(string) $position['building_part_id']] = $position;
        }

        foreach ($recipeProposal['lines'] ?? [] as $index => $line) {
            if (!in_array($line['recipe_code'] ?? '', ['glass_supply', 'glass_install'], true)) {
                continue;
            }
            $partId = (string) ($line['building_part_id'] ?? '');
            $position = $positions[$partId] ?? [];
            $questions = [];
            $height = self::verified($position, 'building_height_m', $questions, 'Gebouwhoogte');
            $installationHeight = self::verified($position, 'installation_height_m', $questions, 'Plaatsingshoogte');
            $fire = self::verified($position, 'fire_separation_requirement', $questions, 'Brandwerende scheiding');
            $wind = self::verified($position, 'wind_assessment', $questions, 'Windbelasting');
            $glass = self::verified($position, 'glass_product_ref', $questions, 'Glastype en productprestatie');
            $ventilation = self::verified($position, 'ventilation_assessment', $questions, 'Ventilatiebehoefte');
            $roster = self::verified($position, 'ventilation_grille_ref', $questions, 'Roostertype');
            $dimensions = self::verified($position, 'verified_dimensions', $questions, 'Glasmaatvoering');
            if ($fire !== null && ($fire['value']['required'] ?? false) === true
                && empty($position['certified_fire_assembly']['verified'])) {
                $questions[] = 'Brandwerende complete glas-/kozijnconstructie moet worden aangetoond';
            }
            if ($ventilation !== null && ($ventilation['value']['grille_required'] ?? null) === false) {
                $questions = array_values(array_filter($questions, static fn (string $q): bool => $q !== 'Roostertype: bron en verificatie ontbreken'));
            }
            $recipeProposal['lines'][$index]['glass_agent_proposal'] = [
                'building_height' => $height,
                'installation_height' => $installationHeight,
                'fire_separation' => $fire,
                'wind_assessment' => $wind,
                'glass_product' => $glass,
                'ventilation_assessment' => $ventilation,
                'ventilation_grille' => $roster,
                'dimensions' => $dimensions,
                'questions' => $questions,
                'technical_status' => 'requires_expert_review',
                'requires_calculator_approval' => true,
            ];
            $recipeProposal['lines'][$index]['status'] = 'requires_review';
            foreach ($questions as $question) {
                $recipeProposal['questions'][] = 'Glaspositie '.$partId.': '.$question;
            }
        }
        $recipeProposal['questions'] = array_values(array_unique($recipeProposal['questions'] ?? []));
        $recipeProposal['requires_calculator_approval'] = true;
        return $recipeProposal;
    }

    private static function verified(array $position, string $field, array &$questions, string $label): ?array
    {
        $item = $position[$field] ?? null;
        if (!is_array($item) || ($item['verified'] ?? false) !== true
            || !isset($item['source_ref']) || !is_string($item['source_ref'])
            || trim($item['source_ref']) === '' || !array_key_exists('value', $item)
            || $item['value'] === null || $item['value'] === '') {
            $questions[] = $label.': bron en verificatie ontbreken';
            return null;
        }
        return $item;
    }
}
