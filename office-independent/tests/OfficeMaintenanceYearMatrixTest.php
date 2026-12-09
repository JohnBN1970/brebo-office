<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePlan.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceYearMatrix.php';

use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenancePlan;
use Brebo\Office\Maintenance\OfficeMaintenanceYearMatrix;

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException($message);
};
$fixture = static function (int $start=2027, int $horizon=15): array {
    $d = OfficeMaintenanceInput::defaults($start);
    $d['settings']['horizon'] = $horizon;
    $d['elements'] = [
        ['id'=>'e1','code'=>'31.01','name'=>'Kozijnen','zone'=>'Oostgevel','quantity'=>10,'unit'=>'m2',
            'condition_score'=>3,'condition_verified'=>true,'inspection_coverage'=>'inspected',
            'inspection_date'=>'2026-12-09','inspector'=>'Fictieve inspecteur','norm_reference'=>'Handmatige testbeoordeling NEN 2767'],
        ['id'=>'e2','code'=>'47.01','name'=>'Dakbedekking','zone'=>'Dak','quantity'=>100,'unit'=>'m2'],
    ];
    $d['allocation_keys'] = [['id'=>'key','name'=>'Algemene breukdelen','members'=>[
        ['id'=>'a','name'=>'Kostendrager A','weight'=>60],['id'=>'b','name'=>'Kostendrager B','weight'=>40]]]];
    // Deliberately reverse input order; rendering order must be stable by building element.
    $d['measures'] = [
        ['id'=>'m3','element_id'=>'e2','description'=>'Dakbedekking vervangen','quantity'=>100,'unit'=>'m2','unit_cost_cents'=>300,
            'vat_bps'=>2100,'first_year'=>$start+3,'latest_year'=>$start+3,'cycle_years'=>0,'allocation_key_id'=>'key','source'=>'Fictieve raming'],
        ['id'=>'m2','element_id'=>'e1','description'=>'Eenmalig glasherstel','quantity'=>2,'unit'=>'st','unit_cost_cents'=>10000,
            'vat_bps'=>2100,'first_year'=>$start+2,'latest_year'=>$start+3,'cycle_years'=>0,'allocation_key_id'=>'key','source'=>'Fictieve raming'],
        ['id'=>'m1','element_id'=>'e1','description'=>'Cyclisch schilderwerk','quantity'=>10,'unit'=>'m2','unit_cost_cents'=>1000,
            'vat_bps'=>2100,'first_year'=>$start,'latest_year'=>$start+1,'cycle_years'=>5,'allocation_key_id'=>'key','source'=>'Fictieve raming'],
    ];
    return OfficeMaintenanceInput::validate($d);
};
$building = ['id'=>10,'building_name'=>'Fictief complex A','street_address'=>'Teststraat 1','postal_code'=>'0000 AA','city'=>'Teststad'];

foreach ([15,30,60] as $horizon) {
    $d = $fixture(2027,$horizon);
    $plan = OfficeMaintenancePlan::build($d);
    $matrix = OfficeMaintenanceYearMatrix::forPlan($d,$plan,$building);
    $check($matrix['years'] === range(2027,2027+$horizon-1), 'Complete continuous '.$horizon.'-year axis includes all empty years.');
    $check(count($matrix['groups'][0]['rows']) === 3, 'Recurring work occupies one row per measure.');
    $rows = array_column($matrix['groups'][0]['rows'],null,'measure_id');
    $check(array_column($matrix['groups'][0]['rows'],'measure_id') === ['m1','m2','m3'], 'Measures sort by element and description.');
    $check($rows['m1']['cycle_years'] === 5 && $rows['m1']['quantity'] === 10.0 && $rows['m1']['unit'] === 'm2', 'Cycle and quantity metadata come from source measure.');
    $check($rows['m1']['element_code'] === '31.01' && $rows['m1']['element_name'] === 'Kozijnen' && $rows['m1']['zone'] === 'Oostgevel', 'Element identity remains traceable.');
    $check($rows['m1']['condition_score'] === 3 && $rows['m3']['condition_score'] === null, 'Only confirmed inspection condition appears in matrix.');
    $check($rows['m1']['allocation_key_name'] === 'Algemene breukdelen', 'Allocation metadata uses recognizable key name.');
    $check($rows['m1']['cells'][0] === 12100 && $rows['m1']['cells'][1] === 0 && $rows['m1']['cells'][5] === 12100, 'Cycle occurrences align horizontally; known empty years are zero.');
    $check($rows['m1']['total_cents'] === (int)ceil($horizon/5)*12100, 'Cycle total includes every existing occurrence exactly once.');
    $check($matrix['total_cents'] === $plan['summary']['total_cents'] && $matrix['groups'][0]['total_cents'] === $matrix['total_cents'], 'Measure, building and matrix totals reconcile.');
    $check($matrix['totals'] === array_column($plan['years'],'total_cents'), 'Annual matrix footer matches the existing plan.');
    $check($matrix['coverage_counts'] === array_fill(0,$horizon,1) && $matrix['coverage_complete'] === array_fill(0,$horizon,true), 'Whole plan has known planning coverage throughout.');
    $elementTotals = array_column($matrix['groups'][0]['element_totals'],null,'element_id');
    $check($elementTotals['e1']['total_cents'] === $rows['m1']['total_cents']+$rows['m2']['total_cents'], 'Element subtotal includes its own measures only.');
    $check(array_column($matrix['rows'],'type') === ['building_heading','measure','measure','element_total','measure','element_total','building_total','grand_total'], 'Flat rendering rows preserve subtotal order.');
    $check($matrix['currency'] === 'EUR' && $matrix['amount_basis'] === 'plan' && $matrix['include_vat'], 'Matrix states financial basis.');
}

$d = $fixture();
$plan = OfficeMaintenancePlan::build($d);
$a = OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'key','member_id'=>'a']);
$b = OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'key','member_id'=>'b']);
$ma = OfficeMaintenanceYearMatrix::forPlan($d,$a,$building);
$mb = OfficeMaintenanceYearMatrix::forPlan($d,$b,$building);
$check($ma['scope_labels']['member_id'] === 'Kostendrager A', 'Owner matrix carries readable filter labels.');
foreach ($ma['groups'][0]['rows'] as $row) {
    $check($row['is_share'] && $row['member_id'] === 'a' && $row['member_name'] === 'Kostendrager A', 'Owner rows identify the selected cost share.');
    $check($row['allocation_key_name'] === 'Algemene breukdelen', 'Owner matrix retains key label.');
}
foreach ($plan['years'] as $i=>$year) $check($ma['totals'][$i]+$mb['totals'][$i] === $year['total_cents'], 'Yearly owner lines close to original building cost.');
$check($ma['groups'][0]['rows'][0]['cells'][0] === 7260 && $mb['groups'][0]['rows'][0]['cells'][0] === 4840, '60/40 owner share retains exact cents.');
$oneYear = OfficeMaintenancePlan::build($d,'basis',['year'=>2029]);
$oneMatrix = OfficeMaintenanceYearMatrix::forPlan($d,$oneYear,$building);
$check($oneMatrix['years'] === [2029] && $oneMatrix['totals'] === [24200], 'Explicit year filter remains identical instead of expanding hidden years.');
$zone = OfficeMaintenancePlan::build($d,'basis',['zone'=>'Dak']);
$zoneMatrix = OfficeMaintenanceYearMatrix::forPlan($d,$zone,$building);
$check(array_column($zoneMatrix['groups'][0]['rows'],'measure_id') === ['m3'], 'Zone filter does not reintroduce other measures.');

$zero = $fixture();
$zero['measures'][2]['unit_cost_cents'] = 0;
$zeroMatrix = OfficeMaintenanceYearMatrix::forPlan($zero,OfficeMaintenancePlan::build($zero),$building);
$zeroRows = array_column($zeroMatrix['groups'][0]['rows'],null,'measure_id');
$check($zeroRows['m1']['total_cents'] === 0 && $zeroRows['m1']['occurrence_counts'][0] === 1 && $zeroRows['m1']['occurrence_counts'][1] === 0, 'Scheduled zero-price work remains distinguishable from a year without execution.');
$unconfirmed = $fixture();
$unconfirmed['elements'][0]['condition_verified'] = false;
$unconfirmedMatrix = OfficeMaintenanceYearMatrix::forPlan($unconfirmed,OfficeMaintenancePlan::build($unconfirmed),$building);
$check($unconfirmedMatrix['groups'][0]['rows'][0]['condition_score'] === null, 'An unconfirmed provisional score is not presented as confirmed.');
$empty = OfficeMaintenanceInput::defaults(2027);
$emptyMatrix = OfficeMaintenanceYearMatrix::forPlan($empty,OfficeMaintenancePlan::build($empty));
$check(count($emptyMatrix['years']) === 30 && $emptyMatrix['groups'][0]['rows'] === [] && $emptyMatrix['totals'] === array_fill(0,30,0), 'Saved empty plan keeps the complete year axis.');
$check(str_contains(implode(' ',$emptyMatrix['notes']),'bewijst niet'), 'Empty registered planning does not claim an absence of maintenance need.');

$d2 = $fixture(2030,3);
$d2['settings']['include_vat'] = false;
$d2['measures'][0]['first_year'] = $d2['measures'][0]['latest_year'] = 2032;
$d2['measures'][1]['first_year'] = $d2['measures'][1]['latest_year'] = 2031;
$d2['measures'][2]['cycle_years'] = 1;
$p2 = OfficeMaintenancePlan::build($d2);
$context = ['rows'=>[
    ['building'=>$building,'dossier'=>$d,'plan'=>$plan,'revision'=>7,'settings'=>$d['settings']],
    ['building'=>['id'=>20,'building_name'=>'Fictief complex B'],'dossier'=>$d2,'plan'=>$p2,'revision'=>2,'settings'=>$d2['settings']],
    ['building'=>['id'=>30,'building_name'=>'Ontbrekend dossier'],'dossier'=>$empty,'plan'=>OfficeMaintenancePlan::build($empty),'revision'=>0,'settings'=>$empty['settings']],
    ['building'=>['id'=>40,'building_name'=>'Ontbrekend scenario'],'dossier'=>$d2,'plan'=>null,'revision'=>3,'settings'=>$d2['settings']],
]];
$portfolio = OfficeMaintenanceYearMatrix::forPortfolio($context);
$check($portfolio['years'] === range(2027,2041), 'Portfolio uses one continuous year axis across building periods.');
$check($portfolio['amount_basis'] === 'including_vat' && $portfolio['include_vat'] && $portfolio['building_count'] === 4, 'Portfolio matrix declares common tax basis and all selected buildings.');
$check($portfolio['groups'][1]['original_include_vat'] === false && $portfolio['groups'][1]['include_vat'] === true, 'Original ex-VAT assumption remains explicit while matrix values normalize.');
$check($portfolio['groups'][1]['totals'][0] === null && $portfolio['groups'][1]['totals'][3] === 12100 && $portfolio['groups'][1]['totals'][6] === null, 'Years outside a building plan are unknown, not zero.');
$check($portfolio['groups'][2]['status'] === 'missing_dossier' && $portfolio['groups'][2]['total_cents'] === null && $portfolio['groups'][2]['totals'] === array_fill(0,15,null), 'Missing dossier has no fictional costs or coverage.');
$check($portfolio['groups'][3]['status'] === 'missing_scenario' && $portfolio['groups'][3]['total_cents'] === null, 'Missing scenario is separately identifiable.');
$check($portfolio['coverage_counts'][0] === 1 && $portfolio['coverage_counts'][3] === 2 && $portfolio['coverage_complete'] === array_fill(0,15,false), 'Partial portfolio coverage remains visible in each year.');
$inclusive = 0;
foreach ([$plan,$p2] as $p) foreach ($p['occurrences'] as $o) $inclusive += $o['indexed_cents']+$o['vat_cents'];
$check($portfolio['total_cents'] === $inclusive && $portfolio['total_cents'] === array_sum($portfolio['totals']), 'Portfolio matrix totals reconcile to existing occurrences inclusive VAT.');
foreach ($portfolio['groups'][1]['rows'] as $row) {
    $expected = array_fill(0,15,null);
    foreach ([3,4,5] as $i) $expected[$i] = 0;
    foreach ($p2['occurrences'] as $o) if ($o['measure_id'] === $row['measure_id']) $expected[$o['year']-2027] += $o['indexed_cents']+$o['vat_cents'];
    $check($row['cells'] === $expected, 'Mixed VAT portfolio retains every original execution year.');
}
$check($d2['settings']['include_vat'] === false && $p2['summary']['total_cents'] === 80000, 'Matrix read model never mutates source plan or assumptions.');
$ids = array_column(array_filter($portfolio['rows'],static fn(array $r):bool=>$r['type']==='measure'),'id');
$check(count($ids) === count(array_unique($ids)), 'Identical measure IDs in different buildings remain distinct matrix rows.');

$ga = $fixture(2027,2); $gb = $fixture(2031,2);
$gaps = OfficeMaintenanceYearMatrix::forPortfolio(['rows'=>[
    ['building'=>['id'=>1,'building_name'=>'A'],'dossier'=>$ga,'plan'=>OfficeMaintenancePlan::build($ga),'revision'=>1],
    ['building'=>['id'=>2,'building_name'=>'B'],'dossier'=>$gb,'plan'=>OfficeMaintenancePlan::build($gb),'revision'=>1],
]]);
$check($gaps['years'] === [2027,2028,2029,2030,2031,2032], 'Disjoint periods retain intervening year columns.');
$check($gaps['totals'] === [12100,0,null,null,12100,0], 'No building coverage produces null instead of an invented zero.');
$check($gaps['coverage_counts'] === [1,1,0,0,1,1], 'Coverage row distinguishes known empty and unknown years.');
$none = OfficeMaintenanceYearMatrix::forPortfolio(['rows'=>[$context['rows'][2],$context['rows'][3]]]);
$check($none['years'] === [] && $none['totals'] === [] && $none['total_cents'] === null, 'Entirely missing portfolio does not invent a plan horizon.');
$check(count($none['groups']) === 2 && count($none['rows']) === 5, 'Missing buildings remain renderable with unknown subtotals.');

// Matrix consumes the existing scenario result, even if its timings differ from first_year.
$spread = $fixture();
$spread['scenarios'][2]['year_shift'] = 1;
$spreadPlan = OfficeMaintenancePlan::build($spread,'spreiden');
$spreadMatrix = OfficeMaintenanceYearMatrix::forPlan($spread,$spreadPlan,$building);
$byMeasure = array_column($spreadMatrix['groups'][0]['rows'],null,'measure_id');
foreach ($spreadPlan['occurrences'] as $o) $check($byMeasure[$o['measure_id']]['occurrence_counts'][$o['year']-2027] > 0, 'Scenario execution remains in its existing year.');
$check($byMeasure['m1']['cells'][0] === 0 && $byMeasure['m1']['cells'][1] === 12100, 'Scenario matrix does not reset work to source first_year.');

// Every selected timeline retains empty boundary years and the existing execution lines.
$d = $fixture();
$windowPlan = OfficeMaintenancePlan::build($d,'basis',['year_from'=>2028,'year_to'=>2033]);
$window = OfficeMaintenanceYearMatrix::forPlan($d,$windowPlan,$building);
$check($window['years'] === range(2028,2033) && $window['totals'] === [0,24200,36300,0,12100,0], 'Building matrix displays exactly the inclusive selected timeline, including empty edges.');
$check($window['period'] === $windowPlan['period'] && $window['scope'] === ['year_from'=>2028,'year_to'=>2033], 'Selected period metadata survives into matrix rendering.');
$check($window['total_cents'] === $windowPlan['summary']['total_cents'] && $window['groups'][0]['total_cents'] === 72600, 'Period matrix subtotals reconcile only the selected years.');
$check($window['groups'][0]['period_start'] === 2027 && $window['groups'][0]['period_end'] === 2041, 'Building metadata retains its original computed period.');
$rows = array_column($window['groups'][0]['rows'],null,'measure_id');
$check($rows['m1']['cells'] === [0,0,0,0,12100,0] && $rows['m1']['occurrence_counts'] === [0,0,0,0,1,0], 'Repeating measure appears in its original selected execution year.');
$aWindow = OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'key','member_id'=>'a','year_from'=>2028,'year_to'=>2033]);
$bWindow = OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'key','member_id'=>'b','year_from'=>2028,'year_to'=>2033]);
$aMatrix = OfficeMaintenanceYearMatrix::forPlan($d,$aWindow,$building);
$bMatrix = OfficeMaintenanceYearMatrix::forPlan($d,$bWindow,$building);
foreach ($window['totals'] as $i=>$cost) $check($aMatrix['totals'][$i]+$bMatrix['totals'][$i] === $cost, 'Owner period matrices close to the same building timeline.');
$check($aMatrix['period']['label'] === '2028–2033' && $aMatrix['scope_labels']['member_id'] === 'Kostendrager A', 'A cost-share period preserves both readable selections.');
$emptyWindow = OfficeMaintenanceYearMatrix::forPlan($d,OfficeMaintenancePlan::build($d,'basis',['year_from'=>2028,'year_to'=>2028]),$building);
$check($emptyWindow['years'] === [2028] && $emptyWindow['totals'] === [0] && $emptyWindow['groups'][0]['rows'] === [], 'Known empty single-year timeline remains visible without manufacturing measure rows.');
$check($emptyWindow['coverage_complete'] === [true] && $emptyWindow['total_cents'] === 0, 'Empty execution within a calculated period remains a known zero.');

// Portfolio windows may extend beyond a building horizon but must never assert zero there.
$selectedContext = [...$context, 'year_from'=>2028, 'year_to'=>2034];
$selected = OfficeMaintenanceYearMatrix::forPortfolio($selectedContext);
$check($selected['years'] === range(2028,2034), 'Portfolio chooses the exact explicit axis instead of the combined building extent.');
$check($selected['period'] === ['from'=>2028,'to'=>2034,'years'=>7,'filtered'=>true,'label'=>'2028–2034'], 'Portfolio period is explicit and inclusive.');
$check($selected['groups'][1]['totals'] === [null,null,12100,36300,48400,null,null], 'Mixed-VAT building preserves inclusive costs and unknown years around its horizon.');
$check($selected['groups'][2]['totals'] === array_fill(0,7,null) && $selected['groups'][3]['totals'] === array_fill(0,7,null), 'Missing dossier and scenario retain unknown cells throughout a selected period.');
$expected = 0;
foreach ([$plan,$p2] as $sourcePlan) foreach ($sourcePlan['occurrences'] as $occurrence) if ($occurrence['year'] >= 2028 && $occurrence['year'] <= 2034) $expected += $occurrence['indexed_cents']+$occurrence['vat_cents'];
$check($selected['total_cents'] === $expected, 'Portfolio period totals derive from existing occurrences without VAT-triggered replanning.');
$check($selected['coverage_counts'] === [1,1,2,2,2,1,1] && $selected['coverage_complete'] === array_fill(0,7,false), 'Portfolio coverage is recalculated only for selected year columns.');
$outside = OfficeMaintenanceYearMatrix::forPortfolio([...$context, 'year_from'=>2060, 'year_to'=>2062]);
$check($outside['years'] === [2060,2061,2062] && $outside['totals'] === [null,null,null] && $outside['total_cents'] === null, 'Entirely outside portfolio window is unknown rather than an invented zero-cost plan.');
foreach ($outside['groups'] as $group) $check($group['total_cents'] === null && $group['totals'] === [null,null,null] && $group['rows'] === [], 'Each building outside the selected window has an unknown subtotal.');
$explicitMissing = OfficeMaintenanceYearMatrix::forPortfolio(['rows'=>[$context['rows'][2],$context['rows'][3]], 'year_from'=>2030, 'year_to'=>2034]);
$check($explicitMissing['years'] === range(2030,2034) && $explicitMissing['total_cents'] === null && $explicitMissing['coverage_counts'] === [0,0,0,0,0], 'A chosen axis for an entirely missing portfolio displays no inferred coverage.');
$sixtyWindow = OfficeMaintenanceYearMatrix::forPortfolio([...$context, 'year_from'=>'2027', 'year_to'=>'2086']);
$check(count($sixtyWindow['years']) === 60 && $sixtyWindow['years'][59] === 2086 && $sixtyWindow['totals'][59] === null, 'Sixty-year selection retains unknown tail years.');
foreach ([
    ['year_from'=>2028], ['year_to'=>2030], ['year_from'=>2030,'year_to'=>2028],
    ['year_from'=>2027,'year_to'=>2087], ['year_from'=>'02028','year_to'=>2030],
    ['year_from'=>'2.028e3','year_to'=>2030], ['year_from'=>2028.0,'year_to'=>2030],
    ['year'=>2029,'year_from'=>2028,'year_to'=>2030],
] as $invalidPeriod) {
    $rejected = false;
    try { OfficeMaintenanceYearMatrix::forPortfolio([...$context, ...$invalidPeriod]); }
    catch (InvalidArgumentException $exception) { $rejected = true; }
    $check($rejected, 'Matrix rejects an ambiguous or malformed chosen period: '.json_encode($invalidPeriod));
}

// The display step is metadata only; factors and allocated cents come from the existing plan.
$factored = $fixture();
$factored['cost_factors'] = [
    ['id'=>'plan-factor','name'=>'Bereikbaarheid','scope'=>'plan','target_id'=>null,'factor_bps'=>11500,'enabled'=>true,'notes'=>'Fictieve onderbouwing'],
    ['id'=>'measure-factor','name'=>'Werkvoorbereiding','scope'=>'measure','target_id'=>'m1','factor_bps'=>11000,'enabled'=>true,'notes'=>'Alleen cyclisch schilderwerk'],
];
$factoredPlan = OfficeMaintenancePlan::build($factored);
$factoredMatrix = OfficeMaintenanceYearMatrix::forPlan($factored,$factoredPlan,$building);
$factoredRows = array_column($factoredMatrix['groups'][0]['rows'],null,'measure_id');
$check($factoredRows['m1']['cells'][0] === 15307 && $factoredRows['m1']['cells'][5] === 15307, 'Matrix retains the exact VAT-inclusive factored cost at each existing cycle.');
foreach ([1,100,1000] as $rounding) {
    $roundedDossier = $factored;
    $roundedDossier['settings']['estimate_rounding_euros'] = $rounding;
    $roundedPlan = OfficeMaintenancePlan::build($roundedDossier);
    $roundedMatrix = OfficeMaintenanceYearMatrix::forPlan($roundedDossier,$roundedPlan,$building);
    $check($roundedMatrix['estimate_rounding_euros'] === $rounding, 'Building matrix carries the selected estimate display step.');
    $check($roundedMatrix['totals'] === $factoredMatrix['totals'] && $roundedMatrix['groups'][0]['rows'] === $factoredMatrix['groups'][0]['rows'], 'Display rounding leaves every measure, cycle, annual total and exact cell unchanged.');
}
$roundedPortfolio = OfficeMaintenanceYearMatrix::forPortfolio([...$context,'estimate_rounding_euros'=>1000]);
$check($roundedPortfolio['estimate_rounding_euros'] === 1000 && $roundedPortfolio['totals'] === $portfolio['totals'] && $roundedPortfolio['coverage_counts'] === $portfolio['coverage_counts'], 'Portfolio display rounding preserves exact inclusive costs and unknown-year coverage.');

echo 'OFFICE_MAINTENANCE_YEAR_MATRIX_PASS checks='.$checks.PHP_EOL;
