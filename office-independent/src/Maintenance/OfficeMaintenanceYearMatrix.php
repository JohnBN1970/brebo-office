<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

/** Read model for continuous MJOP year lines. Uses existing execution occurrences, never replans. */
final class OfficeMaintenanceYearMatrix
{
    public static function forPlan(array $dossier, array $plan, array $building=[]): array
    {
        $years = self::planYears($plan, $dossier);
        $group = self::planGroup($dossier, $plan, $building, $years, false);
        $matrix = self::assemble($years, [$group], false, 'plan');
        $matrix['estimate_rounding_euros'] = (int)($plan['settings']['estimate_rounding_euros'] ?? $dossier['settings']['estimate_rounding_euros'] ?? 100);
        $matrix['include_vat'] = (bool)($plan['settings']['include_vat'] ?? $dossier['settings']['include_vat'] ?? false);
        $matrix['scope_labels'] = $plan['scope_labels'] ?? [];
        $matrix['scope'] = $plan['scope'] ?? [];
        $matrix['period'] = $plan['period'] ?? self::period($years, isset($plan['scope']['year']) || isset($plan['scope']['year_from']));
        if ($matrix['period']['filtered']) $matrix['notes'][] = 'Gekozen rapportperiode: '.$matrix['period']['label'].'. De jaarmatrix volgt de bestaande gebouwplanning; alleen de zichtbare jaren zijn geselecteerd.';
        if (isset($plan['scope']['member_id'])) $matrix['notes'][] = 'Bedragen zijn uitsluitend het gekozen kostenaandeel. Hoeveelheid en eenheid beschrijven de volledige fysieke maatregel; uitvoeringsjaren blijven die van het gebouwscenario.';
        if (($plan['excluded_occurrences'] ?? []) !== []) $matrix['notes'][] = 'Maatregelen buiten de geselecteerde planperiode zijn niet in deze jaarmatrix opgenomen; zie de afzonderlijke uitsluitingen en signalen.';
        if (($dossier['measures'] ?? []) === []) $matrix['notes'][] = 'Er zijn nog geen maatregelen geregistreerd. Een leeg kostenoverzicht bewijst niet dat onderhoud achterwege kan blijven.';
        return $matrix;
    }

    public static function forPortfolio(array $context): array
    {
        $window = self::windowYears($context);
        $candidates = [];
        foreach ($context['rows'] ?? [] as $row) {
            if ((int)($row['revision'] ?? 0) < 1 || !is_array($row['plan'] ?? null)) continue;
            foreach (self::planYears($row['plan'], $row['dossier'] ?? []) as $year) $candidates[$year] = true;
        }
        $years = $window ?? ($candidates === [] ? [] : range(min(array_keys($candidates)), max(array_keys($candidates))));
        $groups = [];
        foreach ($context['rows'] ?? [] as $row) {
            $building = is_array($row['building'] ?? null) ? $row['building'] : [];
            $dossier = is_array($row['dossier'] ?? null) ? $row['dossier'] : [];
            $settings = is_array($row['settings'] ?? null) ? $row['settings'] : ($dossier['settings'] ?? []);
            if ((int)($row['revision'] ?? 0) < 1 || !is_array($row['plan'] ?? null)) {
                $group = self::groupMetadata($building, $settings);
                $group['status'] = (int)($row['revision'] ?? 0) < 1 ? 'missing_dossier' : 'missing_scenario';
                $group['status_label'] = $group['status'] === 'missing_dossier' ? 'Onderhoudsdossier ontbreekt' : 'Gekozen scenario ontbreekt';
                $group['scenario_name'] = '';
                $group['revision'] = (int)($row['revision'] ?? 0);
                $group['include_vat'] = true;
                $group['original_include_vat'] = (bool)($settings['include_vat'] ?? false);
                $group['coverage'] = array_fill(0, count($years), false);
                $group['totals'] = array_fill(0, count($years), null);
                $group['total_cents'] = null;
                $groups[] = $group;
                continue;
            }
            $group = self::planGroup($dossier, $row['plan'], $building, $years, true);
            $group['revision'] = (int)$row['revision'];
            $groups[] = $group;
        }
        $matrix = self::assemble($years, $groups, true, 'including_vat');
        $matrix['estimate_rounding_euros'] = (int)($context['estimate_rounding_euros'] ?? 100);
        $matrix['include_vat'] = true;
        $matrix['period'] = self::period($years, $window !== null);
        $matrix['scope'] = $window === null ? [] : ['year_from'=>$years[0], 'year_to'=>$years[count($years)-1]];
        $matrix['notes'][] = 'Portefeuillebedragen zijn inclusief btw. De bestaande uitvoeringsjaren en kostenaandelen blijven behouden; gebouwscenario’s worden niet opnieuw berekend.';
        if ($window !== null) $matrix['notes'][] = 'Gekozen rapportperiode: '.$matrix['period']['label'].'. Jaren buiten een berekende gebouwperiode worden als niet onderzocht weergegeven.';
        if ($groups !== [] && in_array(false, $matrix['coverage_complete'], true)) $matrix['notes'][] = 'Portefeuilletotalen tellen uitsluitend bekende bedragen. De dekkingsrij vermeldt hoeveel geselecteerde gebouwen per jaar zijn meegenomen.';
        if ($years === []) $matrix['notes'][] = 'Er is geen berekende planperiode beschikbaar. Voor ontbrekende dossiers of scenario’s worden geen nulbedragen verondersteld.';
        return $matrix;
    }

    private static function planYears(array $plan, array $dossier): array
    {
        $known = [];
        foreach ($plan['years'] ?? [] as $row) $known[self::year($row['year'] ?? null)] = true;
        if ($known !== []) return range(min(array_keys($known)), max(array_keys($known)));
        if (isset($plan['scope']['year'])) return [self::year($plan['scope']['year'])];
        $window = self::windowYears($plan['scope'] ?? []);
        if ($window !== null) return $window;
        $settings = $plan['settings'] ?? $dossier['settings'] ?? [];
        if (!isset($settings['start_year'], $settings['horizon'])) return [];
        $start = self::year($settings['start_year']);
        $horizon = $settings['horizon'];
        if (!is_int($horizon) || $horizon < 1 || $horizon > 60) throw new \InvalidArgumentException('Ongeldige matrixperiode.');
        return range($start, $start + $horizon - 1);
    }

    /** An explicit portfolio window can extend beyond individual building periods. */
    private static function windowYears(array $context): ?array
    {
        $from = $context['year_from'] ?? null;
        $to = $context['year_to'] ?? null;
        if (($from === null || $from === '') && ($to === null || $to === '')) return null;
        if ($from === null || $from === '' || $to === null || $to === '') throw new \InvalidArgumentException('Vul zowel het beginjaar als het eindjaar van de rapportperiode in.');
        if (isset($context['year']) && $context['year'] !== '') throw new \InvalidArgumentException('Kies een enkel rapportjaar of een periode, niet beide.');
        foreach (['from','to'] as $name) {
            if (is_string($$name) && preg_match('/^[1-9][0-9]{3}$/D', $$name)) $$name = (int)$$name;
            $$name = self::year($$name);
        }
        if ($to < $from || $to - $from >= 60) throw new \InvalidArgumentException('De rapportperiode moet 1 tot en met 60 opeenvolgende jaren omvatten.');
        return range($from, $to);
    }

    private static function period(array $years, bool $filtered): array
    {
        $from = $years[0] ?? null;
        $to = $years === [] ? null : $years[count($years)-1];
        return ['from'=>$from, 'to'=>$to, 'years'=>count($years), 'filtered'=>$filtered,
            'label'=>$from === null ? 'Geen berekende periode' : ($from === $to ? (string)$from : $from.'–'.$to)];
    }

    private static function planGroup(array $dossier, array $plan, array $building, array $years, bool $includingVat): array
    {
        $settings = $plan['settings'] ?? $dossier['settings'] ?? [];
        $group = self::groupMetadata($building, $settings);
        $group['include_vat'] = $includingVat || (bool)($settings['include_vat'] ?? false);
        $group['original_include_vat'] = (bool)($settings['include_vat'] ?? false);
        $group['scenario_name'] = (string)($plan['scenario']['name'] ?? '');
        $planYears = array_fill_keys(self::planYears($plan, $dossier), true);
        $group['coverage'] = array_map(static fn(int $year): bool=>isset($planYears[$year]), $years);
        $emptyCells = array_map(static fn(bool $covered): ?int=>$covered ? 0 : null, $group['coverage']);
        $yearIndexes = array_flip($years);
        $measures = array_column($dossier['measures'] ?? [], null, 'id');
        $elements = array_column($dossier['elements'] ?? [], null, 'id');
        $keys = array_column($dossier['allocation_keys'] ?? [], null, 'id');
        $rows = [];
        foreach ($plan['occurrences'] ?? [] as $occurrence) {
            $year = self::year($occurrence['year'] ?? null);
            if (!isset($yearIndexes[$year]) || !isset($planYears[$year])) continue;
            $measureId = (string)($occurrence['measure_id'] ?? '');
            if ($measureId === '') throw new \InvalidArgumentException('Matrixregel mist een maatregelverwijzing.');
            $measure = $measures[$measureId] ?? [];
            $elementId = (string)($occurrence['element_id'] ?? $measure['element_id'] ?? '');
            $element = $elements[$elementId] ?? [];
            $keyId = $occurrence['allocation_key_id'] ?? $measure['allocation_key_id'] ?? null;
            if (!isset($rows[$measureId])) {
                $score = $element['condition_score'] ?? null;
                $confirmed = ($element['condition_verified'] ?? false) === true && is_int($score) && $score >= 1 && $score <= 6;
                $isShare = ($occurrence['cost_scope'] ?? '') === 'member_share' || isset($plan['scope']['member_id']);
                $rows[$measureId] = [
                    'id'=>'building-'.$group['building_id'].'-measure-'.$measureId,
                    'measure_id'=>$measureId, 'building_id'=>$group['building_id'],
                    'element_id'=>$elementId, 'element_code'=>(string)($element['code'] ?? $occurrence['element_code'] ?? ''),
                    'element_name'=>(string)($element['name'] ?? $occurrence['element_name'] ?? 'Bouwdeel niet benoemd'),
                    'zone'=>(string)($element['zone'] ?? $occurrence['zone'] ?? ''),
                    'condition_score'=>$confirmed ? $score : null,
                    'description'=>(string)($occurrence['description'] ?? $measure['description'] ?? 'Onderhoudsmaatregel'),
                    'quantity'=>$occurrence['quantity'] ?? $measure['quantity'] ?? null,
                    'unit'=>(string)($occurrence['unit'] ?? $measure['unit'] ?? ''),
                    'cycle_years'=>$measure['cycle_years'] ?? null,
                    'allocation_key_id'=>$keyId,
                    'allocation_key_name'=>(string)($occurrence['allocation_key_name'] ?? $keys[$keyId ?? '']['name'] ?? ($keyId === null ? 'Nog niet toegerekend' : 'Verdeelsleutel niet benoemd')),
                    'member_id'=>$isShare ? ($plan['scope']['member_id'] ?? null) : null,
                    'member_name'=>$isShare ? (string)($occurrence['allocation_member_name'] ?? $plan['scope_labels']['member_id'] ?? '') : null,
                    'is_share'=>$isShare, 'cells'=>$emptyCells, 'occurrence_counts'=>$emptyCells, 'total_cents'=>0,
                ];
            }
            $amount = $includingVat
                ? self::add(self::amount($occurrence['indexed_cents'] ?? null), self::amount($occurrence['vat_cents'] ?? null))
                : self::amount($occurrence['total_cents'] ?? null);
            $index = $yearIndexes[$year];
            $rows[$measureId]['cells'][$index] = self::add($rows[$measureId]['cells'][$index] ?? 0, $amount);
            $rows[$measureId]['occurrence_counts'][$index]++;
            $rows[$measureId]['total_cents'] = self::add($rows[$measureId]['total_cents'], $amount);
        }
        $group['rows'] = array_values($rows);
        usort($group['rows'], static function (array $a, array $b): int {
            return strnatcasecmp($a['element_code'], $b['element_code'])
                ?: strnatcasecmp($a['element_name'], $b['element_name'])
                ?: strcmp($a['element_id'], $b['element_id'])
                ?: strnatcasecmp($a['description'], $b['description'])
                ?: strcmp($a['measure_id'], $b['measure_id']);
        });
        $elementTotals = [];
        $group['totals'] = $emptyCells;
        $group['total_cents'] = in_array(true, $group['coverage'], true) ? 0 : null;
        foreach ($group['rows'] as $row) {
            $elementId = $row['element_id'];
            $elementTotals[$elementId] ??= ['element_id'=>$elementId,'element_code'=>$row['element_code'],
                'element_name'=>$row['element_name'],'zone'=>$row['zone'],'condition_score'=>$row['condition_score'],
                'cells'=>$emptyCells,'total_cents'=>0];
            foreach ($row['cells'] as $i=>$amount) {
                if ($amount === null) continue;
                $elementTotals[$elementId]['cells'][$i] = self::add($elementTotals[$elementId]['cells'][$i] ?? 0, $amount);
                $group['totals'][$i] = self::add($group['totals'][$i] ?? 0, $amount);
            }
            $elementTotals[$elementId]['total_cents'] = self::add($elementTotals[$elementId]['total_cents'], $row['total_cents']);
            $group['total_cents'] = self::add($group['total_cents'] ?? 0, $row['total_cents']);
        }
        $group['element_totals'] = array_values($elementTotals);
        return $group;
    }

    private static function groupMetadata(array $building, array $settings): array
    {
        $start = isset($settings['start_year']) ? self::year($settings['start_year']) : null;
        $horizon = is_int($settings['horizon'] ?? null) ? $settings['horizon'] : null;
        return [
            'building_id'=>(int)($building['id'] ?? 0),
            'title'=>(string)($building['building_name'] ?? $building['name'] ?? $settings['title'] ?? 'Onderhoudsplan'),
            'subtitle'=>trim(implode(' ', array_filter([(string)($building['street_address'] ?? ''), (string)($building['postal_code'] ?? ''), (string)($building['city'] ?? '')], static fn(string $v):bool=>$v!==''))),
            'status'=>'planned', 'status_label'=>'Berekende onderhoudsplanning', 'scenario_name'=>'',
            'revision'=>isset($building['revision']) ? (int)$building['revision'] : null,
            'period_start'=>$start, 'period_end'=>$start !== null && $horizon !== null ? $start + $horizon - 1 : null,
            'include_vat'=>(bool)($settings['include_vat'] ?? false), 'rows'=>[], 'element_totals'=>[],
            'totals'=>[], 'total_cents'=>null, 'coverage'=>[],
        ];
    }

    private static function assemble(array $years, array $groups, bool $portfolio, string $basis): array
    {
        $totals = array_fill(0, count($years), null);
        $coverage = array_fill(0, count($years), 0);
        foreach ($groups as $group) foreach ($group['coverage'] as $i=>$covered) {
            if (!$covered) continue;
            $coverage[$i]++;
            $totals[$i] = self::add($totals[$i] ?? 0, $group['totals'][$i] ?? 0);
        }
        $total = null;
        foreach ($totals as $amount) if ($amount !== null) $total = self::add($total ?? 0, $amount);
        $count = count($groups);
        $complete = array_map(static fn(int $n):bool=>$count > 0 && $n === $count, $coverage);
        $matrix = ['years'=>$years, 'groups'=>$groups, 'totals'=>$totals, 'total_cents'=>$total,
            'coverage_counts'=>$coverage, 'coverage_complete'=>$complete, 'building_count'=>$count,
            'is_portfolio'=>$portfolio, 'amount_basis'=>$basis, 'currency'=>'EUR', 'scope_labels'=>[],
            'notes'=>['0 betekent geen geplande uitgave in een bekende planperiode. Een onbekend jaar of ontbrekend dossier wordt als niet onderzocht weergegeven.']];
        $matrix['rows'] = self::flatten($matrix);
        return $matrix;
    }

    private static function flatten(array $matrix): array
    {
        $rows = [];
        foreach ($matrix['groups'] as $group) {
            $heading = self::emptyRow($matrix['years']);
            $heading['type'] = 'building_heading';
            $heading['id'] = 'building-'.$group['building_id'];
            $heading['building_id'] = $group['building_id'];
            $heading['description'] = $heading['label'] = $group['title'];
            $heading['status'] = $group['status'];
            $heading['status_label'] = $group['status_label'];
            $heading['subtitle'] = $group['subtitle'];
            $rows[] = $heading;
            $elements = array_column($group['element_totals'], null, 'element_id');
            foreach ($group['rows'] as $i=>$row) {
                $rows[] = ['type'=>'measure','label'=>$row['description'],...$row];
                $next = $group['rows'][$i + 1]['element_id'] ?? null;
                if ($next === $row['element_id']) continue;
                $element = $elements[$row['element_id']];
                $subtotal = array_replace(self::emptyRow($matrix['years']), $element);
                $subtotal['type'] = 'element_total';
                $subtotal['id'] = 'building-'.$group['building_id'].'-element-'.$element['element_id'];
                $subtotal['building_id'] = $group['building_id'];
                $subtotal['description'] = $subtotal['label'] = 'Subtotaal '.$element['element_code'].' '.$element['element_name'];
                $rows[] = $subtotal;
            }
            $subtotal = self::emptyRow($matrix['years']);
            $subtotal['type'] = 'building_total';
            $subtotal['id'] = 'building-'.$group['building_id'].'-total';
            $subtotal['building_id'] = $group['building_id'];
            $subtotal['description'] = $subtotal['label'] = 'Totaal '.$group['title'];
            $subtotal['cells'] = $group['totals'];
            $subtotal['total_cents'] = $group['total_cents'];
            $subtotal['status'] = $group['status'];
            $subtotal['status_label'] = $group['status_label'];
            $rows[] = $subtotal;
        }
        $grand = self::emptyRow($matrix['years']);
        $grand['type'] = 'grand_total';
        $grand['id'] = 'matrix-total';
        $grand['description'] = $grand['label'] = $matrix['is_portfolio'] ? 'Totaal portefeuille · bekende bedragen' : 'Totaal gekozen onderhoudsplanning';
        $grand['cells'] = $matrix['totals'];
        $grand['total_cents'] = $matrix['total_cents'];
        $rows[] = $grand;
        return $rows;
    }

    private static function emptyRow(array $years): array
    {
        return ['id'=>'','measure_id'=>null,'building_id'=>null,'element_id'=>null,'element_code'=>'','element_name'=>'',
            'zone'=>'','condition_score'=>null,'description'=>'','label'=>'','quantity'=>null,'unit'=>'','cycle_years'=>null,
            'allocation_key_id'=>null,'allocation_key_name'=>'','member_id'=>null,'member_name'=>null,'is_share'=>false,
            'cells'=>array_fill(0,count($years),null),'occurrence_counts'=>array_fill(0,count($years),null),'total_cents'=>null];
    }

    private static function year(mixed $value): int
    {
        if (!is_int($value) || $value < 1900 || $value > 2260) throw new \InvalidArgumentException('Ongeldig uitvoeringsjaar in jaarmatrix.');
        return $value;
    }

    private static function amount(mixed $value): int
    {
        if (!is_int($value) || $value < 0) throw new \InvalidArgumentException('Ongeldig centenbedrag in jaarmatrix.');
        return $value;
    }

    private static function add(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || $a > PHP_INT_MAX - $b) throw new \InvalidArgumentException('Jaarmatrix overschrijdt het rekenbereik.');
        return $a + $b;
    }
}
