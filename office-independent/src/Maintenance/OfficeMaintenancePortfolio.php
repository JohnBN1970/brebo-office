<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

require_once __DIR__ . '/OfficeMaintenanceRepository.php';
require_once __DIR__ . '/OfficeMaintenanceYearMatrix.php';
require_once __DIR__ . '/OfficeMaintenanceReport.php';
require_once __DIR__ . '/OfficeMaintenanceActions.php';
require_once __DIR__ . '/OfficeMaintenanceView.php';

/** Portfolio totals always retain each building's own assumptions and permission boundary. */
final class OfficeMaintenancePortfolio
{
    public static function context(array $buildings, OfficeMaintenanceRepository $repository, int $actor, array $query): array
    {
        $scope = OfficeMaintenanceActions::scope($query['scope'] ?? null);
        foreach (array_keys($scope) as $key) if (!in_array($key, ['year','year_from','year_to'], true)) throw new \InvalidArgumentException('Kies voor de portefeuille een periode en gebouwen.');
        $selected = $query['buildings'] ?? [];
        if (!is_array($selected) || count($selected) > 1000) throw new \InvalidArgumentException('Ongeldige gebouwselectie.');
        foreach ($selected as $id) if (!is_string($id) || !ctype_digit($id)) throw new \InvalidArgumentException('Ongeldig gebouw.');
        $allowedIds = array_map(static fn(array $b): string => (string)$b['id'], $buildings);
        if (array_diff($selected, $allowedIds) !== []) throw new \DomainException('Een geselecteerd gebouw is niet toegankelijk.');
        $scenario = $query['scenario_id'] ?? 'basis';
        if (!is_string($scenario) || !in_array($scenario, ['basis','risico','spreiden','duurzaam'], true)) throw new \InvalidArgumentException('Ongeldig portefeuillescenario.');
        $rows = []; $years = []; $total = 0;
        foreach ($buildings as $building) {
            if ($selected !== [] && !in_array((string)$building['id'], $selected, true)) continue;
            $state = $repository->load($actor, (int)$building['id']);
            $scenarioIds = array_column($state['dossier']['scenarios'], 'id');
            if (!in_array($scenario, $scenarioIds, true)) {
                $rows[] = ['building'=>$building,'revision'=>$state['revision'],'plan'=>null,'dossier'=>$state['dossier'],'settings'=>$state['dossier']['settings'],'error'=>'Scenario ontbreekt.'];
                continue;
            }
            $plan = OfficeMaintenancePlan::build($state['dossier'], $scenario);
            $rows[] = ['building'=>$building,'revision'=>$state['revision'],'plan'=>$plan,'dossier'=>$state['dossier'],'settings'=>$state['dossier']['settings'],'error'=>''];
            if ($state['revision'] === 0) continue;
            // Normalize existing occurrences, preserving the approved building's timing and budget basis.
            $aggregateYears = [];
            foreach ($plan['years'] as $year) $aggregateYears[$year['year']] = ['year'=>$year['year'],'total_cents'=>0];
            foreach ($plan['occurrences'] as $occurrence) {
                $includingVat = $occurrence['indexed_cents'] + $occurrence['vat_cents'];
                $aggregateYears[$occurrence['year']]['total_cents'] += $includingVat;
                $total += $includingVat;
            }
            foreach ($aggregateYears as $year) {
                $key = $year['year'];
                if (!isset($years[$key])) $years[$key] = ['year'=>$key,'total_cents'=>0,'building_count'=>0];
                $years[$key]['total_cents'] += $year['total_cents'];
                $years[$key]['building_count']++;
            }
        }
        ksort($years);
        $availableYears = array_keys($years);
        $context = ['rows'=>$rows,'years'=>array_values($years),'total_cents'=>$total,'aggregation_basis'=>'including_vat','scenario_id'=>$scenario,'generated_at'=>gmdate('c'),'available_buildings'=>$buildings,'selected'=>$selected,'scope'=>$scope,
            'selection_start'=>$availableYears === [] ? (int)gmdate('Y') : min($availableYears),
            'selection_end'=>$availableYears === [] ? min(2260,(int)gmdate('Y')+59) : max($availableYears)];
        if (isset($scope['year'])) $context['year_from'] = $context['year_to'] = $scope['year'];
        elseif (isset($scope['year_from'])) { $context['year_from']=$scope['year_from']; $context['year_to']=$scope['year_to']; }
        $matrix = OfficeMaintenanceYearMatrix::forPortfolio($context);
        $context['years'] = [];
        foreach ($matrix['years'] as $i=>$year) $context['years'][] = ['year'=>$year,'total_cents'=>$matrix['totals'][$i],'building_count'=>$matrix['coverage_counts'][$i]];
        $context['total_cents'] = $matrix['total_cents'];
        $context['period'] = $matrix['period'];
        return $context;
    }

    public static function html(array $context, bool $report = false): string
    {
        $h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
        $rounding=(int)($context['estimate_rounding_euros']??100);
        $money = static fn(?int $cents): string => $cents === null ? 'Niet onderzocht' : OfficeMaintenanceReport::money($cents,$rounding);
        $matrix = OfficeMaintenanceYearMatrix::forPortfolio($context);
        $groups = array_column($matrix['groups'], null, 'building_id');
        $period = $context['period'] ?? $matrix['period'];
        $periodFiltered = (bool)($period['filtered'] ?? false);
        $pdfQuery = ['scenario_id'=>$context['scenario_id'],'view'=>'report','format'=>'pdf'];
        if ($context['selected'] !== []) $pdfQuery['buildings'] = $context['selected'];
        if (($context['scope'] ?? []) !== []) $pdfQuery['scope'] = $context['scope'];
        $html = '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Onderhoud · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-maintenance.css"'
            .($report?' data-office-theme="brebo-2026"':'').'><script src="/office-test/assets/office-maintenance.js" defer></script>'.($report?'':OfficeMaintenanceView::workspaceAssets()).'</head><body class="'.($report?'mjop-report-body':'mjop-body mjop-standalone').'"'.($report?'':' data-mjop-standalone="1"').'><main class="'.($report?'mjop-report':'mjop-workbench').'">'.($report?'':OfficeMaintenanceView::workspaceHeader()).'<header class="'.($report?'mjop-report-cover':'mjop-hero').'"><p class="mjop-eyebrow">CompanyControl · Gebouwen</p><h1>'.($report?'Portefeuillerapport onderhoud':'Meerjarenonderhoud').'</h1><p>Inspectie, maatregelen en onderhoudsramingen per gebouw.</p></header>';
        if (!$report) {
            $html .= '<form method="get" class="mjop-panel"><label>Scenario <select name="scenario_id">';
            foreach (['basis'=>'Technische basis','risico'=>'Risico eerst','spreiden'=>'Kosten spreiden','duurzaam'=>'Onderhoud en verbetering'] as $id=>$name) $html .= '<option value="'.$id.'"'.($context['scenario_id']===$id?' selected':'').'>'.$name.'</option>';
            $html .= '</select></label>'.OfficeMaintenanceView::periodFields((int)$context['selection_start'],(int)$context['selection_end'],$context['scope'] ?? []).'<details><summary>Gebouwen selecteren</summary>';
            foreach ($context['available_buildings'] as $building) $html .= '<label><input type="checkbox" name="buildings[]" value="'.(int)$building['id'].'"'.(in_array((string)$building['id'],$context['selected'],true)?' checked':'').'> '.$h($building['building_name']).'</label>';
            $html .= '</details><div class="mjop-form-actions"><button class="mjop-button" type="submit">Toepassen</button><button class="mjop-button" type="submit" name="view" value="report">Portefeuillerapport</button></div></form>';
        }
        $html .= '<p class="mjop-no-print"><a class="mjop-button" href="/office-test/onderhoud?'.$h(http_build_query($pdfQuery)).'">Portefeuillerapport als PDF</a></p>';
        $html .= '<section class="mjop-panel"><h2>Gebouwen in beeld</h2><p>Getoonde periode: '.$h($period['label'] ?? 'Geen onderzochte jaren').'. De selectie volgt de bestaande gebouwrechten. Een leeg dossier betekent nog geen vastgestelde onderhoudsbehoefte.</p><div class="mjop-table-wrap"><table><thead><tr><th>Gebouw</th><th>Opgeslagen planperiode</th><th>Inspectiedekking</th><th>Kosten selectie incl. btw</th><th>Gemiddeld / onderzocht jaar</th><th>Storting volledig gebouw / jaar</th></tr></thead><tbody>';
        foreach ($context['rows'] as $row) {
            $b = $row['building']; $p = $row['plan']; $s = $row['settings'];
            $html .= '<tr><td><a href="/office-test/onderhoud?building_id='.(int)$b['id'].'">'.$h($b['building_name']).'</a><small>'.$h(trim(($b['street_address']??'').' '.($b['city']??''))).'</small></td>';
            if ($row['revision'] === 0 || $p === null) { $html .= '<td colspan="5">'.$h($row['error'] ?: 'Nog geen onderhoudsdossier — openen en vastleggen').'</td></tr>'; continue; }
            $group = $groups[(int)$b['id']];
            $covered = count(array_filter($group['coverage']));
            $average = $covered > 0 && $group['total_cents'] !== null ? (int)round($group['total_cents']/$covered) : null;
            $html .= '<td>'.$s['start_year'].'–'.($s['start_year']+$s['horizon']-1).'<small>Prijspeil '.$s['price_year'].' · '.$covered.' onderzochte jaren binnen selectie</small></td><td>'.$p['condition']['assessed_count'].' / '.$p['condition']['element_count'].' bouwdelen</td><td>'.$money($group['total_cents']).'</td><td>'.$money($average).'</td><td>'.($periodFiltered?'Alleen bij volledige planning':OfficeMaintenanceReport::contribution($p['summary']['required_annual_contribution_cents'],$rounding).'<small>'.($s['include_vat']?'Incl.':'Excl.').' btw · volledige gebouwperiode</small>').'</td></tr>';
        }
        if ($context['rows'] === []) $html .= '<tr><td colspan="6">Geen toegankelijke gebouwen in deze selectie. Begin bij het <a href="/office-test/gebouwen">gebouwendossier</a>.</td></tr>';
        $html .= '</tbody></table></div></section>';
        $html .= '<section class="mjop-panel"><h2>MJOP met doorlopende jaarlijnen</h2><p>Per gebouw en bouwdeel staan de maatregelen op één regel, met alle jaren naast elkaar. Een niet onderzocht jaar blijft zichtbaar als onbekend.</p>'
            .OfficeMaintenanceReport::yearMatrixHtml($matrix,false).'</section>';
        $html .= '<section class="mjop-panel"><h2>Jaarplanning portefeuille · inclusief btw</h2><p>De kosten in de gebouwtabel en de jaartotalen gebruiken overal inclusief btw. Een stortingsbedrag voor het volledige gebouw behoudt de oorspronkelijke btw-keuze. Elk gebouw houdt zijn eigen planperiode, prijspeil en kostenindex; ontbrekende jaren gelden als niet onderzocht.</p><div class="mjop-table-wrap"><table><thead><tr><th>Jaar</th><th>Geplande kosten incl. btw</th><th>Gebouwen met dekking</th></tr></thead><tbody>';
        foreach ($context['years'] as $year) $html .= '<tr><td>'.$year['year'].'</td><td>'.$money($year['total_cents']).'</td><td>'.$year['building_count'].'</td></tr>';
        $html .= '</tbody></table></div></section><section class="mjop-panel"><h2>Ramingen en factoren</h2><p>De portefeuille toont ramingen afgerond op € '.$h(OfficeMaintenanceReport::num($rounding)).'. Door afronding kunnen zichtbare regels afwijken van de som. Iedere factor is al in het betreffende gebouwplan verwerkt, vóór indexering en btw.</p>';
        foreach($context['rows'] as $row){if(!is_array($row['plan']??null))continue;$factors=OfficeMaintenanceReport::factorRows($row['dossier']??[],$row['plan']);if($factors!==[])$html.='<h3>'.$h($row['building']['building_name']).'</h3>'.OfficeMaintenanceReport::table(['Factor','Toepassing','Factor','Status','Onderbouwing'],$factors);}
        $html .= '</section><footer class="mjop-report-footer"><p>BREBO Bouw en Advies B.V. · '.$h($context['generated_at']).'</p><p>Conditieregistratie: NEN 2767-1+C1:2019 en NEN 2767-2:2025. De onderhoudsplanning en financiering volgen de vastgelegde CompanyControl-uitgangspunten. Een portefeuillegemiddelde is geen NEN-conditiescore.</p></footer></main></body></html>';
        return str_replace('<table>', '<table class="mjop-table">', $html);
    }
}
