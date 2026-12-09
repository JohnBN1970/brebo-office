<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

require_once __DIR__.'/OfficeCalcWindowMaterialTakeoff.php';
require_once __DIR__.'/OfficeCalcMaterialPricePreview.php';
require_once __DIR__.'/OfficeCalcRoleLaborPricing.php';
require_once __DIR__.'/OfficeCalcDwellingApplication.php';

/** Exact recipe projection over an existing building element. It never writes building data. */
final class OfficeCalcBuildingRecipe
{
    public const METADATA_KEY = '_office_recipe_v1';
    public const TYPES = ['labor','material','equipment','subcontract','other'];

    public static function number(mixed $value, string $label, bool $positive = false): string
    {
        if (!is_string($value) && !is_int($value)) throw new DomainException('Ongeldige '.$label.'.');
        $value = str_replace(',', '.', trim((string)$value));
        if (!preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,4})?$/D', $value)
            || ($positive && bccomp($value, '0', 4) <= 0)) throw new DomainException('Ongeldige '.$label.'.');
        return bcadd($value, '0', 4);
    }

    /** $prices contains only server-resolved or already persisted catalogue snapshots. */
    public static function calculate(array $input, array $source, array $prices = [], array $previousInput = []): array
    {
        if (!extension_loaded('bcmath')) throw new DomainException('BCMath vereist.');
        $instance = $input['recipe_instance_id'] ?? '';
        $name = trim((string)($input['recipe_name'] ?? ''));
        if (!is_string($instance) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $instance)
            || $name === '' || mb_strlen($name) > 160) throw new DomainException('Geef het recept een geldige naam.');
        $sourceQuantity = self::number((string)($source['quantity'] ?? ''), 'bouwdeelhoeveelheid', true);
        $override = trim((string)($input['recipe_quantity'] ?? ''));
        $application = null;
        if (array_key_exists('dwelling_application', $input) && $input['dwelling_application'] !== null) {
            if (!is_array($input['dwelling_application'])) throw new DomainException('Ongeldige woningtoepassing.');
            $application = OfficeCalcDwellingApplication::prepare($input['dwelling_application'], $source, $input);
        }
        $quantity = $application !== null ? $application['quantity']
            : ($override === '' ? $sourceQuantity : self::number($override, 'recepthoeveelheid', true));
        if (bccomp($quantity, '1000000', 4) >= 0) throw new DomainException('Recepthoeveelheid buiten bereik.');
        $unit = trim((string)($source['unit'] ?? ''));
        if ($unit === '' || mb_strlen($unit) > 32) throw new DomainException('Bouwdeeleenheid ontbreekt.');
        $width = trim((string)($input['width_m'] ?? ''));
        $height = trim((string)($input['height_m'] ?? ''));
        if (($width === '') !== ($height === '')) throw new DomainException('Vul zowel breedte als hoogte in.');
        $geometry = null;
        $basisValues = ['source' => $quantity];
        if (in_array(mb_strtolower($unit), ['st','stuk','stuks','pcs'], true)) $basisValues['item'] = $quantity;
        if ($width !== '') {
            if (!isset($basisValues['item']) || bccomp($quantity, bcadd($quantity, '0', 0), 4) !== 0)
                throw new DomainException('Maatvoering vereist een geheel aantal bouwdelen in stuks.');
            $width = self::number($width, 'breedte', true);
            $height = self::number($height, 'hoogte', true);
            $geometry = OfficeCalcWindowMaterialTakeoff::preview(
                ['code' => 'recept', 'discipline' => 'kozijnen', 'width_m' => $width, 'height_m' => $height],
                [['housing_type_id' => max(1, (int)($source['housing_type_id'] ?? 0)),
                    'homes' => max(1, (int)$quantity), 'items_per_home' => bccomp($quantity,'0',4)===0 ? 0 : 1]],
                []
            )['geometry'];
            $basisValues['perimeter_m'] = $geometry['perimeter_total_m'];
            $basisValues['area_m2'] = $geometry['area_total_m2'];
        }
        $inputLines = $input['lines'] ?? null;
        if (!is_array($inputLines) || $inputLines === [] || count($inputLines) > 40)
            throw new DomainException('Een recept bevat 1 tot 40 regels.');
        $oldLines = [];
        foreach (($previousInput['lines'] ?? []) as $old) if (is_array($old) && isset($old['key'])) $oldLines[$old['key']] = $old;
        // Resolve only the dependency graph here. Every line still goes through
        // the existing exact quantity, packaging and price calculation below.
        // Display order is independent from calculation order.
        [$inputLines, $displayOrder, $dependencyOrder] = self::dependencyOrder($inputLines, $oldLines);
        $normalized = [];
        $calculated = [];
        $seen = [];
        $totals = array_fill_keys(self::TYPES, '0.00000000');
        $hours = '0.0000';
        foreach ($inputLines as $raw) {
            if (!is_array($raw)) throw new DomainException('Ongeldige receptregel.');
            $key = $raw['key'] ?? '';
            $description = trim((string)($raw['description'] ?? ''));
            $type = $raw['cost_type'] ?? '';
            $basis = $raw['basis'] ?? 'source';
            $lineUnit = trim((string)($raw['unit'] ?? ''));
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $key) || strlen('rcp-'.$instance.'-'.$key) > 60 || isset($seen[$key])
                || !in_array($type, self::TYPES, true) || !is_string($basis) || ($basis !== 'line' && !isset($basisValues[$basis]))
                || $description === '' || mb_strlen($description) > 500 || $lineUnit === '' || mb_strlen($lineUnit) > 32)
                throw new DomainException('Controleer regelcode, omschrijving, eenheid en meetbasis.');
            $seen[$key] = true;
            $factor = self::number($raw['factor'] ?? '', 'factor of arbeidsnorm');
            $loss = self::number(($raw['loss_pct'] ?? '') === '' ? '0' : $raw['loss_pct'], 'verliespercentage');
            $package = self::number(($raw['package_size'] ?? '') === '' ? '0' : $raw['package_size'], 'verpakkingsgrootte');
            $priceBasis = $raw['price_basis'] ?? 'consumption_unit';
            if (bccomp($loss, '1000', 4) > 0 || !in_array($priceBasis, ['consumption_unit','package'], true)
                || ($type !== 'material' && (bccomp($loss, '0', 4) !== 0 || bccomp($package, '0', 4) !== 0 || $priceBasis !== 'consumption_unit')))
                throw new DomainException('Verlies en verpakking horen uitsluitend bij materiaalregels.');
            if ($type === 'labor' && $lineUnit !== 'uur') throw new DomainException('Arbeidsregels gebruiken de eenheid uur.');
            $sourcePrice = $prices[$key] ?? null;
            if ($sourcePrice !== null && ($type !== 'material' || $priceBasis !== 'consumption_unit' || ($sourcePrice['unit'] ?? '') !== $lineUnit))
                throw new DomainException('Catalogusprijs en recepteenheid komen niet overeen.');
            $cost = self::number($sourcePrice['unit_price'] ?? ($raw['unit_cost'] ?? ''), 'eenheidsprijs');
            $components = array_fill_keys(self::TYPES, '0.0000');
            $componentOverride = $raw['cost_components'] ?? ($oldLines[$key]['cost_components'] ?? null);
            if ($componentOverride !== null) {
                if (!is_array($componentOverride) || array_keys($componentOverride) !== self::TYPES)
                    throw new DomainException('Alle vijf kostencomponenten zijn verplicht bij een receptafwijking.');
                foreach ($componentOverride as $kind => $value) $components[$kind] = self::number($value, 'kostencomponent');
            }
            $components[$type] = $cost;
            $manualRaw = array_key_exists('manual_quantity', $raw) ? $raw['manual_quantity'] : ($oldLines[$key]['manual_quantity'] ?? '');
            $manual = trim((string)$manualRaw) === '' ? null : self::number($manualRaw, 'handmatige hoeveelheid');
            if ($application !== null && $manual !== null)
                throw new DomainException('Gebruik voor een woninggestuurd recept de netto regelafwijking per woning; wis de losse handmatige regelhoeveelheid.');
            $parentKey = $raw['parent_line_key'];
            // The linked-recipe contract follows required consumption after a
            // parent's explicit override/loss, never rounded purchase packs.
            $sourceValue = $basis === 'line' ? $calculated[$parentKey]['required_quantity'] : $basisValues[$basis];
            $base = bcmul($sourceValue, $factor, 4);
            if ($application !== null) $base = OfficeCalcDwellingApplication::lineBase($application, $key, $basis, $parentKey, $factor);
            $required = $manual ?? bcmul($base, bcadd('1', bcdiv($loss, '100', 8), 8), 4);
            $purchase = $required;
            $packs = null;
            if ($type === 'material' && bccomp($package, '0', 4) > 0) {
                $packs = (int)bcdiv($required, $package, 0);
                if (bccomp(bcmul((string)$packs, $package, 4), $required, 4) < 0) $packs++;
                $purchase = bcmul((string)$packs, $package, 4);
            }
            if ($priceBasis === 'package' && $packs === null) throw new DomainException('Verpakkingsprijs vereist een verpakkingsgrootte.');
            $canonicalQuantity = $priceBasis === 'package' ? bcadd((string)$packs, '0', 4) : $purchase;
            if (bccomp($canonicalQuantity, '1000000', 4) >= 0) throw new DomainException('Berekende regelhoeveelheid buiten bereik.');
            if ($application !== null) OfficeCalcDwellingApplication::allocateRequired($application, $key, $required);
            $amount = '0.00000000';
            foreach ($components as $componentCost) $amount = bcadd($amount, bcmul($canonicalQuantity, $componentCost, 8), 8);
            $cents = (int)bcadd(bcmul($canonicalQuantity, bcmul($cost, '100', 4), 8), '0.5', 0);
            if ($type === 'material') {
                $priced = OfficeCalcMaterialPricePreview::calculate(
                    [['code' => $key, 'purchase_quantity' => $purchase, 'package_count' => $packs, 'package_size' => $package]],
                    [$key => ['approved' => true, 'basis' => $priceBasis, 'currency' => 'EUR', 'unit_price' => $cost, 'source_reference' => $sourcePrice['source_reference'] ?? ('recipe:'.$instance.':'.$key)]]
                );
                $cents = $priced['purchase_cost_cents'];
            } elseif ($type === 'labor') {
                $priced = OfficeCalcRoleLaborPricing::calculate([['role_code' => 'RECIPE', 'hours' => $canonicalQuantity, 'purchase_hourly_rate' => $cost]]);
                $cents = $priced['purchase_cost_cents'];
                $hours = bcadd($hours, $canonicalQuantity, 4);
            }
            $normSource = trim((string)($raw['norm_source'] ?? ''));
            $rateCode = trim((string)($raw['rate_code'] ?? ''));
            if (mb_strlen($normSource) > 255 || ($rateCode !== '' && !preg_match('/^[A-Z][A-Z0-9_-]{0,15}$/D', $rateCode)))
                throw new DomainException('Ongeldige normbron of tariefcode.');
            $normalized[$key] = [
                'key' => $key, 'description' => $description, 'cost_type' => $type, 'unit' => $lineUnit,
                'basis' => $basis, 'parent_line_key' => $parentKey, 'factor' => $factor, 'unit_cost' => $cost, 'loss_pct' => $loss,
                'package_size' => $package, 'price_basis' => $priceBasis, 'manual_quantity' => $manual ?? '',
                'norm_source' => $normSource, 'rate_code' => $rateCode,
                'cost_components' => $componentOverride === null ? null : $components,
                'supplier_article_id' => (string)($raw['supplier_article_id'] ?? ''), 'price_id' => (string)($raw['price_id'] ?? ''),
            ];
            $calculated[$key] = [
                'key' => $key, 'description' => $description, 'cost_type' => $type, 'unit' => $lineUnit,
                'basis' => $basis, 'parent_line_key' => $parentKey, 'source_quantity' => $sourceValue,
                'factor' => $factor, 'manual_quantity' => $manual,
                'base_quantity' => $base, 'required_quantity' => $required, 'purchase_quantity' => $purchase,
                'package_size' => $package, 'package_count' => $packs,
                'canonical_quantity' => $canonicalQuantity, 'canonical_unit' => $priceBasis === 'package' ? 'verpakking' : $lineUnit,
                'unit_cost' => $cost, 'cost_components' => $components, 'cost_total' => $amount,
                'cost_cents' => $componentOverride === null ? $cents : (int)bcadd(bcmul($amount, '100', 4), '0.5', 0),
                'hours' => $type === 'labor' ? $canonicalQuantity : '0.0000',
                'price_source' => $sourcePrice,
            ];
            foreach ($components as $kind => $componentCost) $totals[$kind] = bcadd($totals[$kind], bcmul($canonicalQuantity, $componentCost, 8), 8);
        }
        $total = '0.00000000';
        foreach ($totals as $amount) $total = bcadd($total, $amount, 8);
        $normalized = array_map(static fn(string $key): array => $normalized[$key], $displayOrder);
        $calculated = array_map(static fn(string $key): array => $calculated[$key], $displayOrder);
        $normalizedInput = ['recipe_instance_id' => $instance, 'recipe_name' => $name, 'recipe_quantity' => $override === '' ? '' : $quantity,
            'width_m' => $width, 'height_m' => $height, 'lines' => $normalized];
        if ($application !== null) $normalizedInput['dwelling_application'] = $application['snapshot'];
        return [
            'instance_id' => $instance, 'name' => $name, 'source' => $source,
            'source_quantity' => $sourceQuantity, 'quantity' => $quantity,
            'quantity_override' => $override === '' ? null : $quantity, 'geometry' => $geometry,
            'input' => $normalizedInput,
            'dwelling_application' => $application['snapshot'] ?? null,
            'dwelling_breakdown' => $application === null ? null : ['base_quantities'=>$application['line_bases'],'required_quantities'=>$application['line_required']],
            'lines' => $calculated, 'dependency_order' => $dependencyOrder,
            'cost_components' => $totals, 'direct_cost' => $total, 'labor_hours' => $hours,
        ];
    }

    /**
     * A line basis requires one explicit parent_line_key. Null/empty selects
     * a direct building basis. A stored parent survives omitted editor fields;
     * choosing a building basis explicitly resets the dependency.
     *
     * @return array{0:array,1:list<string>,2:list<string>}
     */
    private static function dependencyOrder(array $lines, array $previous): array
    {
        $byKey = [];
        $display = [];
        foreach ($lines as $line) {
            if (!is_array($line)) throw new DomainException('Ongeldige receptregel.');
            $key = $line['key'] ?? null;
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $key) || isset($byKey[$key])) {
                throw new DomainException('Ongeldige of dubbele receptregelcode.');
            }
            $basis = $line['basis'] ?? ($previous[$key]['basis'] ?? 'source');
            $parent = array_key_exists('parent_line_key', $line) ? $line['parent_line_key']
                : ($basis === 'line' ? ($previous[$key]['parent_line_key'] ?? null) : null);
            if ($parent === '') $parent = null;
            if ($parent !== null && (!is_string($parent) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $parent))) {
                throw new DomainException('Kies een geldige bronregel voor de receptafhankelijkheid.');
            }
            if (($basis === 'line') !== ($parent !== null)) {
                throw new DomainException('Kies bij meetbasis Receptregel precies één bronregel; gebruik anders een directe meetbasis.');
            }
            if ($parent === $key) throw new DomainException('Een receptregel kan niet van zichzelf afhangen.');
            $line['basis'] = $basis;
            $line['parent_line_key'] = $parent;
            $byKey[$key] = $line;
            $display[] = $key;
        }
        foreach ($byKey as $line) {
            if ($line['parent_line_key'] !== null && !isset($byKey[$line['parent_line_key']])) {
                throw new DomainException('De bronregel '.$line['parent_line_key'].' ontbreekt in dit recept.');
            }
        }
        $state = [];
        $order = [];
        $visit = static function(string $key) use (&$visit, &$state, &$order, $byKey): void {
            if (($state[$key] ?? 0) === 2) return;
            if (($state[$key] ?? 0) === 1) throw new DomainException('Het recept bevat een kringverwijzing bij regel '.$key.'.');
            $state[$key] = 1;
            $parent = $byKey[$key]['parent_line_key'];
            if ($parent !== null) $visit($parent);
            $state[$key] = 2;
            $order[] = $key;
        };
        foreach ($display as $key) $visit($key);
        return [array_map(static fn(string $key): array => $byKey[$key], $order), $display, $order];
    }
}
