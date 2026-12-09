<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/** Read-only physical quantities. Never sums money or changes calculation lines. */
final class OfficeCalcQuantityControl
{
    public static function quantity(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) throw new DomainException('Gebruik een exacte hoeveelheid.');
        $value = str_replace(',', '.', trim((string)$value));
        if (!preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,4})?$/D', $value))
            throw new DomainException('Ongeldige hoeveelheid voor hoeveelhedencontrole.');
        return bcadd($value, '0', 4);
    }

    public static function unit(mixed $unit): string
    {
        if (!is_string($unit) || trim($unit) === '' || mb_strlen($unit) > 30 || preg_match('/[\x00-\x1f\x7f]/u', $unit))
            throw new DomainException('Ongeldige eenheid voor hoeveelhedencontrole.');
        $unit = mb_strtolower(trim($unit));
        return match ($unit) {
            'stuk', 'stuks', 'pcs' => 'st',
            'm²' => 'm2', 'm³' => 'm3',
            default => $unit,
        };
    }

    /** One identity per building/block, housing type, mark and physical unit. */
    public static function key(array $row): string
    {
        $building = filter_var($row['building_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $type = ($row['housing_type_id'] ?? null) === null ? null
            : filter_var($row['housing_type_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $mark = $row['mark'] ?? null;
        if (!is_int($building) || $type === false || !is_string($mark) || trim($mark) === ''
            || mb_strlen($mark) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $mark))
            throw new DomainException('Ongeldige gebouw-, woningtype- of merkidentiteit.');
        return hash('sha256', json_encode([$building, $type, trim($mark), self::unit($row['unit'] ?? null)], JSON_THROW_ON_ERROR));
    }

    /**
     * Rows: building_id, housing_type_id|null, mark, unit, quantity, source_ref.
     * Repeated marks are positions, but the same source_ref may never count twice.
     * Missing sides remain null; an absent measurement is not a measured zero.
     */
    public static function compare(array $requested, array $measured): array
    {
        $left = self::aggregate($requested);
        $right = self::aggregate($measured);
        $keys = array_unique(array_merge(array_keys($left), array_keys($right)));
        $rows = [];
        $counts = ['equal' => 0, 'different' => 0, 'missing_request' => 0, 'missing_measurement' => 0];
        $totals = [];
        foreach ($keys as $key) {
            $a = $left[$key] ?? null;
            $b = $right[$key] ?? null;
            $row = $a ?? $b;
            unset($row['quantity'], $row['source_refs']);
            $row['key'] = $key;
            $row['requested'] = $a['quantity'] ?? null;
            $row['measured'] = $b['quantity'] ?? null;
            $row['difference'] = $a !== null && $b !== null ? bcsub($b['quantity'], $a['quantity'], 4) : null;
            $row['status'] = $a === null ? 'missing_request' : ($b === null ? 'missing_measurement'
                : (bccomp($row['difference'], '0', 4) === 0 ? 'equal' : 'different'));
            $row['request_refs'] = $a['source_refs'] ?? [];
            $row['measurement_refs'] = $b['source_refs'] ?? [];
            $counts[$row['status']]++;
            $rows[] = $row;
            $unit = $row['unit'];
            $totals[$unit] ??= ['unit' => $unit, 'requested' => null, 'measured' => null, 'difference' => null, 'complete' => true];
            foreach (['requested', 'measured'] as $side) if ($row[$side] !== null)
                $totals[$unit][$side] = bcadd($totals[$unit][$side] ?? '0', $row[$side], 4);
            if ($a === null || $b === null) $totals[$unit]['complete'] = false;
        }
        usort($rows, static fn(array $a, array $b): int => [$a['building_id'], $a['housing_type_id'] ?? 0, $a['mark'], $a['unit']]
            <=> [$b['building_id'], $b['housing_type_id'] ?? 0, $b['mark'], $b['unit']]);
        ksort($totals);
        foreach ($totals as &$total) if ($total['complete']) $total['difference'] = bcsub($total['measured'], $total['requested'], 4);
        unset($total);
        return ['rows' => $rows, 'totals' => array_values($totals), 'counts' => $counts,
            'complete' => $rows !== [] && $counts['missing_request'] === 0 && $counts['missing_measurement'] === 0,
            'equal' => $rows !== [] && $counts['equal'] === count($rows)];
    }

    /** Create request rows only for current authorized source identities. No persistence. */
    public static function submissionRows(array $sourceRows, array $values, string $reference = 'Handmatige aanvraagcontrole'): array
    {
        if (mb_strlen($reference) > 255 || trim($reference) === '') throw new DomainException('Geef de aanvraagbron een naam.');
        $scopes = self::aggregate($sourceRows);
        if (count($values) > count($scopes)) throw new DomainException('Onbekende aanvraagregels.');
        $rows = [];
        foreach ($values as $key => $value) {
            if (!is_string($key) || !isset($scopes[$key])) throw new DomainException('Aanvraagregel hoort niet bij deze calculatiescope.');
            if ($value === '') continue;
            $row = $scopes[$key];
            unset($row['source_refs']);
            $row['quantity'] = self::quantity($value);
            $row['source_ref'] = 'request:'.$key;
            $row['source_label'] = trim($reference);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * A source can feed several work recipes. Count the physical source once.
     * Inconsistent overrides or stale scope identity are reported as conflicts.
     * Ordinary cost rows cannot serve as physical quantities (hours != frames).
     */
    public static function recipeCoverage(array $sourceRows, array $recipeGroups): array
    {
        $sources = [];
        foreach ($sourceRows as $row) if (isset($row['element_id'])) {
            $id = (int)$row['element_id'];
            if ($id < 1 || isset($sources[$id])) throw new DomainException('Dubbele bouwdeelbron.');
            $sources[$id] = $row;
        }
        $measurements = [];
        $issues = [];
        $conflicts = [];
        $instances = [];
        $basisKinds = [];
        $dwellingQuantities = [];
        foreach ($recipeGroups as $group) {
            $instance = (string)($group['instance_id'] ?? '');
            if ($instance === '' || isset($instances[$instance])) throw new DomainException('Dubbel of ongeldig recept in hoeveelhedencontrole.');
            $instances[$instance] = true;
            $source = $group['source'] ?? [];
            $id = (int)($source['id'] ?? 0);
            if (!isset($sources[$id])) {
                $issues[] = ['kind' => 'unlinked_source', 'instance_id' => $instance, 'element_id' => $id,
                    'message' => 'Receptbron hoort niet meer bij de gekoppelde gebouwscope.'];
                continue;
            }
            $row = $sources[$id];
            $key = self::key($row);
            if ((int)($source['building_id'] ?? 0) !== $row['building_id']
                || (($source['housing_type_id'] ?? null) === null ? null : (int)$source['housing_type_id']) !== $row['housing_type_id']
                || self::unit($source['unit'] ?? null) !== self::unit($row['unit'])) {
                $conflicts[$key] = 'Receptbron en huidige gebouwscope of eenheid verschillen.';
                continue;
            }
            $quantity = self::quantity($group['quantity'] ?? null);
            $application = $group['dwelling_application'] ?? ($group['input']['dwelling_application'] ?? null);
            $kind = is_array($application) ? 'dwellings' : 'scope_total';
            if (isset($basisKinds[$id]) && $basisKinds[$id] !== $kind)
                $conflicts[$key] = 'Concrete woningselecties en losse scope-totalen kunnen niet zonder expliciete aansluiting bij elkaar worden opgeteld.';
            $basisKinds[$id] = $kind;
            if ($kind === 'dwellings') {
                $base = self::quantity($application['quantity_per_dwelling'] ?? null);
                foreach (($application['objects'] ?? []) as $dwelling) {
                    $dwellingId = $dwelling['dwelling_id'] ?? null;
                    if (!is_int($dwellingId) || $dwellingId < 1) throw new DomainException('Ongeldige native woningbron in hoeveelhedencontrole.');
                    $value = self::quantity($dwelling['quantity'] ?? $base);
                    if (isset($dwellingQuantities[$id][$dwellingId]) && $dwellingQuantities[$id][$dwellingId] !== $value)
                        $conflicts[$key] = 'Recepten gebruiken verschillende fysieke hoeveelheden voor dezelfde concrete woning en hetzelfde bouwdeel.';
                    $dwellingQuantities[$id][$dwellingId] = $value;
                }
                $quantity = '0.0000';
                foreach (($dwellingQuantities[$id] ?? []) as $value) $quantity = bcadd($quantity, $value, 4);
            } elseif (isset($measurements[$id]) && $measurements[$id]['quantity'] !== $quantity) {
                $conflicts[$key] = 'Meerdere recepten gebruiken verschillende hoeveelheden voor hetzelfde bouwdeel.';
            }
            $row['quantity'] = $quantity;
            $row['source_ref'] = 'recipe-source:'.$id;
            $measurements[$id] = $row;
            if ((int)($source['revision'] ?? 0) !== (int)($row['revision'] ?? 0))
                $issues[] = ['kind' => 'stale_source', 'instance_id' => $instance, 'element_id' => $id,
                    'message' => 'Bouwdeelrevisie is gewijzigd sinds dit recept is opgeslagen.'];
        }
        $result = self::compare(array_values($sources), array_values($measurements));
        foreach ($result['rows'] as &$row) if (isset($conflicts[$row['key']])) {
            $result['counts'][$row['status']]--;
            $result['counts']['conflicting_recipes'] = ($result['counts']['conflicting_recipes'] ?? 0) + 1;
            $row['status'] = 'conflicting_recipes';
            $row['measured'] = null;
            $row['difference'] = null;
            $row['issue'] = $conflicts[$row['key']];
        }
        unset($row);
        if ($conflicts !== []) {
            // Partial sums would conceal an unresolved physical quantity.
            foreach ($result['totals'] as &$total) {
                $total['measured'] = null;
                $total['difference'] = null;
                $total['complete'] = false;
            }
            unset($total);
        }
        $result['issues'] = $issues;
        $result['complete'] = $result['complete'] && $conflicts === [] && $issues === [];
        $result['equal'] = $result['equal'] && $conflicts === [] && $issues === [];
        return $result;
    }

    private static function aggregate(array $rows): array
    {
        if (!extension_loaded('bcmath')) throw new DomainException('BCMath vereist.');
        if (count($rows) > 10000) throw new DomainException('Te veel hoeveelhedenregels.');
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) throw new DomainException('Ongeldige hoeveelhedenregel.');
            $key = self::key($row);
            $reference = $row['source_ref'] ?? null;
            if (!is_string($reference) || $reference === '' || mb_strlen($reference) > 255 || isset($seen[$reference]))
                throw new DomainException('Een hoeveelhedenbron mag maar één keer meetellen.');
            $seen[$reference] = true;
            $quantity = self::quantity($row['quantity'] ?? null);
            if (!isset($result[$key])) $result[$key] = [
                'building_id' => (int)$row['building_id'], 'building_name' => (string)($row['building_name'] ?? ''),
                'housing_type_id' => ($row['housing_type_id'] ?? null) === null ? null : (int)$row['housing_type_id'],
                'housing_type_name' => (string)($row['housing_type_name'] ?? ''), 'mark' => trim($row['mark']),
                'unit' => self::unit($row['unit']), 'quantity' => '0.0000', 'source_refs' => [],
            ];
            $result[$key]['quantity'] = bcadd($result[$key]['quantity'], $quantity, 4);
            $result[$key]['source_refs'][] = $reference;
        }
        return $result;
    }
}
