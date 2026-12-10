<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
require_once __DIR__.'/OfficeCalcWindowMaterialTakeoff.php';
require_once __DIR__.'/OfficeCalcMaterialPricePreview.php';
require_once __DIR__.'/OfficeCalcRoleLaborPricing.php';
require_once __DIR__.'/OfficeCalcLaborNorm.php';

/**
 * Read-only building-element cost preview. No catalog, project or calc writes.
 * Material source prices and role purchase rates are approved snapshots.
 * Labor surcharge is isolated from tail-cost calculations.
 */
final class OfficeCalcElementCostPreview
{
    public static function calculate(array $type, array $housingTypes, array $materialRecipe, array $approvedPrices, array $laborLines): array
    {
        $takeoff = OfficeCalcWindowMaterialTakeoff::preview($type, $housingTypes, $materialRecipe);
        $materials = OfficeCalcMaterialPricePreview::calculate($takeoff['lines'], $approvedPrices);
        $expected = (string) $takeoff['geometry']['items_total'];
        $resolvedLaborLines = [];
        foreach ($laborLines as $line) {
            if (!isset($line['quantity_source']) || $line['quantity_source'] !== 'approved_element_takeoff') {
                throw new DomainException('Arbeidsuren missen een gecontroleerde bouwdeelbron.');
            }
            if (!isset($line['element_quantity']) || !is_string($line['element_quantity'])
                || !extension_loaded('bcmath') || bccomp($line['element_quantity'], $expected, 4) !== 0) {
                throw new DomainException('Arbeidsuren horen bij een andere bouwdeelhoeveelheid.');
            }
            if (array_key_exists('hours_per_element', $line)) {
                if (!is_string($line['hours_per_element']) || array_key_exists('hours', $line)) {
                    throw new DomainException('Gebruik arbeidsnorm of vaste uren, niet beide.');
                }
                $norm = OfficeCalcLaborNorm::calculate($expected, 'norm', $line['hours_per_element'], (string)($line['purchase_hourly_rate'] ?? ''));
                $line['hours'] = $norm['hours'];
            }
            $resolvedLaborLines[] = $line;
        }
        $labor = OfficeCalcRoleLaborPricing::calculate($resolvedLaborLines);
        $purchase = $materials['purchase_cost_cents'] + $labor['purchase_cost_cents'];
        return [
            'building_element' => $takeoff['geometry'],
            'material_takeoff' => $takeoff['lines'],
            'material_prices' => $materials,
            'labor' => $labor,
            'direct_purchase_cost_cents' => $purchase,
            'labor_surcharge_cents' => $labor['surcharge_cents'],
            'before_tail_costs_cents' => $purchase + $labor['surcharge_cents'],
            'tail_costs_included' => false,
            'status' => 'preview_only',
        ];
    }
}
