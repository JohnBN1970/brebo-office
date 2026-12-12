<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

require_once __DIR__.'/OfficeMaintenanceInput.php';

/** Transparent CompanyControl planning/finance policy, separate from NEN condition assessment. */
final class OfficeMaintenancePlan
{
    private const MAX_RESULT_CENTS = 1000000000000000;

    public static function build(array $dossier, string $scenarioId='basis', array $scope=[]): array
    {
        $dossier = OfficeMaintenanceInput::validate($dossier);
        $settings = $dossier['settings'];
        $start = $settings['start_year'];
        $end = $start + $settings['horizon'] - 1;
        $scenarios = array_column($dossier['scenarios'], null, 'id');
        if (!isset($scenarios[$scenarioId])) throw new \InvalidArgumentException('Onbekend onderhoudsscenario.');
        $scenario = $scenarios[$scenarioId];
        $scope = self::scope($scope, $start, $end);
        $periodFrom = $scope['year'] ?? $scope['year_from'] ?? $start;
        $periodTo = $scope['year'] ?? $scope['year_to'] ?? $end;
        $periodFiltered = isset($scope['year']) || isset($scope['year_from']);
        $periodLabel = $periodFrom === $periodTo ? (string)$periodFrom : $periodFrom.'–'.$periodTo;
        $elements = array_column($dossier['elements'], null, 'id');
        if (isset($scope['element_id']) && !isset($elements[$scope['element_id']])) throw new \InvalidArgumentException('Onbekend bouwdeel in rapportselectie.');
        $defects = array_column($dossier['defects'], null, 'id');
        $keys = array_column($dossier['allocation_keys'], null, 'id');
        $scopeLabels = [];
        if (isset($scope['member_id']) && !isset($scope['allocation_key_id'])) throw new \InvalidArgumentException('Kies een verdeelsleutel bij het kostendragerfilter.');
        if (isset($scope['allocation_key_id'])) {
            if (!isset($keys[$scope['allocation_key_id']])) throw new \InvalidArgumentException('Onbekende verdeelsleutel in rapportselectie.');
            $selectedKey = $keys[$scope['allocation_key_id']];
            $scopeLabels['allocation_key_id'] = $selectedKey['name'];
            if (isset($scope['member_id'])) {
                $members = array_column($selectedKey['members'], null, 'id');
                if (!isset($members[$scope['member_id']])) throw new \InvalidArgumentException('Kostendrager hoort niet bij de gekozen verdeelsleutel.');
                $scopeLabels['member_id'] = $members[$scope['member_id']]['name'];
            }
        }
        $keyElements = [];
        foreach ($dossier['measures'] as $measure) if (($measure['allocation_key_id'] ?? null) === ($scope['allocation_key_id'] ?? null)) $keyElements[$measure['element_id']] = true;
        $selectedElements = array_filter($elements, static fn(array $e): bool=>self::matches($e, $scope)
            && (!isset($scope['allocation_key_id']) || isset($keyElements[$e['id']])));
        $overrides = array_column($scenario['measure_overrides'], null, 'measure_id');
        $warnings = [];
        $optimization=$scenario['optimization']??null;
        $optimizationActive=OfficeMaintenanceOptimization::active($dossier,$scenario);
        $clusterRows=$optimizationActive?array_column($optimization['members'],null,'measure_id'):[];
        if($optimization!==null&&!$optimizationActive)$warnings[]=['code'=>'optimization_stale','message'=>'Clustergrondslag gewijzigd. Clustervoordelen en jaarverschuiving worden niet toegepast; stel een nieuw scenario vast.'];
        $excluded = [];
        $all = [];
        $appliedFactorIds = [];
        $yearLoads = array_fill_keys(range($start, $end), 0);
        $measures = $dossier['measures'];
        $rank = static function (array $measure) use ($defects): int {
            $risk = $measure['defect_id'] === null ? 'low' : $defects[$measure['defect_id']]['risk'];
            return $measure['mandatory'] || $risk === 'critical' ? 0 : ['high'=>1, 'medium'=>2, 'low'=>3][$risk];
        };
        usort($measures, static fn(array $a, array $b): int=>[$rank($a), $a['first_year'], $a['id']] <=> [$rank($b), $b['first_year'], $b['id']]);
        foreach ($measures as $measure) {
            $isSelected = isset($selectedElements[$measure['element_id']])
                && (!isset($scope['allocation_key_id']) || $measure['allocation_key_id'] === $scope['allocation_key_id']);
            $defect = $measure['defect_id'] === null ? null : $defects[$measure['defect_id']];
            $risk = $defect['risk'] ?? 'low';
            $protected = $measure['mandatory'] || $risk === 'critical';
            $override = $overrides[$measure['id']] ?? ['enabled'=>true, 'year'=>null, 'cost_factor_bps'=>10000];
            if (!$override['enabled']) {
                if (!$protected) {
                    if ($isSelected) $warnings[] = self::warning('scenario_excluded', 'Maatregel uitgesloten in dit scenario; gekoppelde gebreken blijven bestaan.', $measure['id']);
                    continue;
                }
                if ($isSelected) $warnings[] = self::warning('mandatory_retained', 'Een verplichte of kritieke maatregel kan niet worden uitgezet.', $measure['id']);
            }
            $technicalLatest = min(array_filter([$measure['latest_year'], $defect['latest_year'] ?? null], static fn($v)=>$v !== null) ?: [$measure['first_year']]);
            if ($protected) $technicalLatest = min($technicalLatest, $risk === 'critical' ? $start : $measure['first_year']);
            $requested = isset($clusterRows[$measure['id']])?$optimization['year']:($override['year'] ?? ($measure['first_year'] + $scenario['year_shift']));
            if ($scenario['mode'] === 'risk' && in_array($risk, ['critical','high'], true)) $requested = min($requested, $start + ($risk === 'critical' ? 0 : 1));
            if ($scenario['mode'] === 'sustainable' && $measure['kind'] === 'verbetering' && $override['year'] === null) $requested = min($requested, $start);
            if ($risk === 'critical') $requested = $start;
            if ($requested > $technicalLatest && $isSelected) $warnings[] = self::warning('deadline_clamped', 'Scenarioverschuiving begrensd door het technische uitvoeringsjaar.', $measure['id']);
            if ($technicalLatest < $start && $isSelected) $warnings[] = self::warning('overdue', 'Technische uiterste datum verstreken; maatregel staat direct in het startjaar.', $measure['id']);
            if ($measure['first_year'] < $start && $isSelected) $warnings[] = self::warning('backlog', 'Een nog geplande maatregel uit een eerder jaar is als achterstand meegenomen.', $measure['id']);
            $first = max($start, min($requested, $technicalLatest));
            $latest = max($start, $technicalLatest);
            $baseBeforeFactors = self::cents($measure['quantity'] * $measure['unit_cost_cents']);
            $cluster=$clusterRows[$measure['id']]??null;
            // Preserve the existing override arithmetic exactly for older dossiers.
            // Every additional factor is applied once, in dossier order, before
            // the one cent-rounding step and before indexation/VAT or budget use.
            $factoredBase = $measure['quantity'] * $measure['unit_cost_cents'] * $override['cost_factor_bps'] / 10000;
            $combinedFactor = $override['cost_factor_bps'] / 10000;
            $appliedFactors = [];
            foreach ($dossier['cost_factors'] as $factor) {
                if (!$factor['enabled'] || !($factor['scope'] === 'plan'
                    || ($factor['scope'] === 'measure' && $factor['target_id'] === $measure['id'])
                    || ($factor['scope'] === 'scenario' && $factor['target_id'] === $scenarioId))) continue;
                $factoredBase = $factoredBase * $factor['factor_bps'] / 10000;
                $combinedFactor = $combinedFactor * $factor['factor_bps'] / 10000;
                $appliedFactors[] = $factor;
                $appliedFactorIds[$factor['id']] = true;
            }
            if (!is_finite((float)$combinedFactor) || $combinedFactor <= 0) throw new \InvalidArgumentException('Gecombineerde kostenfactor valt buiten het veilige rekenbereik.');
            $baseEx = self::cents($factoredBase);
            if ($isSelected && $measure['unit_cost_cents'] === 0) $warnings[] = self::warning('missing_cost_estimate', 'Een maatregel heeft nog geen kostenraming; het totaal is daardoor onvolledig.', $measure['id']);
            if ($isSelected && $measure['source'] === '') $warnings[] = self::warning('missing_cost_source', 'Leg de bron of onderbouwing van de kostenraming vast.', $measure['id']);
            $baseVat = self::cents($baseEx * $measure['vat_bps'] / 10000);
            $base = $settings['include_vat'] ? self::add($baseEx, $baseVat) : $baseEx;
            if ($first > $end) {
                $excludedBase = $base;
                if (isset($scope['member_id']) && $isSelected) {
                    $shares = array_column(self::allocate($base, $keys[$measure['allocation_key_id']]['members']), null, 'member_id');
                    $excludedBase = $shares[$scope['member_id']]['cents'];
                }
                if ($isSelected) $excluded[] = ['measure_id'=>$measure['id'], 'element_id'=>$measure['element_id'], 'year'=>$first,
                    'description'=>$measure['description'], 'base_cents'=>$excludedBase, 'reason'=>'outside_horizon'];
                continue;
            }
            $year = $first;
            $sequence = 0;
            while ($year <= $end) {
                $deadline = $latest + $sequence * $measure['cycle_years'];
                if ($scenario['mode'] === 'balanced' && !$protected && $scenario['annual_budget_cents'] > 0) {
                    $lastCandidate = min($end, $deadline);
                    while ($year < $lastCandidate) {
                        $candidate = self::cost($baseEx, $measure['vat_bps'], $year, $settings);
                        if ($yearLoads[$year] + $candidate['total_cents'] <= $scenario['annual_budget_cents']) break;
                        $year++;
                    }
                }
                // Shared facilities are saved only on the first combined execution.
                $saving=$sequence===0&&$cluster!==null?$cluster['saving_cents']:0;
                $occBaseBefore=$baseBeforeFactors-$saving;
                $occBaseEx=$baseEx;
                if($saving!==0){
                    $adjusted=max(0,$measure['quantity']*$measure['unit_cost_cents']-$saving)*$override['cost_factor_bps']/10000;
                    foreach($appliedFactors as $factor)$adjusted=$adjusted*$factor['factor_bps']/10000;
                    $occBaseEx=self::cents($adjusted);
                }
                $occBase=$saving===0?$base:($settings['include_vat']?self::add($occBaseEx,self::cents($occBaseEx*$measure['vat_bps']/10000)):$occBaseEx);
                $cost = self::cost($occBaseEx, $measure['vat_bps'], $year, $settings);
                $yearLoads[$year] = self::add($yearLoads[$year], $cost['total_cents']);
                // Select visible years only after allocating the full building's annual budget.
                if ($isSelected && $year >= $periodFrom && $year <= $periodTo) {
                    $allocations = $measure['allocation_key_id'] === null ? [] : self::allocatedComponents($occBaseBefore, $occBaseEx, $occBase, $cost, $keys[$measure['allocation_key_id']]['members'], $settings['include_vat']);
                    $occurrence = ['measure_id'=>$measure['id'], 'element_id'=>$measure['element_id'], 'defect_id'=>$measure['defect_id'],
                        'description'=>$measure['description'], 'kind'=>$measure['kind'], 'year'=>$year, 'occurrence'=>$sequence + 1,
                        'element_name'=>$elements[$measure['element_id']]['name'], 'element_code'=>$elements[$measure['element_id']]['code'],
                        'zone'=>$elements[$measure['element_id']]['zone'], 'discipline'=>$elements[$measure['element_id']]['discipline'],
                        'quantity'=>$measure['quantity'], 'unit'=>$measure['unit'], 'unit_cost_cents'=>$measure['unit_cost_cents'],
                        'source'=>$measure['source'], 'risk'=>$risk, 'mandatory'=>$protected, 'latest_year'=>$deadline,
                        'cost_factor_bps'=>$override['cost_factor_bps'], 'scenario_cost_factor_bps'=>$override['cost_factor_bps'],
                        'combined_cost_factor'=>$combinedFactor, 'applied_cost_factors'=>$appliedFactors,
                        'base_before_factors_cents'=>$occBaseBefore, 'base_ex_vat_cents'=>$occBaseEx, 'base_cents'=>$occBase,
                        ...$cost, 'allocation_key_id'=>$measure['allocation_key_id'], 'allocations'=>$allocations,
                        'unallocated_cents'=>$allocations === [] ? $cost['total_cents'] : 0];
                    if($cluster!==null&&$sequence===0)$occurrence['optimization']=['basis_year'=>$cluster['basis_year'],'price_year'=>$optimization['price_year'],'saving_cents'=>$saving,'source'=>$optimization['source'],'reason'=>$optimization['reason'],'cycle_reason'=>$optimization['cycle_reason']];
                    if (isset($scope['member_id'])) {
                        $shares = array_column($allocations, null, 'member_id');
                        $share = $shares[$scope['member_id']];
                        $occurrence['whole_measure_total_cents'] = $occurrence['total_cents'];
                        $occurrence['whole_measure_base_cents'] = $occurrence['base_cents'];
                        $occurrence['whole_measure_base_before_factors_cents'] = $occurrence['base_before_factors_cents'];
                        foreach (['base_before_factors_cents','base_ex_vat_cents','base_cents','indexed_cents','vat_cents'] as $field) $occurrence[$field] = $share[$field];
                        $occurrence['total_cents'] = $share['cents'];
                        $occurrence['allocations'] = [$share];
                        $occurrence['cost_scope'] = 'member_share';
                        $occurrence['allocation_key_name'] = $scopeLabels['allocation_key_id'];
                        $occurrence['allocation_member_name'] = $scopeLabels['member_id'];
                    }
                    $all[] = $occurrence;
                    if (count($all) > 50000) throw new \InvalidArgumentException('Te veel uitvoeringsregels; beperk dossier of planperiode.');
                }
                if ($measure['cycle_years'] === 0) break;
                $year += $measure['cycle_years'];
                $sequence++;
            }
        }
        usort($all, static fn(array $a, array $b): int=>[$a['year'], $a['element_code'], $a['measure_id']] <=> [$b['year'], $b['element_code'], $b['measure_id']]);
        $years = [];
        foreach (range($periodFrom, $periodTo) as $year) {
            $years[$year] = ['year'=>$year, 'base_cents'=>0, 'indexed_cents'=>0, 'vat_cents'=>0, 'total_cents'=>0,
                'contribution_cents'=>null, 'interest_cents'=>null, 'opening_balance_cents'=>null, 'closing_balance_cents'=>null, 'budget_excess_cents'=>0];
        }
        $allocations = [];
        $allocationYears = [];
        $unallocated = 0;
        $presentValue = 0.0;
        foreach ($all as $occurrence) {
            $year = $occurrence['year'];
            foreach (['base_cents','indexed_cents','vat_cents','total_cents'] as $field) $years[$year][$field] = self::add($years[$year][$field], $occurrence[$field]);
            $presentValue += $occurrence['total_cents'] / ((1 + $settings['discount_bps'] / 10000) ** ($year - $start + 1));
            $unallocated = self::add($unallocated, $occurrence['unallocated_cents']);
            foreach ($occurrence['allocations'] as $allocation) {
                $keyId = $occurrence['allocation_key_id'];
                $map = $keyId.'::'.$allocation['member_id'];
                $allocations[$map] ??= ['key_id'=>$keyId, 'key_name'=>$keys[$keyId]['name'], 'member_id'=>$allocation['member_id'], 'name'=>$allocation['name'], 'cents'=>0];
                $allocations[$map]['cents'] = self::add($allocations[$map]['cents'], $allocation['cents']);
                $yearMap = $year.'::'.$map;
                $allocationYears[$yearMap] ??= ['year'=>$year, 'key_id'=>$keyId, 'key_name'=>$keys[$keyId]['name'], 'member_id'=>$allocation['member_id'], 'name'=>$allocation['name'], 'cents'=>0];
                $allocationYears[$yearMap]['cents'] = self::add($allocationYears[$yearMap]['cents'], $allocation['cents']);
            }
        }
        $wholeBuilding = $scope === [];
        $wholeBuildingCosts = !isset($scope['zone']) && !isset($scope['element_id']) && !isset($scope['discipline']) && !isset($scope['allocation_key_id']);
        $opening = $settings['opening_balance_cents'];
        $minimumActual = null;
        foreach ($years as $year=>&$row) {
            $row['budget_excess_cents'] = !$wholeBuildingCosts ? null : ($scenario['annual_budget_cents'] === 0 ? 0 : max(0, $yearLoads[$year] - $scenario['annual_budget_cents']));
            if (($row['budget_excess_cents'] ?? 0) > 0) $warnings[] = ['code'=>'budget_exceeded', 'message'=>'Het gebouwjaarbudget wordt overschreden; technisch noodzakelijke werkzaamheden blijven staan.', 'year'=>$year];
            if ($wholeBuilding) {
                $interest = self::cents($opening * $settings['interest_bps'] / 10000, true);
                $contribution = self::cents($settings['annual_contribution_cents'] * ((1 + $settings['contribution_growth_bps'] / 10000) ** ($year - $start)));
                $closing = self::cents($opening + $interest + $contribution - $row['total_cents'], true);
                $row['opening_balance_cents'] = $opening;
                $row['interest_cents'] = $interest;
                $row['contribution_cents'] = $contribution;
                $row['closing_balance_cents'] = $closing;
                $opening = $closing;
                $minimumActual = $minimumActual === null ? $closing : min($minimumActual, $closing);
                if ($closing < $settings['minimum_balance_cents']) $warnings[] = ['code'=>'funding_shortfall', 'message'=>'De reserve ligt onder het ingestelde minimum.', 'year'=>$year];
            }
        }
        unset($row);
        if (!$wholeBuilding) $warnings[] = ['code'=>'partial_fund_scope', 'message'=>$periodFiltered
            ? 'Dit deelrapport toont kosten over '.$periodLabel.'. De gebouwreserve en stortingen worden niet opnieuw berekend of aan deze selectie toegerekend. Raadpleeg de volledige gebouwprognose voor de kapitalisatie.'
            : 'Dit deelrapport toont kosten. De gebouwreserve en stortingen worden niet aan een deel toegerekend.'];
        if ($periodFiltered) $warnings[] = ['code'=>'period_filter', 'message'=>'Gekozen rapportperiode: '.$periodLabel.'. Uitvoeringsjaren blijven afkomstig uit de volledige gebouwplanning '.$start.'–'.$end.'.'];
        if ($unallocated > 0) $warnings[] = ['code'=>'unallocated_costs', 'message'=>'Een deel van de kosten heeft nog geen verdeelsleutel.'];
        if ($excluded !== []) $warnings[] = ['code'=>'outside_horizon', 'message'=>'Er staan maatregelen buiten de volledige planperiode van het gebouw; deze zijn niet in het totaal opgenomen.'];
        $plannedDefects = [];
        foreach ($measures as $measure) if ($measure['defect_id'] !== null && (($overrides[$measure['id']]['enabled'] ?? true) || $measure['mandatory'] || ($defects[$measure['defect_id']]['risk'] ?? '') === 'critical')) $plannedDefects[$measure['defect_id']] = true;
        foreach ($defects as $defect) if (isset($selectedElements[$defect['element_id']]) && !isset($plannedDefects[$defect['id']])) {
            $warnings[] = ['code'=>'unplanned_defect', 'message'=>'Geregistreerd gebrek zonder actieve onderhoudsmaatregel.', 'defect_id'=>$defect['id']];
        }
        $elementsWithDefects = array_column($defects, 'element_id');
        foreach ($selectedElements as $element) {
            if ($element['condition_verified'] && $element['condition_score'] > 1 && !in_array($element['id'], $elementsWithDefects, true)) {
                $warnings[] = ['code'=>'condition_without_defects', 'message'=>'Bevestigde conditie slechter dan 1 heeft nog geen onderliggende gebrekregistratie.', 'element_id'=>$element['id']];
            }
        }
        $total = 0;
        $totalBase = 0;
        $peak = 0;
        $peakYear = null;
        foreach ($years as $row) {
            $total = self::add($total, $row['total_cents']);
            $totalBase = self::add($totalBase, $row['base_cents']);
            if ($row['total_cents'] > $peak) { $peak = $row['total_cents']; $peakYear = $row['year']; }
        }
        $period = count($years);
        $summary = ['total_base_cents'=>$totalBase, 'total_cents'=>$total, 'average_annual_cents'=>self::cents($total / $period),
            'average_per_unit_cents'=>!isset($scope['allocation_key_id']) && $settings['unit_count'] > 0 ? self::cents($total / $period / $settings['unit_count']) : null,
            'average_per_m2_cents'=>!isset($scope['allocation_key_id']) && $settings['area_m2'] > 0 ? self::cents($total / $period / $settings['area_m2']) : null,
            'peak_year'=>$peakYear, 'peak_cents'=>$peak, 'present_value_cents'=>self::cents($presentValue),
            'required_annual_contribution_cents'=>$wholeBuilding ? self::requiredContribution(array_values($years), $settings) : null,
            'closing_balance_cents'=>$wholeBuilding ? $opening : null,
            'minimum_balance_cents'=>$wholeBuilding ? $minimumActual : null,
            'funding_gap_cents'=>$wholeBuilding ? max(0, $settings['minimum_balance_cents'] - $minimumActual) : null,
            'horizon_years'=>$period, 'occurrence_count'=>count($all)];
        return ['scenario'=>$scenario, 'settings'=>$settings, 'scope'=>$scope, 'scope_labels'=>$scopeLabels,
            'period'=>['from'=>$periodFrom, 'to'=>$periodTo, 'years'=>$period, 'filtered'=>$periodFiltered, 'label'=>$periodLabel],
            'fund_scope'=>$wholeBuilding ? 'whole_building' : 'partial_costs_only',
            'optimization_active'=>$optimizationActive,
            'dmjop'=>$wholeBuilding?OfficeMaintenanceDmjop::scenarioData($dossier,$scenarioId):null,
            'cost_factor_summary'=>[
                'factors'=>$dossier['cost_factors'],
                'applied_factor_ids'=>array_values(array_column(array_filter($dossier['cost_factors'], static fn(array $f): bool=>isset($appliedFactorIds[$f['id']])), 'id')),
                'policy'=>'De netto basisraming is hoeveelheid × eenheidsprijs. Eerst wordt de bestaande scenariomaatregelfactor toegepast, daarna iedere actieve passende kostenfactor eenmaal in dossiervolgorde. Afronding naar centen gebeurt eenmaal vóór jaarlijkse indexering en btw. De gebruikte factoren volgen de volledige scenarioplanning; een rapportfilter herberekent de planning niet.',
            ],
            'years'=>array_values($years), 'occurrences'=>$all, 'summary'=>$summary, 'condition'=>self::condition($selectedElements),
            'warnings'=>$warnings, 'allocations'=>array_values($allocations), 'allocation_years'=>array_values($allocationYears), 'selected_element_ids'=>array_map('strval', array_keys($selectedElements)), 'unallocated_cents'=>$unallocated, 'excluded_occurrences'=>$excluded,
            'policy'=>[
                'name'=>'CompanyControl onderhoudsbeleid v1',
                'condition'=>'Conditiescores zijn handmatig vastgelegd en bevestigd door de inspecteur; er wordt geen NEN-score uit eigen rekenregels afgeleid.',
                'planning'=>'Gebreken, expliciete uitvoeringsjaren, risico en technische uiterste jaren bepalen de planning. Kritieke gebreken worden direct gepland. Uitstel vereist een expliciet technisch eindjaar.',
                'capitalization'=>'Jaarultimo: eindsaldo = beginsaldo + rente over beginsaldo + storting - uitgaven. Negatieve saldi blijven zichtbaar.',
                'required_contribution'=>'Benodigde constante jaarstorting vanaf jaar 1, zonder stortingsindex, zodat elk jaarultimo ten minste de minimumreserve overblijft. Geen garantie over kasbehoefte binnen het jaar.',
                'present_value'=>'Contante waarde op het begin van het startjaar; uitgaven op ieder jaarultimo, met afzonderlijke discontovoet.',
                'averages'=>'Gemiddelde jaarlasten betreffen totale uitgaven gedeeld door de geselecteerde jaren; per eenheid/m² gebruikt de opgegeven gebouwnoemer.',
                'allocation'=>'Per maatregel en uitvoeringsjaar, na index en gekozen btw-basis. Aandelen worden genormaliseerd; restcenten gaan naar de grootste fracties, bij gelijkheid op sleutelvolgorde. Bij bedragen inclusief btw sluit de nettoverdeling binnen ieder brutoaandeel; het verschil is de btw. Een kostendragerselectie verandert de gebouwplanning niet.',
            ]];
    }

    public static function compare(array $dossier, array $scope=[]): array
    {
        $dossier = OfficeMaintenanceInput::validate($dossier);
        $out = [];
        foreach ($dossier['scenarios'] as $scenario) {
            $plan = self::build($dossier, $scenario['id'], $scope);
            $out[] = ['id'=>$scenario['id'], 'name'=>$scenario['name'], 'mode'=>$scenario['mode'], 'summary'=>$plan['summary'], 'warnings'=>$plan['warnings'], 'dmjop'=>$plan['dmjop']];
        }
        return $out;
    }

    private static function scope(array $scope, int $start, int $end): array
    {
        $out = [];
        foreach ($scope as $field=>$value) {
            if (!in_array($field, ['zone','element_id','discipline','year','year_from','year_to','allocation_key_id','member_id'], true)) throw new \InvalidArgumentException('Onbekende rapportselectie.');
            if ($value === '' || $value === null) continue;
            if (in_array($field, ['year','year_from','year_to'], true)) {
                if (is_string($value) && preg_match('/^[1-9][0-9]{3}$/D', $value)) $value = (int)$value;
                if (!is_int($value) || $value < $start || $value > $end) throw new \InvalidArgumentException('Rapportjaar ligt buiten de planperiode.');
            } elseif (!is_string($value) || strlen($value) > 255) throw new \InvalidArgumentException('Ongeldige rapportselectie.');
            $out[$field] = $value;
        }
        $hasRange = isset($out['year_from']) || isset($out['year_to']);
        if (isset($out['year']) && $hasRange) throw new \InvalidArgumentException('Kies een enkel rapportjaar of een periode, niet beide.');
        if ($hasRange && (!isset($out['year_from']) || !isset($out['year_to']))) throw new \InvalidArgumentException('Vul zowel het beginjaar als het eindjaar van de rapportperiode in.');
        if ($hasRange && ($out['year_to'] < $out['year_from'] || $out['year_to'] - $out['year_from'] >= 60)) throw new \InvalidArgumentException('De rapportperiode moet 1 tot en met 60 opeenvolgende jaren omvatten.');
        return $out;
    }

    private static function matches(array $element, array $scope): bool
    {
        foreach (['zone','discipline'] as $field) if (isset($scope[$field]) && $element[$field] !== $scope[$field]) return false;
        return !isset($scope['element_id']) || $element['id'] === $scope['element_id'];
    }

    private static function cost(int $baseEx, int $vatBps, int $year, array $settings): array
    {
        $indexed = self::cents($baseEx * ((1 + $settings['indexation_bps'] / 10000) ** ($year - $settings['price_year'])));
        $vat = self::cents($indexed * $vatBps / 10000);
        return ['indexed_cents'=>$indexed, 'vat_cents'=>$vat, 'total_cents'=>$settings['include_vat'] ? self::add($indexed, $vat) : $indexed];
    }

    /** Allocate each displayed component once, so cost-carrier reports close back to the full plan. */
    private static function allocatedComponents(int $baseBeforeFactors, int $baseEx, int $base, array $cost, array $members, bool $includingVat): array
    {
        $totalRows = self::allocate($cost['total_cents'], $members);
        $baseRows = self::allocate($base, $members);
        $beforeFactorRows = self::allocate($baseBeforeFactors, $members);
        $netRows = $includingVat ? self::allocateWithin($cost['indexed_cents'], $members, $totalRows) : $totalRows;
        $baseNetRows = $includingVat ? self::allocateWithin($baseEx, $members, $baseRows) : $baseRows;
        $vatRows = $includingVat ? [] : self::allocate($cost['vat_cents'], $members);
        foreach ($totalRows as $i=>&$row) {
            $row['base_before_factors_cents'] = $beforeFactorRows[$i]['cents'];
            $row['base_cents'] = $baseRows[$i]['cents'];
            $row['base_ex_vat_cents'] = $baseNetRows[$i]['cents'];
            $row['indexed_cents'] = $netRows[$i]['cents'];
            $row['vat_cents'] = $includingVat ? $row['cents'] - $row['indexed_cents'] : $vatRows[$i]['cents'];
        }
        unset($row);
        return $totalRows;
    }

    /** Hamilton rounding constrained by each carrier's gross cents avoids negative VAT on rare ties. */
    private static function allocateWithin(int $amount, array $members, array $limits): array
    {
        $out = self::allocate($amount, $members);
        $remaining = 0;
        $weight = array_sum(array_column($members, 'weight'));
        $order = [];
        foreach ($out as $i=>&$row) {
            if ($row['cents'] > $limits[$i]['cents']) {
                $remaining += $row['cents'] - $limits[$i]['cents'];
                $row['cents'] = $limits[$i]['cents'];
            }
            $order[] = ['index'=>$i, 'deficit'=>$amount * ($members[$i]['weight'] / $weight) - $row['cents']];
        }
        unset($row);
        while ($remaining > 0) {
            usort($order, static fn(array $a, array $b): int=>($b['deficit'] <=> $a['deficit']) ?: ($a['index'] <=> $b['index']));
            $progress = false;
            foreach ($order as &$candidate) {
                $i = $candidate['index'];
                if ($out[$i]['cents'] >= $limits[$i]['cents']) continue;
                $out[$i]['cents']++;
                $candidate['deficit']--;
                $remaining--;
                $progress = true;
                if ($remaining === 0) break;
            }
            unset($candidate);
            if (!$progress) throw new \RuntimeException('Nettoverdeling overschrijdt de brutoaandelen.');
        }
        if (array_sum(array_column($out, 'cents')) !== $amount) throw new \RuntimeException('Nettoverdeling sluit niet.');
        return $out;
    }

    /** Largest remainder allocation, including a deterministic tie breaker and conservation check. */
    private static function allocate(int $amount, array $members): array
    {
        $totalWeight = array_sum(array_column($members, 'weight'));
        $out = [];
        $sum = 0;
        foreach ($members as $i=>$member) {
            $exact = $amount * ($member['weight'] / $totalWeight);
            $cents = (int)floor($exact);
            $sum += $cents;
            $out[] = ['member_id'=>$member['id'], 'name'=>$member['name'], 'cents'=>$cents, '_fraction'=>$exact-$cents, '_order'=>$i];
        }
        usort($out, static fn(array $a, array $b): int=>($b['_fraction'] <=> $a['_fraction']) ?: ($a['_order'] <=> $b['_order']));
        $remainder = $amount - $sum;
        for ($i=0; $remainder > 0; $i++, $remainder--) $out[$i % count($out)]['cents']++;
        for ($i=count($out)-1; $remainder < 0; $i--, $remainder++) {
            $index = (($i % count($out)) + count($out)) % count($out);
            if ($out[$index]['cents'] < 1) throw new \RuntimeException('Verdeelsleutel kan niet sluitend worden berekend.');
            $out[$index]['cents']--;
        }
        usort($out, static fn(array $a, array $b): int=>$a['_order'] <=> $b['_order']);
        foreach ($out as &$row) unset($row['_fraction'], $row['_order']);
        unset($row);
        if (array_sum(array_column($out, 'cents')) !== $amount) throw new \RuntimeException('Verdeling sluit niet aan op de maatregel.');
        return $out;
    }

    private static function requiredContribution(array $years, array $settings): int
    {
        // Integer-cent binary search uses the exact same yearly rounding as the displayed fund.
        $sufficient = static function (int $contribution) use ($years, $settings): bool {
            $balance = $settings['opening_balance_cents'];
            foreach ($years as $year) {
                $interest = self::cents($balance * $settings['interest_bps'] / 10000, true);
                $balance = self::cents($balance + $interest + $contribution - $year['total_cents'], true);
                if ($balance < $settings['minimum_balance_cents']) return false;
            }
            return true;
        };
        if ($sufficient(0)) return 0;
        $high = 1;
        while (!$sufficient($high)) {
            if ($high >= self::MAX_RESULT_CENTS / 2) throw new \InvalidArgumentException('Benodigde jaarstorting is buiten het rekenbereik.');
            $high *= 2;
        }
        $low = 0;
        while ($low + 1 < $high) {
            $middle = intdiv($low + $high, 2);
            if ($sufficient($middle)) $high = $middle; else $low = $middle;
        }
        return $high;
    }

    private static function condition(array $elements): array
    {
        $distribution = array_fill_keys(range(1, 6), 0);
        $assessed = 0;
        $partial = 0;
        $notInspected = 0;
        $weight = 0.0;
        $weightedScore = 0.0;
        $weightedCount = 0;
        foreach ($elements as $element) {
            if ($element['inspection_coverage'] === 'partial') $partial++;
            if ($element['inspection_coverage'] === 'not_inspected') $notInspected++;
            if (!$element['condition_verified'] || $element['condition_score'] === null) continue;
            $distribution[$element['condition_score']]++;
            $assessed++;
            if ($element['replacement_cost_cents'] > 0) {
                $weight += $element['replacement_cost_cents'];
                $weightedScore += $element['replacement_cost_cents'] * $element['condition_score'];
                $weightedCount++;
            }
        }
        return ['distribution'=>$distribution, 'unassessed_count'=>count($elements)-$assessed, 'assessed_count'=>$assessed,
            'element_count'=>count($elements), 'partial_count'=>$partial, 'not_inspected_count'=>$notInspected,
            'management_weighted_indicator'=>$weight > 0 ? round($weightedScore / $weight, 2) : null,
            'management_weighted_element_count'=>$weightedCount,
            'label'=>'Bevestigde inspectiescores; gewogen managementindicator is geen geaggregeerde NEN-conditiescore.'];
    }

    private static function warning(string $code, string $message, string $measure): array
    {
        return ['code'=>$code, 'message'=>$message, 'measure_id'=>$measure];
    }

    private static function cents(float|int $amount, bool $signed=false): int
    {
        if (!is_finite((float)$amount) || abs($amount) > self::MAX_RESULT_CENTS || (!$signed && $amount < 0)) throw new \InvalidArgumentException('Bedrag buiten het veilige rekenbereik.');
        return (int)round($amount, 0, PHP_ROUND_HALF_UP);
    }

    private static function add(int $a, int $b): int
    {
        return self::cents($a + $b);
    }
}
