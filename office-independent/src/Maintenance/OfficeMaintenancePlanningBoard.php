<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

/**
 * Interactive planning read model. All years and amounts originate in
 * OfficeMaintenanceYearMatrix / OfficeMaintenancePlan. No planning or database
 * mutation happens here; editing uses the existing revisioned Measures form.
 */
final class OfficeMaintenancePlanningBoard
{
    private static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function euro(?int $cents, int $rounding): string
    {
        if ($cents === null) return 'n.o.';
        return OfficeMaintenanceReport::money($cents, $rounding);
    }

    /**
     * Treat unknown codes as unclassified, not as verified NL-SfB.
     * This is only a display grouping based on the entered classification.
     */
    public static function majorCode(string $classification, string $elementCode): string
    {
        $classification = trim($classification);
        $source = $classification !== '' ? $classification : trim($elementCode);
        return preg_match('/^([0-9]{2})(?:[0-9.]|$)/D', $source, $match) === 1
            ? $match[1]
            : '';
    }

    public static function render(array $matrix, array $context): string
    {
        $years = $matrix['years'] ?? [];
        $groups = $matrix['groups'] ?? [];
        if ($years === [] || $groups === []) {
            return '<section class="mjop-panel mjop-board-panel"><h2>Meerjarenplanning</h2>'
                .'<p class="mjop-empty">Geen berekende planning beschikbaar. Controleer het gebouwscenario en de planperiode.</p></section>';
        }
        $dossier = $context['dossier'];
        $elements = array_column($dossier['elements'] ?? [], null, 'id');
        $measures = array_column($dossier['measures'] ?? [], null, 'id');
        $rounding = (int)($matrix['estimate_rounding_euros'] ?? 100);
        $canManage = ($context['can_manage'] ?? false) === true;
        $scenario = (string)($context['scenario_id'] ?? 'basis');
        $buildingId = (int)($context['building']['id'] ?? 0);
        $rowsByMajor = [];
        foreach ($groups as $group) {
            foreach ($group['rows'] ?? [] as $row) {
                $elementId = (string)($row['element_id'] ?? '');
                $element = $elements[$elementId] ?? [];
                $major = self::majorCode(
                    (string)($element['classification'] ?? ''),
                    (string)($row['element_code'] ?? '')
                );
                $rowsByMajor[$major][] = $row;
            }
        }
        uksort($rowsByMajor, static fn(string $a, string $b): int=>
            $a === '' ? 1 : ($b === '' ? -1 : strnatcmp($a, $b))
        );

        $totalRows = array_sum(array_map('count', $rowsByMajor));
        $yearCount = count($years);
        $columns = $yearCount + 7;
        $firstYear = $years[0];
        $lastYear = $years[$yearCount - 1];
        $vat = ($matrix['include_vat'] ?? false) ? 'incl. btw' : 'excl. btw';
        $scenarioName = (string)($matrix['groups'][0]['scenario_name'] ?? $scenario);

        $h = '<section class="mjop-panel mjop-board-panel" id="mjop-planning-board">';
        $h .= '<div class="mjop-board-heading"><div><h2>Meerjarenplanning per bouwdeel</h2>'
            .'<p class="mjop-muted">Scenario '.self::h($scenarioName).' · '.self::h($vat)
            .' · jaren '.(int)$firstYear.'–'.(int)$lastYear
            .' · bedragen per uitvoeringsjaar (afgerond op hele € '.(int)$rounding.')</p></div>'
            .'<div class="mjop-board-count" data-mjop-board-count role="status" aria-live="polite">'
            .$totalRows.' maatregelen in de geselecteerde planperiode</div></div>';

        $h .= '<div class="mjop-board-controls mjop-no-print" data-mjop-board-controls>'
            .'<label>Zoek bouwdeel of maatregel<input type="search" maxlength="100" '
            .'placeholder="Bijv. kozijnen, schilderwerk of 31" data-mjop-board-search></label>'
            .'<label>NL-SfB-hoofdcode<select data-mjop-board-major>'
            .'<option value="">Alle hoofdgroepen</option>';
        foreach (array_keys($rowsByMajor) as $major) {
            $filterMajor = $major === '' ? '__unclassified__' : (string)$major;
            $h .= '<option value="'.self::h($filterMajor).'">'
                .($major === '' ? 'Niet geclassificeerd' : 'Hoofdcode '.self::h($major))
                .'</option>';
        }
        $h .= '</select></label>'
            .'<a href="/office-test/onderhoud?'.self::h(http_build_query([
                'building_id'=>$buildingId, 'tab'=>'measures', 'scenario_id'=>$scenario
            ])).'">Maatregelen beheren</a></div>';

        $h .= '<div class="mjop-board-scroll" role="region" aria-label="MJOP-planning met horizontaal doorlopende jaren" tabindex="0">'
            .'<table class="mjop-board-table"><thead><tr>'
            .'<th scope="col" class="mjop-board-part">Bouwdeel / code</th>'
            .'<th scope="col" class="mjop-board-action">Onderhoudsmaatregel</th>'
            .'<th scope="col">Conditie</th><th scope="col">Start plan</th>'
            .'<th scope="col">Cyclus</th><th scope="col">Eenheidsraming</th>';
        foreach ($years as $year) {
            $h .= '<th scope="col" class="mjop-board-year" data-year="'.(int)$year.'">'.(int)$year.'</th>';
        }
        $h .= '<th scope="col" class="mjop-board-total">Totaal periode</th></tr></thead><tbody>';

        if ($totalRows === 0) {
            $h .= '<tr><td colspan="'.$columns.'" class="mjop-board-empty">'
                .'Nog geen maatregelen gepland. Voeg bouwdelen toe via Inspectie en werkzaamheden via Maatregelen.'
                .'</td></tr>';
        }
        foreach ($rowsByMajor as $major=>$items) {
            $filterMajor = $major === '' ? '__unclassified__' : (string)$major;
            $codeLabel = $major === '' ? 'Geen vastgestelde hoofdcode' : 'Hoofdcode '.self::h($major);
            $h .= '<tr class="mjop-board-group" data-mjop-board-head="'.self::h($filterMajor).'">'
                .'<th colspan="'.$columns.'" scope="rowgroup">'.$codeLabel
                .' <span>· '.count($items).' maatregelen</span></th></tr>';
            $subtotal = array_fill(0, $yearCount, 0);
            $subtotalAmount = 0;
            foreach ($items as $row) {
                $measureId = (string)$row['measure_id'];
                $measure = $measures[$measureId] ?? [];
                $firstExecution = null;
                foreach ($row['occurrence_counts'] as $i=>$occurrences) {
                    if ($occurrences > 0) { $firstExecution = $years[$i]; break; }
                }
                $code = trim((string)($row['element_code'] ?? ''));
                $name = trim((string)($row['element_name'] ?? ''));
                $description = (string)$row['description'];
                $score = $row['condition_score'] ?? null;
                $cycle = $row['cycle_years'] ?? null;
                $rateCents = is_int($measure['unit_cost_cents'] ?? null)
                    ? $measure['unit_cost_cents'] : null;
                $unit = (string)($row['unit'] ?? '');
                $quantity = $row['quantity'] ?? null;
                $keyword = trim($code.' '.$name.' '.$description.' '.$row['zone'].' '.$major);
                $h .= '<tr class="mjop-board-measure" data-mjop-board-row data-measure-id="'.self::h($measureId).'" data-mjop-board-major="'
                    .self::h($filterMajor).'" data-mjop-board-text="'.self::h(mb_strtolower($keyword)).'">';
                $h .= '<th scope="row" class="mjop-board-part"><span class="mjop-board-part-code">'
                    .self::h($code !== '' ? $code : 'Geen code').'</span><span>'
                    .self::h($name !== '' ? $name : 'Bouwdeel niet benoemd').'</span></th>';
                $h .= '<td class="mjop-board-action"><span>'.self::h($description).'</span>';
                if ($canManage) {
                    $link = '/office-test/onderhoud?'.http_build_query([
                        'building_id'=>$buildingId, 'tab'=>'measures',
                        'scenario_id'=>$scenario, 'edit'=>$measureId
                    ]).'#mjop-editor';
                    $h .= '<a href="'.self::h($link).'">Bewerken</a>';
                }
                $h .= '</td><td class="mjop-board-condition">'
                    .($score === null ? '<span title="Conditie niet vastgesteld">n.v.</span>' : (int)$score)
                    .'</td><td>'.($firstExecution === null ? '—' : (int)$firstExecution)
                    .'</td><td>'.(is_int($cycle) && $cycle > 0 ? $cycle.' jaar' : 'Eenmalig')
                    .'</td><td class="mjop-board-rate">'.self::h(self::euro($rateCents, 1))
                    .($unit !== '' ? '<small>/ '.self::h($unit).'</small>' : '')
                    .'</td>';
                foreach ($years as $i=>$year) {
                    $amount = $row['cells'][$i] ?? null;
                    $planned = (int)($row['occurrence_counts'][$i] ?? 0) > 0;
                    $state = $amount === null ? 'unknown' : ($planned ? 'scheduled' : 'empty');
                    $label = $amount === null ? 'n.o.' :
                        (!$planned && $amount === 0 ? '—' : self::euro((int)$amount, $rounding));
                    $h .= '<td class="mjop-board-cell mjop-board-'.$state.'" data-year="'.(int)$year
                        .'"'.($amount !== null ? ' data-cents="'.(int)$amount.'"':'').($planned ? ' title="Uitvoering gepland"': '')
                        .'>'.self::h($label).'</td>';
                    if ($amount !== null) $subtotal[$i] += $amount;
                }
                $amount = (int)($row['total_cents'] ?? 0);
                $subtotalAmount += $amount;
                $h .= '<td class="mjop-board-total">'.self::h(self::euro($amount,$rounding))
                    .'</td></tr>';
            }
            $h .= '<tr class="mjop-board-subtotal" data-mjop-board-subtotal="'.self::h($filterMajor).'">'
                .'<th colspan="6" scope="row">Subtotaal '.self::h($codeLabel).'</th>';
            foreach ($years as $i=>$year) {
                $covered = ($matrix['coverage_counts'][$i] ?? 0) > 0;
                $h .= '<td>'.self::h(self::euro($covered ? $subtotal[$i] : null,$rounding)).'</td>';
            }
            $h .= '<td class="mjop-board-total">'
                .self::h(self::euro($subtotalAmount,$rounding)).'</td></tr>';
        }
        $h .= '<tr class="mjop-board-grand"><th colspan="6" scope="row">'
            .'Jaartotaal · volledige selectie</th>';
        foreach ($years as $i=>$year) {
            $h .= '<td data-year="'.(int)$year.'">'
                .self::h(self::euro($matrix['totals'][$i] ?? null, $rounding))
                .'</td>';
        }
        $h .= '<td class="mjop-board-total">'
            .self::h(self::euro($matrix['total_cents'] ?? null, $rounding))
            .'</td></tr></tbody></table></div>';
        $h .= '<p class="mjop-board-footnote">Alle bedragen komen uit de bestaande, doorgerekende scenario-planning. '
            .'Zoeken en filteren verbergen alleen regels: jaartotalen blijven die van de volledige selectie. '
            .'De hoofdcode is afgeleid uit de ingevoerde classificatie; ontbrekende codering wordt niet aangevuld. '
            .'n.o. = niet onderzocht · n.v. = conditie niet vastgesteld · — = geen uitvoering. '
            .'Open ‘Bewerken’ om een maatregel via de bestaande revisiecontrole aan te passen.</p>'
            .'</section>';
        return $h;
    }
}
