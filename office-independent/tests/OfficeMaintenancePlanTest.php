<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePlan.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceActions.php';

use Brebo\Office\Maintenance\OfficeMaintenanceActions;
use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenancePlan;

$checks = 0;
function mjopExpect(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) throw new RuntimeException($message);
}
function mjopInvalid(callable $fn, string $message): void
{
    try { $fn(); } catch (InvalidArgumentException $exception) { mjopExpect(true, $message); return; }
    throw new RuntimeException('Expected validation failure: '.$message);
}
function mjopFixture(): array
{
    $d = OfficeMaintenanceInput::defaults(2027);
    $d['settings'] = array_replace($d['settings'], ['horizon'=>3, 'include_vat'=>false, 'unit_count'=>10, 'area_m2'=>100]);
    $d['elements'] = [['id'=>'e1', 'code'=>'31-01', 'name'=>'Gevelkozijnen', 'zone'=>'Oost', 'discipline'=>'Bouwkundig',
        'quantity'=>10, 'unit'=>'m2', 'condition_score'=>4, 'condition_verified'=>true,
        'inspection_coverage'=>'inspected', 'inspection_date'=>'2026-12-09', 'inspector'=>'Testinspecteur',
        'norm_reference'=>'Handmatig beoordeeld; NEN 2767-1+C1:2019; testbevinding', 'replacement_cost_cents'=>100000]];
    $d['defects'] = [['id'=>'d1', 'element_id'=>'e1', 'code'=>'EIGEN-01', 'description'=>'Verflaag beschadigd',
        'severity'=>'serieus', 'intensity'=>'gevorderd', 'extent_percent'=>20, 'risk'=>'high', 'latest_year'=>2029]];
    $d['allocation_keys'] = [['id'=>'k1', 'name'=>'Breukdelen', 'members'=>[
        ['id'=>'a', 'name'=>'Eigenaar A', 'weight'=>60], ['id'=>'b', 'name'=>'Eigenaar B', 'weight'=>40]]]];
    $d['measures'] = [['id'=>'m1', 'element_id'=>'e1', 'defect_id'=>'d1', 'description'=>'Herstel schilderwerk',
        'quantity'=>1, 'unit'=>'post', 'unit_cost_cents'=>100000, 'vat_bps'=>2100, 'first_year'=>2027,
        'latest_year'=>2029, 'source'=>'Offerte testleverancier', 'allocation_key_id'=>'k1']];
    return $d;
}

$d = mjopFixture();
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['summary']['total_cents'] === 100000, 'Exact zero-indexation total.');
mjopExpect($plan['summary']['total_base_cents'] === 100000, 'Base amount shares VAT basis.');
mjopExpect($plan['summary']['average_annual_cents'] === 33333, 'Average cost across entire horizon.');
mjopExpect($plan['summary']['average_per_unit_cents'] === 3333, 'Average cost per unit per year.');
mjopExpect($plan['summary']['average_per_m2_cents'] === 333, 'Average cost per square metre per year.');
mjopExpect($plan['summary']['required_annual_contribution_cents'] === 100000, 'Funding requires the first-year cost, not terminal average.');
mjopExpect($plan['summary']['present_value_cents'] === 100000, 'Zero discount value.');
mjopExpect($plan['years'][0]['closing_balance_cents'] === -100000, 'Negative reserve must remain visible.');
mjopExpect($plan['summary']['funding_gap_cents'] === 100000, 'Worst annual shortage.');
mjopExpect(array_column($plan['allocations'], 'cents') === [60000,40000], '60/40 exact allocation.');
mjopExpect($plan['condition']['distribution'][4] === 1 && $plan['condition']['unassessed_count'] === 0, 'Verified condition distribution.');
mjopExpect(str_contains($plan['condition']['label'], 'geen geaggregeerde NEN'), 'Management average must not claim NEN aggregation.');

$d['settings']['include_vat'] = true;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['summary']['total_cents'] === 121000 && $plan['summary']['total_base_cents'] === 121000, 'VAT inclusive total and base.');
mjopExpect($plan['occurrences'][0]['indexed_cents'] === 100000 && $plan['occurrences'][0]['vat_cents'] === 21000, 'Separate VAT evidence.');

$d = mjopFixture();
$d['settings']['price_year'] = 2026;
$d['settings']['indexation_bps'] = 1000;
$d['settings']['discount_bps'] = 1000;
$d['measures'][0]['first_year'] = 2028;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['summary']['total_cents'] === 121000, 'Indexation applied once from explicit price year.');
mjopExpect($plan['summary']['present_value_cents'] === 100000, 'Year-end cash flow discounted to start-year beginning.');
mjopExpect($plan['summary']['required_annual_contribution_cents'] === 60500, 'Equal deposits must cover second-year demand.');

$d = mjopFixture();
$d['settings']['opening_balance_cents'] = 100000;
$d['settings']['interest_bps'] = 1000;
$d['settings']['annual_contribution_cents'] = 10000;
$d['settings']['contribution_growth_bps'] = 1000;
$d['measures'][0]['first_year'] = 2029;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect(array_column($plan['years'], 'interest_cents') === [10000,12000,14300], 'Interest only on opening reserve.');
mjopExpect(array_column($plan['years'], 'contribution_cents') === [10000,11000,12100], 'Indexed annual contributions.');
mjopExpect($plan['summary']['closing_balance_cents'] === 69400, 'Capitalization annual sequence.');
mjopExpect($plan['summary']['required_annual_contribution_cents'] === 0, 'Existing reserve and interest can fully fund work.');

$d = mjopFixture();
$d['settings']['minimum_balance_cents'] = 5000;
$d['settings']['annual_contribution_cents'] = 105000;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['summary']['required_annual_contribution_cents'] === 105000, 'Minimum annual closing reserve included.');
mjopExpect($plan['summary']['funding_gap_cents'] === 0, 'Opening minimum does not falsely override year-end convention.');
$d['settings']['interest_bps'] = -1000;
$d['settings']['opening_balance_cents'] = 100000;
$d['settings']['annual_contribution_cents'] = 0;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['years'][0]['interest_cents'] === -10000 && $plan['years'][0]['closing_balance_cents'] === -10000, 'Negative rate is consistently applied.');
mjopExpect($plan['summary']['required_annual_contribution_cents'] === 15000, 'First-year funding remains binding under negative rate.');

$d = mjopFixture();
$d['measures'][0]['unit_cost_cents'] = 1;
$d['measures'][0]['cycle_years'] = 1;
$d['allocation_keys'][0]['members'] = [
    ['id'=>'a', 'name'=>'A', 'weight'=>1], ['id'=>'b', 'name'=>'B', 'weight'=>1], ['id'=>'c', 'name'=>'C', 'weight'=>1]];
$plan = OfficeMaintenancePlan::build($d);
mjopExpect(count($plan['occurrences']) === 3 && $plan['summary']['total_cents'] === 3, 'Repeated cycles included per year.');
foreach ($plan['occurrences'] as $occurrence) mjopExpect(array_sum(array_column($occurrence['allocations'], 'cents')) === 1, 'Rest cents close per occurrence.');
mjopExpect(array_column($plan['allocations'], 'cents') === [3,0,0], 'Deterministic rest-cent tie order.');

$d = mjopFixture();
$d['measures'][0]['allocation_key_id'] = null;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['unallocated_cents'] === 100000 && $plan['allocations'] === [], 'Missing allocation never silently assumes equal shares.');

$d = mjopFixture();
$d['measures'][0]['first_year'] = 2029;
$basis = OfficeMaintenancePlan::build($d, 'basis');
$risk = OfficeMaintenancePlan::build($d, 'risico');
mjopExpect($basis['summary']['peak_year'] === 2029 && $risk['summary']['peak_year'] === 2028, 'Risk-first policy changes timing within deadlines.');
$d['defects'][0]['risk'] = 'critical';
$d['scenarios'][2]['measure_overrides'] = [['measure_id'=>'m1', 'year'=>2029, 'enabled'=>false, 'cost_factor_bps'=>10000]];
$critical = OfficeMaintenancePlan::build($d, 'spreiden');
mjopExpect($critical['summary']['peak_year'] === 2027 && count($critical['occurrences']) === 1, 'Critical work cannot be hidden or delayed.');
mjopExpect(in_array('mandatory_retained', array_column($critical['warnings'], 'code'), true), 'Protected exclusion visibly reported.');

$d = mjopFixture();
$d['measures'][0]['mandatory'] = true;
$d['scenarios'][2]['annual_budget_cents'] = 10000;
$d['scenarios'][2]['year_shift'] = 10;
$plan = OfficeMaintenancePlan::build($d, 'spreiden');
mjopExpect($plan['summary']['peak_year'] === 2027 && $plan['years'][0]['budget_excess_cents'] === 90000, 'Mandatory work remains despite budget.');

$d = mjopFixture();
$d['scenarios'][2]['annual_budget_cents'] = 100000;
$d['scenarios'][2]['year_shift'] = 0;
$d['measures'][] = array_replace($d['measures'][0], ['id'=>'m2', 'defect_id'=>null]);
$plan = OfficeMaintenancePlan::build($d, 'spreiden');
mjopExpect(array_column($plan['years'], 'total_cents') === [100000,100000,0], 'Flexible work fits available annual budget.');

$d = mjopFixture();
$d['measures'][0]['kind'] = 'verbetering';
$d['measures'][0]['first_year'] = 2029;
$plan = OfficeMaintenancePlan::build($d, 'duurzaam');
mjopExpect($plan['summary']['peak_year'] === 2027 && $plan['summary']['total_cents'] === 100000, 'Improvement scenario advances explicit work without invented savings.');
$comparison = OfficeMaintenancePlan::compare($d);
mjopExpect(count($comparison) === 4 && $comparison[0]['id'] === 'basis', 'All scenarios can be compared on the same input.');

$d = mjopFixture();
$d['settings']['opening_balance_cents'] = 200000;
$partial = OfficeMaintenancePlan::build($d, 'basis', ['zone'=>'Oost']);
mjopExpect($partial['summary']['total_cents'] === 100000 && $partial['fund_scope'] === 'partial_costs_only', 'Scoped costs retained.');
mjopExpect($partial['years'][0]['opening_balance_cents'] === null && $partial['summary']['required_annual_contribution_cents'] === null, 'Whole-building reserve never attributed to a selected element.');
mjopExpect($partial['years'][0]['budget_excess_cents'] === null, 'Whole-building budget not attributed to selected part.');
$empty = OfficeMaintenancePlan::build($d, 'basis', ['discipline'=>'Installaties']);
mjopExpect($empty['summary']['total_cents'] === 0 && $empty['condition']['element_count'] === 0, 'Scope excludes unrelated elements.');
$singleYear = OfficeMaintenancePlan::build($d, 'basis', ['year'=>2028]);
mjopExpect(count($singleYear['years']) === 1 && $singleYear['summary']['total_cents'] === 0, 'Year-level report scoped exactly.');

$d = mjopFixture();
$d['measures'][0]['first_year'] = 2032;
$d['measures'][0]['latest_year'] = 2032;
$d['defects'][0]['latest_year'] = 2032;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['summary']['total_cents'] === 0 && count($plan['excluded_occurrences']) === 1, 'Outside-horizon costs explicitly retained as exclusions.');
$d['measures'][0]['first_year'] = 2025;
$d['measures'][0]['latest_year'] = 2025;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['summary']['peak_year'] === 2027 && in_array('overdue', array_column($plan['warnings'], 'code'), true), 'Backlog is visible in first plan year.');

$d = mjopFixture();
$d['elements'][0]['condition_verified'] = false;
$d['elements'][0]['condition_score'] = null;
$d['elements'][0]['inspection_coverage'] = 'not_inspected';
$plan = OfficeMaintenancePlan::build($d);
mjopExpect($plan['condition']['assessed_count'] === 0 && $plan['condition']['unassessed_count'] === 1, 'Uninspected does not become condition 1.');
mjopExpect($plan['condition']['management_weighted_indicator'] === null, 'No phantom average on missing inspection.');

$d = mjopFixture();
$d['defects'] = [];
$d['measures'][0]['defect_id'] = null;
$plan = OfficeMaintenancePlan::build($d);
mjopExpect(in_array('condition_without_defects', array_column($plan['warnings'], 'code'), true), 'Non-perfect condition without recorded defects remains visibly incomplete.');

$d = mjopFixture();
$d['elements'][0]['condition_score'] = 7;
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Score outside 1..6.');
$d = mjopFixture();
$d['elements'][0]['inspection_coverage'] = 'not_inspected';
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Uninspected score rejected.');
$d = mjopFixture();
$d['elements'][0]['inspection_coverage'] = 'partial';
$d['elements'][0]['remarks'] = 'Dakvlak niet bereikbaar';
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Partial inspection cannot be marked fully verified.');
$d['elements'][0]['condition_verified'] = false;
mjopExpect(OfficeMaintenanceInput::validate($d)['elements'][0]['condition_score'] === 4, 'Unconfirmed provisional partial score can be retained.');
$d = mjopFixture();
$d['elements'][0]['norm_reference'] = '';
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Verified score needs traceable source.');
$d = mjopFixture();
$d['elements'][0]['inspection_date'] = '2026-02-31';
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Invalid calendar date.');
$d = mjopFixture();
$d['measures'][0]['element_id'] = 'missing';
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Unknown element reference.');
$d = mjopFixture();
$d['elements'][] = array_replace($d['elements'][0], ['id'=>'e2', 'code'=>'32-01']);
$d['measures'][0]['element_id'] = 'e2';
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Defect belongs to different element.');
$d = mjopFixture();
$d['measures'][0]['allocation_key_id'] = 'unknown';
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Unknown allocation key.');
$d = mjopFixture();
$d['elements'][] = array_replace($d['elements'][0], ['id'=>'e2']);
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Duplicate element codes.');
$d = mjopFixture();
$d['measures'][] = $d['measures'][0];
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Duplicate measure keys.');
$d = mjopFixture();
$d['allocation_keys'][0]['members'][0]['weight'] = 0;
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Zero allocation weight.');
$d = mjopFixture();
$d['measures'][0]['quantity'] = NAN;
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Non-finite quantities.');
$d = mjopFixture();
$d['defects'][0]['observed_quantity'] = 2;
$d['defects'][0]['reference_quantity'] = 10;
mjopExpect(OfficeMaintenanceInput::validate($d)['defects'][0]['extent_percent'] === 20.0, 'Extent denominator can be recorded.');
$d['defects'][0]['extent_percent'] = 30;
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Extent quantity mismatch.');
$d = mjopFixture();
$d['settings']['horizon'] = 61;
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($d), 'Unbounded horizon.');
$d = mjopFixture();
mjopInvalid(fn()=>OfficeMaintenancePlan::build($d, 'basis', ['year'=>2032]), 'Scope year outside horizon.');
mjopInvalid(fn()=>OfficeMaintenancePlan::build($d, 'basis', ['operator_id'=>'someone']), 'Unknown scope fields.');

// Every cost carrier's yearly amount must reconcile to the same full-building schedule.
$d = mjopFixture();
$d['settings']['include_vat'] = true;
$d['settings']['indexation_bps'] = 235;
$d['settings']['price_year'] = 2026;
$d['measures'][0]['unit_cost_cents'] = 101;
$d['measures'][0]['cycle_years'] = 1;
$d['allocation_keys'][0]['members'] = [
    ['id'=>'a','name'=>'Kostendrager A','weight'=>1],
    ['id'=>'b','name'=>'Kostendrager B','weight'=>1],
    ['id'=>'c','name'=>'Kostendrager C','weight'=>1],
];
$full = OfficeMaintenancePlan::build($d);
mjopExpect(count($full['allocation_years']) === 9, 'Allocation planning contains three carriers in each of three years.');
foreach ($full['years'] as $year) {
    $allocated = array_filter($full['allocation_years'], static fn(array $r):bool=>$r['year'] === $year['year']);
    mjopExpect(array_sum(array_column($allocated,'cents')) === $year['total_cents'], 'Each year closes to its allocated total.');
}
$members = [];
foreach (['a','b','c'] as $member) {
    $part = OfficeMaintenancePlan::build($d, 'basis', ['allocation_key_id'=>'k1','member_id'=>$member]);
    $members[] = $part;
    mjopExpect($part['scope_labels']['allocation_key_id'] === 'Breukdelen' && $part['scope_labels']['member_id'] === 'Kostendrager '.strtoupper($member), 'Report exposes readable allocation labels.');
    mjopExpect(count($part['allocation_years']) === 3 && $part['unallocated_cents'] === 0, 'Cost-carrier report includes only that carrier.');
    mjopExpect($part['summary']['average_per_unit_cents'] === null && $part['summary']['average_per_m2_cents'] === null, 'Cost share is not divided by full-building denominators.');
    mjopExpect($part['summary']['required_annual_contribution_cents'] === null && $part['years'][0]['budget_excess_cents'] === null, 'No full building fund or budget assigned to carrier.');
    mjopExpect($part['condition']['element_count'] === 1 && $part['selected_element_ids'] === ['e1'], 'Condition context identifies relevant selected elements.');
    foreach ($part['occurrences'] as $i=>$occurrence) {
        mjopExpect($occurrence['year'] === $full['occurrences'][$i]['year'], 'Cost-carrier scope preserves execution year.');
        mjopExpect($occurrence['total_cents'] === $occurrence['indexed_cents'] + $occurrence['vat_cents'], 'Carrier gross equals net plus VAT exactly.');
        mjopExpect($occurrence['cost_scope'] === 'member_share' && $occurrence['whole_measure_total_cents'] === $full['occurrences'][$i]['total_cents'], 'Scoped measure retains evidence of full amount.');
    }
}
foreach ($full['years'] as $i=>$year) foreach (['base_cents','indexed_cents','vat_cents','total_cents'] as $field) {
    $sum = 0;
    foreach ($members as $part) $sum += $part['years'][$i][$field];
    mjopExpect($sum === $year[$field], 'Carrier '.$field.' closes back to full plan each year.');
}
$keyPlan = OfficeMaintenancePlan::build($d, 'basis', ['allocation_key_id'=>'k1']);
mjopExpect($keyPlan['summary']['total_cents'] === $full['summary']['total_cents'], 'Whole allocation-key scope includes all its carrier shares.');
$yearPart = OfficeMaintenancePlan::build($d, 'basis', ['allocation_key_id'=>'k1','member_id'=>'a','year'=>2028]);
mjopExpect(count($yearPart['allocation_years']) === 1 && count($yearPart['occurrences']) === 1, 'Year and cost-carrier filters compose.');
mjopInvalid(fn()=>OfficeMaintenancePlan::build($d,'basis',['member_id'=>'a']), 'Carrier scope requires an explicit key.');
mjopInvalid(fn()=>OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'unknown']), 'Unknown allocation key rejected.');
mjopInvalid(fn()=>OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'k1','member_id'=>'unknown']), 'Unknown carrier rejected.');

// Full-budget planning happens before allocation filters; other work still consumes its budget.
$d = mjopFixture();
$d['scenarios'][2]['annual_budget_cents'] = 100000;
$d['scenarios'][2]['year_shift'] = 0;
$d['allocation_keys'][] = ['id'=>'k2','name'=>'Installatiesleutel','members'=>[['id'=>'x','name'=>'Kostendrager X','weight'=>1]]];
$d['elements'][] = array_replace($d['elements'][0],['id'=>'e2','code'=>'52-01','name'=>'Installatie']);
$d['measures'][] = array_replace($d['measures'][0],['id'=>'m2','element_id'=>'e2','defect_id'=>null,'allocation_key_id'=>'k2']);
$full = OfficeMaintenancePlan::build($d,'spreiden');
$part = OfficeMaintenancePlan::build($d,'spreiden',['allocation_key_id'=>'k2','member_id'=>'x']);
mjopExpect(count($part['occurrences']) === 1 && $part['occurrences'][0]['measure_id'] === 'm2' && $part['occurrences'][0]['year'] === 2028, 'Key filter preserves global budget scheduling.');
mjopExpect($part['condition']['element_count'] === 1 && $part['selected_element_ids'] === ['e2'], 'Different-key element excluded from condition context.');
$d['measures'][] = array_replace($d['measures'][0],['id'=>'m3','defect_id'=>null,'allocation_key_id'=>null]);
$d['measures'][] = array_replace($d['measures'][0],['id'=>'m4','defect_id'=>null,'allocation_key_id'=>'k2']);
$keyPlan = OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'k1']);
mjopExpect(count($keyPlan['occurrences']) === 1 && $keyPlan['summary']['total_cents'] === 100000 && $keyPlan['unallocated_cents'] === 0, 'Key selection excludes unassigned and other-key measures on the same element.');

// Largest-remainder totals are not always monotonic per carrier (Hamilton paradox).
// VAT must never become negative when net and gross differ by a single cent.
$d = mjopFixture();
$d['settings']['include_vat'] = true;
$d['measures'][0]['unit_cost_cents'] = 25;
$d['measures'][0]['vat_bps'] = 400;
$d['allocation_keys'][0]['members'] = [];
foreach ([1500,1500,900,500,500,200] as $i=>$weight) $d['allocation_keys'][0]['members'][] = ['id'=>'p'.$i,'name'=>'Aandeel '.$i,'weight'=>$weight];
$full = OfficeMaintenancePlan::build($d);
$parts = [];
foreach ($d['allocation_keys'][0]['members'] as $member) {
    $part = OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'k1','member_id'=>$member['id']]);
    $parts[] = $part['occurrences'][0];
    mjopExpect($part['occurrences'][0]['vat_cents'] >= 0, 'Gross-bounded allocation prevents negative carrier VAT.');
}
mjopExpect(array_sum(array_column($parts,'indexed_cents')) === 25 && array_sum(array_column($parts,'vat_cents')) === 1 && array_sum(array_column($parts,'total_cents')) === 26, 'Constrained rounding conserves all three components.');
$d['settings']['include_vat'] = false;
$part = OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'k1','member_id'=>'p0']);
mjopExpect($part['occurrences'][0]['total_cents'] === $part['occurrences'][0]['indexed_cents'], 'Ex-VAT carrier report does not charge VAT in total.');

// Selecting a later period must retain earlier budget decisions and every repetition's timing.
$d = mjopFixture();
$d['settings'] = array_replace($d['settings'], ['horizon'=>8, 'opening_balance_cents'=>500000,
    'annual_contribution_cents'=>10000, 'interest_bps'=>1000, 'discount_bps'=>1000]);
$d['scenarios'][2]['annual_budget_cents'] = 100000;
$d['scenarios'][2]['year_shift'] = 0;
$d['measures'][0]['cycle_years'] = 3;
$d['measures'][] = array_replace($d['measures'][0], ['id'=>'m2', 'defect_id'=>null, 'description'=>'Tweede cyclische maatregel']);
$unchanged = serialize($d);
$full = OfficeMaintenancePlan::build($d, 'spreiden');
$window = OfficeMaintenancePlan::build($d, 'spreiden', ['year_from'=>'2029', 'year_to'=>'2032']);
$expected = array_values(array_filter($full['occurrences'], static fn(array $o):bool=>$o['year'] >= 2029 && $o['year'] <= 2032));
mjopExpect($window['occurrences'] === $expected, 'Period view preserves all full-horizon occurrence fields and earlier budget decisions.');
mjopExpect(array_column($window['occurrences'],'year') === [2030,2031], 'Repeated work keeps the execution cadence set before the selected period.');
mjopExpect(array_column($window['years'],'year') === [2029,2030,2031,2032], 'Period includes both bounds and empty intervening years.');
mjopExpect(array_column($window['years'],'total_cents') === [0,100000,100000,0], 'Only selected execution years contribute costs.');
mjopExpect($window['summary']['total_cents'] === 200000 && $window['summary']['average_annual_cents'] === 50000, 'Average divides by all four selected years, including empty years.');
mjopExpect($window['summary']['average_per_unit_cents'] === 5000 && $window['summary']['average_per_m2_cents'] === 500, 'Annual building denominator averages use the selected period.');
mjopExpect($window['period'] === ['from'=>2029,'to'=>2032,'years'=>4,'filtered'=>true,'label'=>'2029–2032'], 'Period metadata identifies a canonical explicit reporting window.');
mjopExpect($full['period'] === ['from'=>2027,'to'=>2034,'years'=>8,'filtered'=>false,'label'=>'2027–2034'], 'Full-plan metadata identifies original unfiltered horizon.');
mjopExpect($window['settings'] === $full['settings'] && serialize($d) === $unchanged, 'Reporting never rewrites the dossier, price year or original planning horizon.');
mjopExpect($window['fund_scope'] === 'partial_costs_only' && $window['summary']['required_annual_contribution_cents'] === null && $window['summary']['closing_balance_cents'] === null, 'A later cost period cannot reset or inherit a full building reserve.');
foreach (['opening_balance_cents','closing_balance_cents','contribution_cents','interest_cents'] as $field) mjopExpect(array_column($window['years'],$field) === [null,null,null,null], 'Period '.$field.' has no inferred capitalization.');
mjopExpect(in_array('period_filter',array_column($window['warnings'],'code'),true) && str_contains(implode(' ',array_column($window['warnings'],'message')),'2029–2032'), 'Signals state the chosen period explicitly.');
$discounted = (int)round(100000/(1.1**4)+100000/(1.1**5));
mjopExpect($window['summary']['present_value_cents'] === $discounted, 'Period present value retains the original start-year valuation date.');
$one = OfficeMaintenancePlan::build($d,'spreiden',['year'=>2030]);
$oneRange = OfficeMaintenancePlan::build($d,'spreiden',['year_from'=>2030,'year_to'=>2030]);
mjopExpect($one['years'] === $oneRange['years'] && $one['occurrences'] === $oneRange['occurrences'] && $one['summary'] === $oneRange['summary'], 'Existing exact-year scope remains equivalent to a one-year period.');
mjopExpect($oneRange['period']['label'] === '2030' && $oneRange['summary']['horizon_years'] === 1, 'Single-year period has one denominator year.');
$emptyRange = OfficeMaintenancePlan::build($d,'spreiden',['year_from'=>2029,'year_to'=>2029]);
mjopExpect($emptyRange['summary']['total_cents'] === 0 && $emptyRange['occurrences'] === [] && count($emptyRange['years']) === 1, 'Known period with no execution remains a complete zero-cost year.');
$carrierA = OfficeMaintenancePlan::build($d,'spreiden',['allocation_key_id'=>'k1','member_id'=>'a','year_from'=>2029,'year_to'=>2032]);
$carrierB = OfficeMaintenancePlan::build($d,'spreiden',['allocation_key_id'=>'k1','member_id'=>'b','year_from'=>2029,'year_to'=>2032]);
foreach ($window['years'] as $i=>$year) mjopExpect($carrierA['years'][$i]['total_cents']+$carrierB['years'][$i]['total_cents'] === $year['total_cents'], 'Owner shares close inside every selected year.');
mjopExpect(array_sum(array_column($window['allocation_years'],'cents')) === $window['summary']['total_cents'] && array_column($window['allocation_years'],'year') === [2030,2030,2031,2031], 'Yearly allocation output follows the selected window only.');
$comparisons = OfficeMaintenancePlan::compare($d,['year_from'=>2029,'year_to'=>2032]);
foreach ($comparisons as $comparison) mjopExpect($comparison['summary']['horizon_years'] === 4 && $comparison['summary']['required_annual_contribution_cents'] === null, 'Scenario comparisons use the same selected years and safe reserve scope.');

// Request and engine boundaries reject ambiguous, noncanonical and out-of-range periods.
foreach ([
    ['year_from'=>2028], ['year_to'=>2029], ['year_from'=>2029,'year_to'=>2028],
    ['year'=>2028,'year_from'=>2028,'year_to'=>2029],
    ['year_from'=>'02028','year_to'=>2029], ['year_from'=>'2.028e3','year_to'=>2029],
    ['year_from'=>'2028.0','year_to'=>2029], ['year_from'=>' 2028','year_to'=>2029],
    ['year_from'=>2028.0,'year_to'=>2029], ['year_from'=>true,'year_to'=>2029],
    ['year_from'=>['2028'],'year_to'=>2029], ['year_from'=>'NaN','year_to'=>2029],
] as $invalidScope) {
    mjopInvalid(fn()=>OfficeMaintenancePlan::build($d,'basis',$invalidScope), 'Engine rejects malformed period '.json_encode($invalidScope));
    mjopInvalid(fn()=>OfficeMaintenanceActions::scope($invalidScope), 'Request boundary rejects malformed period '.json_encode($invalidScope));
}
mjopInvalid(fn()=>OfficeMaintenancePlan::build($d,'basis',['year_from'=>2026,'year_to'=>2028]), 'Period starting before the building horizon is rejected rather than clipped.');
mjopInvalid(fn()=>OfficeMaintenancePlan::build($d,'basis',['year_from'=>2033,'year_to'=>2035]), 'Period ending after the building horizon is rejected rather than clipped.');
mjopInvalid(fn()=>OfficeMaintenanceActions::scope(['year_from'=>2027,'year_to'=>2087]), 'Request boundary rejects periods exceeding sixty inclusive years.');
mjopExpect(OfficeMaintenanceActions::scope(['year_from'=>'2028','year_to'=>'2030','zone'=>' Oost ']) === ['year_from'=>2028,'year_to'=>2030,'zone'=>'Oost'], 'Request boundary converts canonical year fields and preserves other filters.');
mjopExpect(OfficeMaintenanceActions::scope(['year_from'=>'','year_to'=>'']) === [], 'Empty date controls choose the full horizon.');
mjopExpect(OfficeMaintenanceActions::scope(['year'=>'2028']) === ['year'=>2028], 'Existing canonical single-year request remains supported.');
$sixty = mjopFixture();
$sixty['settings']['horizon'] = 60;
$sixtyPlan = OfficeMaintenancePlan::build($sixty,'basis',['year_from'=>2027,'year_to'=>2086]);
mjopExpect(count($sixtyPlan['years']) === 60 && $sixtyPlan['period']['to'] === 2086, 'The sixty-year inclusive boundary is accepted.');

// Explicit factors are additive input; older dossiers keep their exact calculation.
$legacy = mjopFixture();
unset($legacy['cost_factors']);
$legacyPlan = OfficeMaintenancePlan::build($legacy);
$legacy['cost_factors'] = [];
mjopExpect(OfficeMaintenanceInput::defaults(2027)['cost_factors'] === [], 'New dossiers have no implicit costs factors.');
mjopExpect(OfficeMaintenanceInput::validate(array_diff_key($legacy,['cost_factors'=>true]))['cost_factors'] === [], 'Missing factors in historical inputs normalize to an empty list.');
mjopExpect(OfficeMaintenancePlan::build($legacy) === $legacyPlan, 'Absent and explicitly empty factors preserve every result.');

$factorFixture = mjopFixture();
$factorFixture['measures'][0]['unit_cost_cents'] = 1000000;
$factorFixture['cost_factors'] = [
    ['id'=>'f-plan','name'=>'Bereikbaarheid','scope'=>'plan','target_id'=>null,'factor_bps'=>11500,'enabled'=>true,'notes'=>'Fictieve ramingstoelichting'],
    ['id'=>'f-measure','name'=>'Werkhoogte','scope'=>'measure','target_id'=>'m1','factor_bps'=>11000,'enabled'=>true,'notes'=>''],
];
$factored = OfficeMaintenancePlan::build($factorFixture);
$occurrence = $factored['occurrences'][0];
mjopExpect($factored['summary']['total_cents'] === 1265000, 'EUR 10,000 times 1.15 times 1.10 equals EUR 12,650 at price level.');
mjopExpect($occurrence['base_before_factors_cents'] === 1000000 && $occurrence['base_ex_vat_cents'] === 1265000, 'Before/after factor bases are independently visible.');
mjopExpect(abs($occurrence['combined_cost_factor'] - 1.265) < 1e-12 && $occurrence['scenario_cost_factor_bps'] === 10000, 'Combined factor includes the explicit old override identity.');
mjopExpect(array_column($occurrence['applied_cost_factors'],'id') === ['f-plan','f-measure'], 'Each matching factor is recorded exactly once.');
mjopExpect($factored['cost_factor_summary']['applied_factor_ids'] === ['f-plan','f-measure'], 'Summary identities follow dossier factor order.');
mjopExpect($factored['cost_factor_summary']['factors'] === OfficeMaintenanceInput::validate($factorFixture)['cost_factors'], 'Summary retains normalized factors, switches, targets and notes.');

$scopedFactors = $factorFixture;
$scopedFactors['elements'][] = ['id'=>'e2','code'=>'31-02','name'=>'Tweede bouwdeel','quantity'=>1,'unit'=>'post'];
$scopedFactors['measures'][] = array_replace($scopedFactors['measures'][0],['id'=>'m2','element_id'=>'e2','defect_id'=>null,'description'=>'Tweede maatregel']);
$scopedFactors['cost_factors'][] = ['id'=>'f-scenario','name'=>'Verbeteringsvariant','scope'=>'scenario','target_id'=>'duurzaam','factor_bps'=>12000,'enabled'=>true,'notes'=>''];
$scopedFactors['cost_factors'][] = ['id'=>'f-off','name'=>'Uitgeschakelde factor','scope'=>'plan','target_id'=>null,'factor_bps'=>100000,'enabled'=>false,'notes'=>''];
$basisFactors = OfficeMaintenancePlan::build($scopedFactors);
$sustainableFactors = OfficeMaintenancePlan::build($scopedFactors,'duurzaam');
$basisById = array_column($basisFactors['occurrences'],null,'measure_id');
$sustainableById = array_column($sustainableFactors['occurrences'],null,'measure_id');
mjopExpect($basisById['m1']['base_ex_vat_cents'] === 1265000 && $basisById['m2']['base_ex_vat_cents'] === 1150000, 'A measure factor never changes another measure.');
mjopExpect($sustainableById['m1']['base_ex_vat_cents'] === 1518000 && $sustainableById['m2']['base_ex_vat_cents'] === 1380000, 'A scenario factor applies to every active measure in only its chosen scenario.');
mjopExpect($basisFactors['cost_factor_summary']['applied_factor_ids'] === ['f-plan','f-measure'] && $sustainableFactors['cost_factor_summary']['applied_factor_ids'] === ['f-plan','f-measure','f-scenario'], 'Disabled and nonmatching scenario factors stay visible but are not applied.');
$withOverride = $factorFixture;
$withOverride['scenarios'][0]['measure_overrides'] = [['measure_id'=>'m1','cost_factor_bps'=>12000,'enabled'=>true]];
$overridePlan = OfficeMaintenancePlan::build($withOverride);
mjopExpect($overridePlan['occurrences'][0]['base_ex_vat_cents'] === 1518000, 'Existing measure override and new matching factors multiply rather than replace or duplicate.');
mjopExpect($overridePlan['occurrences'][0]['scenario_cost_factor_bps'] === 12000 && $overridePlan['occurrences'][0]['cost_factor_bps'] === 12000, 'Legacy override field and explicit scenario field remain consistent.');
$withOverride['scenarios'][0]['measure_overrides'][0]['enabled'] = false;
mjopExpect(OfficeMaintenancePlan::build($withOverride)['cost_factor_summary']['applied_factor_ids'] === [], 'Skipped scenario measures do not apply their factors.');

$indexedFactors = $factorFixture;
$indexedFactors['settings'] = array_replace($indexedFactors['settings'],['price_year'=>2026,'indexation_bps'=>1000,'discount_bps'=>1000,'include_vat'=>true]);
$indexedFactors['measures'][0]['first_year'] = 2028;
$indexedFactorPlan = OfficeMaintenancePlan::build($indexedFactors);
mjopExpect($indexedFactorPlan['occurrences'][0]['base_ex_vat_cents'] === 1265000, 'Factor result stays on original price level.');
mjopExpect($indexedFactorPlan['occurrences'][0]['indexed_cents'] === 1530650 && $indexedFactorPlan['occurrences'][0]['vat_cents'] === 321437, 'Indexation and VAT follow factored net amount exactly once.');
mjopExpect($indexedFactorPlan['summary']['total_cents'] === 1852087 && $indexedFactorPlan['summary']['total_base_cents'] === 1530650, 'Nominal and price-level totals retain their own basis.');
$cyclicFactors = $factorFixture;
$cyclicFactors['measures'][0]['cycle_years'] = 1;
$cyclicFactorPlan = OfficeMaintenancePlan::build($cyclicFactors);
mjopExpect(array_column($cyclicFactorPlan['occurrences'],'base_ex_vat_cents') === [1265000,1265000,1265000], 'Repeated work uses the same original factored base without recursively compounding factors.');

$roundingFactors = $factorFixture;
$roundingFactors['measures'][0]['unit_cost_cents'] = 1;
foreach ($roundingFactors['cost_factors'] as &$factor) $factor['factor_bps'] = 15000;
unset($factor);
mjopExpect(OfficeMaintenancePlan::build($roundingFactors)['occurrences'][0]['base_ex_vat_cents'] === 2, 'One cent times 1.5 times 1.5 rounds once to two cents, not three.');
$roundingFactors['measures'][0]['unit_cost_cents'] = 100000000;
foreach ($roundingFactors['cost_factors'] as &$factor) $factor['factor_bps'] = 10001;
unset($factor);
$preciseFactorPlan = OfficeMaintenancePlan::build($roundingFactors);
mjopExpect($preciseFactorPlan['occurrences'][0]['base_ex_vat_cents'] === 100020001, 'Factor products are not prematurely rounded to integer basis points.');

$ownerFactors = $indexedFactors;
$ownerFactors['measures'][0]['unit_cost_cents'] = 1000001;
$wholeFactorPlan = OfficeMaintenancePlan::build($ownerFactors);
$ownerFactorPlans = [];
foreach (['a','b'] as $member) $ownerFactorPlans[] = OfficeMaintenancePlan::build($ownerFactors,'basis',['allocation_key_id'=>'k1','member_id'=>$member]);
foreach (['base_before_factors_cents','base_ex_vat_cents','base_cents','indexed_cents','vat_cents','total_cents'] as $field) {
    mjopExpect($ownerFactorPlans[0]['occurrences'][0][$field]+$ownerFactorPlans[1]['occurrences'][0][$field] === $wholeFactorPlan['occurrences'][0][$field], 'Owner shares reconcile after factors: '.$field);
}
mjopExpect(array_map(static fn(array $p):int=>$p['occurrences'][0]['base_before_factors_cents'],$ownerFactorPlans) === [600001,400000], 'Owner before-factor bases use largest remainder allocation, not full-building amounts.');
foreach ($ownerFactorPlans as $part) mjopExpect($part['occurrences'][0]['whole_measure_base_before_factors_cents'] === 1000001 && $part['summary']['required_annual_contribution_cents'] === null, 'Owner source context is explicit and never imports building reserves.');

$budgetFactors = mjopFixture();
$budgetFactors['measures'][0]['unit_cost_cents'] = 50000;
$budgetFactors['elements'][] = ['id'=>'e2','code'=>'31-02','name'=>'Tweede bouwdeel','quantity'=>1,'unit'=>'post'];
$budgetFactors['measures'][] = array_replace($budgetFactors['measures'][0],['id'=>'m2','element_id'=>'e2','defect_id'=>null,'description'=>'Tweede maatregel']);
$budgetFactors['scenarios'][2]['year_shift'] = 0;
$budgetFactors['scenarios'][2]['annual_budget_cents'] = 100000;
$budgetFactors['cost_factors'] = [['id'=>'f-budget','name'=>'Uitvoeringsfactor','scope'=>'scenario','target_id'=>'spreiden','factor_bps'=>11000,'enabled'=>true,'notes'=>'']];
$budgetFull = OfficeMaintenancePlan::build($budgetFactors,'spreiden');
$budgetWindow = OfficeMaintenancePlan::build($budgetFactors,'spreiden',['year_from'=>2028,'year_to'=>2028]);
$budgetElement = OfficeMaintenancePlan::build($budgetFactors,'spreiden',['element_id'=>'e2']);
mjopExpect(array_column($budgetFull['occurrences'],'year') === [2027,2028], 'Factors affect full-building budget selection before scope filtering.');
mjopExpect($budgetWindow['occurrences'] === array_values(array_filter($budgetFull['occurrences'],static fn(array $o):bool=>$o['year']===2028)), 'Period filter keeps already planned factor-bearing occurrences unchanged.');
mjopExpect($budgetElement['occurrences'][0]['year'] === 2028 && $budgetElement['occurrences'][0]['total_cents'] === 55000, 'Other-element budget use remains in force when selecting one factored measure.');
mjopExpect($budgetWindow['cost_factor_summary'] === $budgetFull['cost_factor_summary'] && $budgetWindow['summary']['required_annual_contribution_cents'] === null, 'Factor summary documents full scenario; period filter never restarts its reserve.');

foreach ([
    ['name'=>''],['name'=>str_repeat('x',151)],['notes'=>str_repeat('x',501)],['scope'=>'unknown'],
    ['scope'=>'plan','target_id'=>'m1'],['scope'=>'measure','target_id'=>null],['scope'=>'measure','target_id'=>'missing'],
    ['scope'=>'scenario','target_id'=>'missing'],['scope'=>'scenario','target_id'=>'missing','enabled'=>false],
    ['factor_bps'=>0],['factor_bps'=>-1],['factor_bps'=>100001],['factor_bps'=>1.5],['factor_bps'=>'NaN'],['factor_bps'=>true],
    ['enabled'=>'1'],['id'=>'../factor'],
] as $invalidFactor) {
    $invalid = $factorFixture;
    $invalid['cost_factors'][0] = array_replace($invalid['cost_factors'][0],$invalidFactor);
    mjopInvalid(fn()=>OfficeMaintenancePlan::build($invalid), 'Invalid factor definition is rejected: '.json_encode($invalidFactor));
}
$duplicate = $factorFixture;
$duplicate['cost_factors'][] = $duplicate['cost_factors'][0];
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($duplicate), 'Duplicate factor identities are rejected, preventing hidden double application.');
$manyFactors = $factorFixture;
$manyFactors['cost_factors'] = [];
for ($i=0;$i<100;$i++) $manyFactors['cost_factors'][] = ['id'=>'f-'.$i,'name'=>'Neutrale factor '.$i,'scope'=>'plan','target_id'=>null,'factor_bps'=>10000,'enabled'=>true,'notes'=>''];
mjopExpect(OfficeMaintenancePlan::build($manyFactors)['summary']['total_cents'] === 1000000, 'Exactly one hundred identity factors remain neutral.');
$manyFactors['cost_factors'][] = array_replace($manyFactors['cost_factors'][0],['id'=>'one-too-many']);
mjopInvalid(fn()=>OfficeMaintenanceInput::validate($manyFactors), 'Factor count is bounded at one hundred.');
$overflowFactors = $factorFixture;
$overflowFactors['measures'][0]['unit_cost_cents'] = OfficeMaintenanceInput::MAX_CENTS;
$overflowFactors['cost_factors'] = [];
for ($i=0;$i<4;$i++) $overflowFactors['cost_factors'][] = ['id'=>'large-'.$i,'name'=>'Grote factor '.$i,'scope'=>'plan','target_id'=>null,'factor_bps'=>100000,'enabled'=>true,'notes'=>''];
mjopInvalid(fn()=>OfficeMaintenancePlan::build($overflowFactors), 'Individually valid factors cannot overflow the existing financial result guard.');
$underflowFactors = $manyFactors;
array_pop($underflowFactors['cost_factors']);
foreach ($underflowFactors['cost_factors'] as &$factor) $factor['factor_bps'] = 1;
unset($factor);
mjopInvalid(fn()=>OfficeMaintenancePlan::build($underflowFactors), 'An unrepresentable factor product is rejected instead of silently turning into zero.');

// Whole-euro estimate presentation must not change the stored calculation basis.
mjopExpect(OfficeMaintenanceInput::defaults(2027)['settings']['estimate_rounding_euros'] === 100, 'Default estimate display rounds to hundreds of euros.');
$roundingChoice = $indexedFactors;
unset($roundingChoice['settings']['estimate_rounding_euros']);
mjopExpect(OfficeMaintenanceInput::validate($roundingChoice)['settings']['estimate_rounding_euros'] === 100, 'Historical inputs inherit presentation rounding only.');
$unroundedFinancial = OfficeMaintenancePlan::build($roundingChoice);
foreach ([1,100,1000] as $choice) {
    $roundingChoice['settings']['estimate_rounding_euros'] = $choice;
    $displayPlan = OfficeMaintenancePlan::build($roundingChoice);
    mjopExpect($displayPlan['settings']['estimate_rounding_euros'] === $choice, 'Allowed presentation choice remains explicit.');
    foreach (['summary','years','occurrences','allocations','allocation_years','cost_factor_summary'] as $field) mjopExpect($displayPlan[$field] === $unroundedFinancial[$field], 'Estimate display rounding never changes financial '.$field.'.');
}
foreach ([0,2,10,99,101,1001,-1,1.5,true,'NaN'] as $invalidChoice) {
    $roundingChoice['settings']['estimate_rounding_euros'] = $invalidChoice;
    mjopInvalid(fn()=>OfficeMaintenanceInput::validate($roundingChoice), 'Only exact permitted estimate rounding steps are accepted.');
}


/* Client policy: immutable adjacent triplets, explicit assessment and independent overrides. */
$policyClass=\Brebo\Office\Maintenance\OfficeMaintenancePolicy::class;
$policyFixture=$policyClass::example();
$policyFixture['name']='Fictief beleidsprofiel';
$policyFixture['plan_type']='dmjop';
$pd=mjopFixture();
$pd=OfficeMaintenanceActions::apply($pd,['action'=>'save_policy','entity'=>$policyFixture]);
$hash=$pd['maintenance_policy']['active'];
mjopExpect($pd['maintenance_policy']['profiles'][$hash]['plan_type']==='dmjop','Plan type stored through existing action.');
$effects=array_fill_keys(array_keys($policyClass::ASPECTS),'none');
$effects['appearance']='low';$effects['structure']='medium';
$pd=OfficeMaintenanceActions::apply($pd,['action'=>'save_defect','entity'=>['id'=>'d1','assessment_apply'=>'1','assessment_profile'=>$hash,'risk_effects'=>$effects,'ri_override'=>'4','pri_override'=>'1','assessment_reason'=>'Testmotivatie']]);
$assessment=$pd['defects'][0]['policy_assessment'];
mjopExpect($assessment['computed_ri']===2&&$assessment['computed_pri']===2&&$assessment['ri']===4&&$assessment['pri']===1,'Computed RI/PRI and independent manual decision.');
mjopExpect($pd['defects'][0]['risk']==='high','Existing safety assessment unchanged.');
mjopExpect(OfficeMaintenanceInput::validate($pd)===$pd,'Policy and assessment survive canonical validation.');
$policyFixture['starts']['structure']=7;
$changed=OfficeMaintenanceActions::apply($pd,['action'=>'save_policy','entity'=>$policyFixture]);
mjopExpect($changed['maintenance_policy']['active']!==$hash&&count($changed['maintenance_policy']['profiles'])===2,'New profile is immutable new revision.');
mjopExpect($changed['defects'][0]['policy_assessment']===$assessment,'Policy change never rewrites older assessment.');
$reselected=OfficeMaintenanceActions::apply($changed,['action'=>'save_policy','entity'=>['template_id'=>$hash]]);
mjopExpect($reselected['maintenance_policy']['active']===$hash,'Saved template can be reapplied.');
$import=OfficeMaintenanceActions::apply(mjopFixture(),['action'=>'save_policy','entity'=>['template_json'=>json_encode($policyFixture,JSON_THROW_ON_ERROR)]]);
mjopExpect($import['maintenance_policy']['active']===$changed['maintenance_policy']['active'],'Portable template retains exact content fingerprint.');
$invalid=$policyFixture;$invalid['starts']['structure']=8;
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($pd,['action'=>'save_policy','entity'=>$invalid]),'Three plots cannot leave 1–9 scale.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($pd,['action'=>'save_defect','entity'=>['id'=>'d1','assessment_apply'=>'1','assessment_profile'=>$hash,'risk_effects'=>$effects,'ri_override'=>'9','assessment_reason'=>'']]),'Override requires justification.');
$incomplete=$effects;unset($incomplete['use']);
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($pd,['action'=>'save_defect','entity'=>['id'=>'d1','assessment_apply'=>'1','assessment_profile'=>$hash,'risk_effects'=>$incomplete]]),'Incomplete effects never get fabricated RI.');
$ignored=OfficeMaintenanceActions::apply($pd,['action'=>'save_defect','entity'=>['id'=>'d1','description'=>'Andere tekst','risk_effects'=>$effects,'policy_assessment'=>'fake']]);
mjopExpect($ignored['defects'][0]['policy_assessment']===$assessment,'Ordinary edits cannot overwrite RI/PRI without explicit confirmation.');
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePolicyView.php';
$policyHtml=\Brebo\Office\Maintenance\OfficeMaintenancePolicyView::editor($changed,true);
mjopExpect(substr_count($policyHtml,'data-mjop-policy-range')===7&&substr_count($policyHtml,'data-ri-level=')===21,'Seven adjacent draggable three-point rows rendered.');
mjopExpect(str_contains(\Brebo\Office\Maintenance\OfficeMaintenancePolicyView::summary($changed,$changed['defects'][0]),'herbeoordeling nodig'),'Earlier version visibly flagged.');


// Explicit year policy and exact first-execution clustering.
$yd=mjopFixture();
$pf=$policyFixture;$pf['name']='Test termijnbeleid';$pf['starts']['structure']=1;
$pf['year_rules']=['source'=>'Fictief vastgesteld beleid','condition'=>[10,8,5,3,1,0],'ri'=>[0,1,2,3,4,5,6,7,8],'pri'=>[0,2,4,6]];
$yd=OfficeMaintenanceActions::apply($yd,['action'=>'save_policy','entity'=>$pf]);
$yh=$yd['maintenance_policy']['active'];
$yd=OfficeMaintenanceActions::apply($yd,['action'=>'save_defect','entity'=>['id'=>'d1','assessment_apply'=>'1','assessment_profile'=>$yh,'risk_effects'=>$effects]]);
$adviceClass=\Brebo\Office\Maintenance\OfficeMaintenanceScheduleAdvice::class;
$ya=$adviceClass::proposal($yd,$yd['measures'][0]);
mjopExpect($ya['condition']===4&&$ya['ri']===2&&$ya['pri']===2&&$ya['advised_year']===2027,'Shortest explicit policy period from inspection date.');
$yd=OfficeMaintenanceActions::apply($yd,['action'=>'save_year_advice','entity'=>['measure_id'=>'m1','source_hash'=>$ya['source_hash'],'accepted_year'=>2027]]);
mjopExpect($adviceClass::current($yd,$yd['measures'][0]),'Accepted year tied to exact source.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($yd,['action'=>'save_year_advice','entity'=>['measure_id'=>'m1','source_hash'=>$ya['source_hash'],'accepted_year'=>2030,'reason'=>'test']]),'Cannot exceed technical deadline.');
$cl=mjopFixture();$cl['elements'][0]['zone']='Oost';
$cl['settings']['horizon']=6;
$cl['measures'][0]['first_year']=2028;$cl['measures'][0]['cycle_years']=3;$cl['measures'][0]['unit_cost_cents']=2400000;
$cl['measures'][]=array_replace($cl['measures'][0],['id'=>'m2','description'=>'Voegwerk','unit_cost_cents'=>1600000,'first_year'=>2029,'cycle_years'=>3]);
$rawCluster=['name'=>'Fictief gevelcluster','year'=>2028,'source'=>'Fictieve afzonderlijke en gecombineerde offertes','reason'=>'Een jaar vervroegen om steiger en bouwplaats te delen.','cycle_reason'=>'Vervroegde cyclus beoordeeld; volgende onderhoudsjaren zichtbaar.',
    'combined_scaffold_euros'=>'7000','combined_site_euros'=>'3000','members'=>[
        ['measure_id'=>'m1','scaffold_euros'=>'6000','site_euros'=>'2500'],['measure_id'=>'m2','scaffold_euros'=>'6000','site_euros'=>'2500']]];
$cl=OfficeMaintenanceInput::validate($cl);
$bp=OfficeMaintenancePlan::build($cl);
$candidates=\Brebo\Office\Maintenance\OfficeMaintenanceOptimization::candidates($cl);
mjopExpect(count($candidates)===1&&$candidates[0]['year']===2028&&$candidates[0]['measure_ids']===['m1','m2'],'Automatic opportunity is grounded in same zone and earlier year.');
$opt=OfficeMaintenanceActions::apply($cl,['action'=>'save_optimization','entity'=>$rawCluster]);
$cs=end($opt['scenarios']);$op=OfficeMaintenancePlan::build($opt,$cs['id']);
mjopExpect($cs['optimization']['saving_cents']===700000&&$op['optimization_active'],'Exact direct savings and active scenario.');
mjopExpect(OfficeMaintenancePlan::build($opt)['summary']===$bp['summary'],'Technical baseline not altered.');
mjopExpect($bp['summary']['total_cents']-$op['summary']['total_cents']===700000,'First-execution savings applied once; recurrent costs retained.');
mjopExpect(array_column(array_filter($op['occurrences'],static fn($x)=>$x['measure_id']==='m2'),'year')===[2028,2031],'Cluster year and unchanged recurring interval.');
$share=OfficeMaintenancePlan::build($opt,$cs['id'],['allocation_key_id'=>'k1','member_id'=>'a']);
mjopExpect($share['summary']['total_cents']===(int)round($op['summary']['total_cents']*.6),'Cluster cost allocation still reconciles.');
$stale=$opt;$stale['measures'][0]['unit_cost_cents']++;
$stalePlan=OfficeMaintenancePlan::build($stale,$cs['id']);
mjopExpect(!$stalePlan['optimization_active']&&in_array('optimization_stale',array_column($stalePlan['warnings'],'code'),true),'Changed source invalidates active savings.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($cl,['action'=>'save_optimization','entity'=>array_replace($rawCluster,['year'=>2030])]),'Cluster cannot exceed technical deadline.');
$bad=$rawCluster;$bad['members'][1]['measure_id']='m1';
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($cl,['action'=>'save_optimization','entity'=>$bad]),'No duplicate savings for the same measure.');
$critical=$cl;$critical['defects'][0]['risk']='critical';
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($critical,['action'=>'save_optimization','entity'=>$rawCluster]),'Critical safety is not optimized.');

// DMJOP evidence is scenario-bound, never changes maintenance cash flow.
$ed=OfficeMaintenanceActions::apply(mjopFixture(),['action'=>'save_policy','entity'=>$policyFixture]);
$dc=\Brebo\Office\Maintenance\OfficeMaintenanceDmjop::class;
$prior=OfficeMaintenancePlan::build($ed,'duurzaam');
$er=['scenario_id'=>'duurzaam','source_hash'=>$dc::sourceHash($ed,'duurzaam'),'baseline_year'=>2026,'model_year'=>2028,'baseline_kwh'=>100000,'modeled_kwh'=>88000,'baseline_source'=>'Fictieve jaarmeting','model_source'=>'Fictieve modelberekening','boundary'=>'Gelijke gebouwgrens en gebruik','method'=>'Beoordeeld gecombineerd model','interaction'=>'Dak en glas gelijktijdig gemodelleerd','uncertainty_percent'=>'3.25'];
$ed=OfficeMaintenanceActions::apply($ed,['action'=>'save_dmjop_energy','entity'=>$er]);
$ep=OfficeMaintenancePlan::build($ed,'duurzaam');
mjopExpect($ep['dmjop']['energy']['saving_percent']===12.0&&$ep['dmjop']['energy']['uncertainty_percentage_points']===3.25,'Source-backed energy saving is percentage of baseline.');
mjopExpect($ep['summary']===$prior['summary']&&$ep['years']===$prior['years'],'Energy evidence does not alter costs or reserves.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($ed,['action'=>'save_dmjop_energy','entity'=>array_replace($er,['baseline_kwh'=>0])]),'Reject missing denominator.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($ed,['action'=>'save_dmjop_energy','entity'=>array_replace($er,['interaction'=>''])]),'Require combined interactions.');
$asset=['scenario_id'=>'duurzaam','measure_id'=>'m1','source_hash'=>$dc::sourceHash($ed,'duurzaam'),'method'=>'straight_line','start_year'=>2027,'acquisition_euros'=>'27000.01','residual_euros'=>'0','economic_life_years'=>25,'technical_life_years'=>30,'source'=>'Fictief vastgesteld beleid'];
$ed=OfficeMaintenanceActions::apply($ed,['action'=>'save_dmjop_asset','entity'=>$asset]);
$ep=OfficeMaintenancePlan::build($ed,'duurzaam');$rows=$ep['dmjop']['assets'][0]['schedule']['years'];
mjopExpect(array_sum(array_column($rows,'depreciation_cents'))===2700001&&end($rows)['closing_cents']===0,'Exact cents reconcile across depreciation lifetime.');
mjopExpect($ep['summary']===$prior['summary']&&$ep['years']===$prior['years'],'Depreciation remains outside cash and reserve calculations.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($ed,['action'=>'save_dmjop_asset','entity'=>array_replace($asset,['start_year'=>2028])]),'Asset acquisition follows scenario first execution.');
mjopExpect(OfficeMaintenancePlan::build($ed,'duurzaam',['year'=>2027])['dmjop']===null,'Building-wide evidence cannot be presented as a filtered cost result.');
$modified=$ed;$modified['measures'][0]['unit_cost_cents']++;
$st=OfficeMaintenancePlan::build($modified,'duurzaam')['dmjop'];
mjopExpect($st['energy']['status']==='stale'&&$st['assets'][0]['schedule']===null,'Changed source requires review of energy and depreciation evidence.');
$md=OfficeMaintenanceActions::apply($ed,['action'=>'save_policy','entity'=>array_replace($policyFixture,['plan_type'=>'mjop'])]);
mjopExpect(OfficeMaintenancePlan::build($md,'duurzaam')['dmjop']===null&&isset($md['dmjop_energy']['duurzaam']),'MJOP hides but does not erase DMJOP evidence.');
// RVO directory is a source pointer; assessments explicitly separate grants and tax deductions.
$sc=\Brebo\Office\Maintenance\OfficeMaintenanceSubsidies::class;
mjopExpect(count($sc::catalog())===6&&$sc::catalog()['eia']['type']==='tax'&&$sc::catalog()['svve_advice']['type']==='advice','Separate EIA and DMJOP advice catalog entries.');
$grant=['scenario_id'=>'duurzaam','measure_id'=>'m1','source_hash'=>$dc::sourceHash($ed,'duurzaam'),'scheme'=>'svve',
    'rule_year'=>2027,'reviewed_on'=>'2026-01-01','deadline'=>'2030-12-31','source_url'=>$sc::catalog()['svve']['url'],
    'source_revision'=>'Fictieve fixture, geen echte tarieven','eligibility'=>'Fictief beoordeelde voorwaarden',
    'combination'=>'Geen andere regeling opgevoerd','regular_source'=>'Fictieve reguliere prijs zelfde jaar en btw',
    'calculation_source'=>'Fictieve procentuele grondslag','timing_reason'=>'Termijn beoordeeld; technische planning ongewijzigd',
    'regular_euros'=>'700','eligible_euros'=>'1000','calculation_method'=>'percentage','cap_euros'=>'400','rate_percent'=>'30',
    'status'=>'potential','awarded_euros'=>'0','received_euros'=>'0'];
$gd=OfficeMaintenanceActions::apply($ed,['action'=>'save_dmjop_funding','entity'=>$grant]);
$gp=OfficeMaintenancePlan::build($gd,'duurzaam');$gt=$gp['dmjop']['funding']['totals'];
mjopExpect($gt['gross_cents']===100000&&$gt['regular_cents']===70000&&$gt['extra_cents']===30000,'Investment grounded in first scenario execution; comparable alternative explicit.');
mjopExpect($gt['potential_cents']===30000&&$gt['awarded_cents']===0&&$gt['net_awarded_cents']===100000&&$gt['net_extra_conditional_cents']===0,'Potential amount only appears in conditional net view.');
mjopExpect($gp['summary']===$ep['summary']&&$gp['years']===$ep['years']&&$gp['dmjop']['assets']===$ep['dmjop']['assets'],'Grant does not change maintenance, reserve or depreciation.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($gd,['action'=>'save_dmjop_funding','entity'=>array_replace($grant,['awarded_euros'=>'100'])]),'Potential funding cannot become awarded without evidence.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($gd,['action'=>'save_dmjop_funding','entity'=>array_replace($grant,['source_url'=>'https://www.rvo.nl.attacker.invalid/fake'])]),'Only official RVO sources accepted.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($gd,['action'=>'save_dmjop_funding','entity'=>array_replace($grant,['eligible_euros'=>'1001'])]),'Eligible amount cannot exceed actual planned investment.');
$unit=OfficeMaintenanceActions::apply($gd,['action'=>'save_dmjop_funding','entity'=>array_replace($grant,['calculation_method'=>'unit','unit_rate_euros'=>'100.01','eligible_quantity'=>'1.25','unit_label'=>'m2'])]);
mjopExpect(OfficeMaintenancePlan::build($unit,'duurzaam')['dmjop']['funding']['totals']['potential_cents']===12501,'Unit rate calculation rounds once to cents.');
// An actual scheme ceiling can exceed the assessed measure's eligible cost.
foreach([
    ['calculation_method'=>'percentage','rate_percent'=>'30','expected'=>30000],
    ['calculation_method'=>'fixed','fixed_euros'=>'1500','expected'=>100000],
    ['calculation_method'=>'unit','unit_rate_euros'=>'1200','eligible_quantity'=>'1.25','unit_label'=>'m2','expected'=>100000],
] as $case){
    $largeCap=OfficeMaintenanceActions::apply($gd,['action'=>'save_dmjop_funding','entity'=>array_replace($grant,$case,['cap_euros'=>'2000'])]);
    $funding=OfficeMaintenancePlan::build($largeCap,'duurzaam')['dmjop']['funding'];
    mjopExpect($funding['rows'][0]['evidence']['cap_cents']===200000&&$funding['totals']['potential_cents']===$case['expected'],
        'Source ceiling above eligible cost is preserved; estimate remains bounded: '.$case['calculation_method']);
}
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($gd,['action'=>'save_dmjop_funding','entity'=>array_replace($grant,['cap_euros'=>'0'])]),'Zero scheme maximum remains invalid.');
$awarded=array_replace($grant,['status'=>'awarded','awarded_euros'=>'250','received_euros'=>'100','application_ref'=>'CI aanvraag A','decision_ref'=>'CI beschikking A','receipt_ref'=>'CI betaling A']);
$approved=OfficeMaintenanceActions::apply($gd,['action'=>'save_dmjop_funding','entity'=>$awarded]);
$t=OfficeMaintenancePlan::build($approved,'duurzaam')['dmjop']['funding']['totals'];
mjopExpect($t['awarded_cents']===25000&&$t['received_cents']===10000&&$t['potential_cents']===0&&$t['net_awarded_cents']===75000&&$t['net_extra_awarded_cents']===5000,'Partial receipt is not deducted twice.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($approved,['action'=>'save_dmjop_funding','entity'=>array_replace($awarded,['decision_ref'=>''])]),'Award requires official decision reference.');
$tax=array_replace($grant,['scheme'=>'eia','source_url'=>$sc::catalog()['eia']['url'],'calculation_method'=>'fixed','fixed_euros'=>'200','status'=>'awarded','awarded_euros'=>'200','application_ref'=>'CI melding','decision_ref'=>'CI EIA verklaring']);
$taxd=OfficeMaintenanceActions::apply($ed,['action'=>'save_dmjop_funding','entity'=>$tax]);
$t=OfficeMaintenancePlan::build($taxd,'duurzaam')['dmjop']['funding']['totals'];
mjopExpect($t['tax_declared_deduction_cents']===20000&&$t['awarded_cents']===0&&$t['net_awarded_cents']===100000,'EIA declaration never becomes grant cash or reduces investment.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($taxd,['action'=>'save_dmjop_funding','entity'=>array_replace($tax,['status'=>'received','received_euros'=>'200','receipt_ref'=>'CI'])]),'EIA cannot be received as cash subsidy.');
$old=$approved;$old['measures'][0]['unit_cost_cents']++;
$t=OfficeMaintenancePlan::build($old,'duurzaam')['dmjop']['funding']['totals'];
mjopExpect($t['stale_count']===1&&$t['assessed_count']===0&&$t['awarded_cents']===0,'Changed investment source excludes outdated assessment; history remains.');
mjopExpect(OfficeMaintenancePlan::build($approved,'duurzaam',['year'=>2027])['dmjop']===null,'No whole-building subsidy totals in filtered scope.');
// An optimized scenario's execution costs depend on the live technical basis.
// Reproduce the review finding: the selected cluster stays byte-identical while
// a basis-only year shift disables savings and changes first-execution costs.
$clusterDm=OfficeMaintenanceActions::apply($cl,['action'=>'save_policy','entity'=>$policyFixture]);
$clusterDm=OfficeMaintenanceActions::apply($clusterDm,['action'=>'save_optimization','entity'=>$rawCluster]);
$clusterScenario=end($clusterDm['scenarios']);$clusterId=$clusterScenario['id'];
$clusterHash=$dc::sourceHash($clusterDm,$clusterId);
$clusterGrant=array_replace($grant,['scenario_id'=>$clusterId,'source_hash'=>$clusterHash]);
$clusterDm=OfficeMaintenanceActions::apply($clusterDm,['action'=>'save_dmjop_funding','entity'=>$clusterGrant]);
$clusterDm=OfficeMaintenanceActions::apply($clusterDm,['action'=>'save_dmjop_energy','entity'=>array_replace($er,['scenario_id'=>$clusterId,'source_hash'=>$clusterHash])]);
$clusterDm=OfficeMaintenanceActions::apply($clusterDm,['action'=>'save_dmjop_asset','entity'=>array_replace($asset,['scenario_id'=>$clusterId,'source_hash'=>$clusterHash,'start_year'=>2028])]);
$clusterPlan=OfficeMaintenancePlan::build($clusterDm,$clusterId);
$firstCost=static function(array $plan):int{
    foreach($plan['occurrences'] as $row)if($row['measure_id']==='m1')return $row['total_cents'];
    throw new RuntimeException('Expected cluster first execution');
};
mjopExpect($clusterPlan['optimization_active']&&$firstCost($clusterPlan)===2050000&&$clusterPlan['dmjop']['funding']['totals']['gross_cents']===2050000,'Current cluster assessment uses discounted first execution.');
mjopExpect($clusterPlan['dmjop']['energy']['status']==='assessed'&&$clusterPlan['dmjop']['assets'][0]['status']==='assessed','Current cluster energy and depreciation evidence available.');
$changedBasis=$clusterDm;
foreach($changedBasis['scenarios'] as &$row)if($row['id']==='basis')$row['year_shift']=1;
unset($row);
mjopExpect(array_column($changedBasis['scenarios'],null,'id')[$clusterId]===array_column($clusterDm['scenarios'],null,'id')[$clusterId],'Only technical basis changes, selected scenario remains identical.');
mjopExpect($dc::sourceHash($changedBasis,$clusterId)!==$clusterHash,'Cluster evidence fingerprint includes live basis dependency.');
$changedPlan=OfficeMaintenancePlan::build($changedBasis,$clusterId);
$changedFunding=$changedPlan['dmjop']['funding'];
mjopExpect(!$changedPlan['optimization_active']&&$firstCost($changedPlan)===2400000,'Basis change disables savings and restores undiscounted first cost.');
mjopExpect($changedFunding['totals']['stale_count']===1&&$changedFunding['totals']['assessed_count']===0&&$changedFunding['totals']['gross_cents']===0&&$changedFunding['totals']['potential_cents']===0,'Old cluster assessment excluded from investment and grant totals.');
mjopExpect($changedFunding['rows'][0]['evidence']['gross_cents']===2050000&&!$changedFunding['rows'][0]['current'],'Historical funding remains visible without reinterpretation.');
mjopExpect($changedPlan['dmjop']['energy']['status']==='stale'&&$changedPlan['dmjop']['assets'][0]['schedule']===null,'Same dependency invalidates cluster energy and depreciation evidence.');
mjopInvalid(fn()=>OfficeMaintenanceActions::apply($changedBasis,['action'=>'save_dmjop_funding','entity'=>$clusterGrant]),'An assessment form opened before the basis change cannot overwrite current evidence.');
$ordinaryHash=$dc::sourceHash($ed,'duurzaam');$ordinaryBasis=$ed;
foreach($ordinaryBasis['scenarios'] as &$row)if($row['id']==='basis')$row['year_shift']=1;
unset($row);
mjopExpect($dc::sourceHash($ordinaryBasis,'duurzaam')===$ordinaryHash,'Ordinary independent alternative retains its existing source hash.');
echo 'OFFICE_MAINTENANCE_PLAN_PASS checks='.$checks.PHP_EOL;
