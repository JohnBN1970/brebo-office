<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingContentDraft.php';

use Brebo\Office\Marketing\OfficeMarketingContentDraft as Draft;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$reject = static function (array $input, string $message) use ($assert): void {
    try { Draft::validate($input); } catch (InvalidArgumentException $error) {
        $assert($error->getMessage() !== '', 'Validation must explain the input error.');
        return;
    }
    throw new RuntimeException($message);
};

$partial = Draft::validate([]);
$assert($partial['content_type'] === 'website' && $partial['project_id'] === null, 'A partial draft must be editable.');
$assert(count(Draft::reviewErrors($partial)) >= 3, 'A partial draft must not pass editorial review.');
$base = ['content_type'=>'website', 'title'=>'Fictieve redactieproef', 'source_facts'=>'Dit is fictieve testinhoud.',
    'source_reference'=>'fixture:marketing-content', 'body'=>"Eerste alinea.\n\nTweede alinea."];
$assert(Draft::reviewErrors($base) === [], 'Complete website copy should be eligible for human review.');
foreach (['0', 'Zomer ', '   ', str_repeat('é', 255)] as $campaign) {
    $assert(Draft::validate($base + ['campaign'=>$campaign])['campaign'] === $campaign, 'Exact CRM campaign text changed.');
}
$normalized = Draft::validate($base + ['project_id'=>'42', 'budget_daily_eur'=>'0012,5', 'budget_cap_eur'=>'150',
    'headlines'=>"Eerste kop\r\n\r\nTweede kop\nDerde kop", 'descriptions'=>['Eerste omschrijving', 'Tweede omschrijving'],
    'start_date'=>'2026-12-09', 'end_date'=>'2026-12-10', 'scheduled_at'=>'2026-12-09T14:30']);
$assert($normalized['project_id'] === 42 && $normalized['budget_daily_eur'] === '12.50'
    && $normalized['budget_cap_eur'] === '150.00', 'Project/money normalization failed.');
$assert($normalized['headlines'] === ['Eerste kop','Tweede kop','Derde kop'], 'Multiline ad inputs were not retained as separate variants.');
$assert(Draft::validate($normalized) === $normalized, 'Validated drafts must survive a save/read validation round trip.');
$assert(Draft::validate(['title'=>str_repeat('é', 160), 'headlines'=>[str_repeat('é', 30)]])['title'] === str_repeat('é',160), 'Character limits must not count UTF-8 bytes.');
$assert(!array_key_exists('csrf', Draft::validate($base + ['csrf'=>'private-form-token', 'status'=>'approved'])), 'Control fields leaked into persisted content.');

$invalid = [
    ['content_type'=>['website']], ['content_type'=>'seo'], ['title'=>['text']], ['campaign'=>['one']],
    ['body'=>"invalid\xC3"], ['source_facts'=>"bad\0text"], ['title'=>"line\nbreak"],
    ['title'=>str_repeat('é',161)], ['body'=>str_repeat('x',20001)], ['campaign'=>str_repeat('x',256)],
    ['project_id'=>'01'], ['project_id'=>'0'], ['project_id'=>1.0], ['project_id'=>(string)PHP_INT_MAX.'0'],
    ['landing_url'=>'http://example.invalid/'], ['landing_url'=>'https://name:password@example.invalid/'],
    ['landing_url'=>'javascript:alert(1)'], ['landing_url'=>'//example.invalid/'],
    ['headlines'=>array_fill(0,16,'Kop')], ['headlines'=>[str_repeat('x',31)]], ['headlines'=>[['nested']]],
    ['descriptions'=>array_fill(0,5,'Omschrijving')], ['descriptions'=>[str_repeat('x',91)]],
    ['budget_daily_eur'=>12.5], ['budget_daily_eur'=>'-1'], ['budget_daily_eur'=>'1e3'], ['budget_daily_eur'=>'1.001'],
    ['start_date'=>'2026-02-29'], ['start_date'=>'2026-12-10','end_date'=>'2026-12-09'],
    ['scheduled_at'=>'2026-03-29T02:30'], ['scheduled_at'=>'2026-12-09T24:00'], ['social_platform'=>'unknown'],
];
foreach ($invalid as $input) $reject($input, 'Invalid content was accepted: '.json_encode(array_keys($input)));

$ads = $base;
$ads['content_type'] = 'google_ads';
$ads['body'] = '';
$ads += ['headlines'=>['Eerste kop','Tweede kop','Derde kop'], 'descriptions'=>['Eerste omschrijving','Tweede omschrijving'],
    'landing_url'=>'https://example.invalid/test', 'goal'=>'Fictieve aanvraag', 'region'=>'Fictieve regio', 'budget_daily_eur'=>'10'];
$assert(Draft::reviewErrors($ads) === [], 'Ad variants are the publication text; an unrelated body must not be required.');
foreach (['headlines'=>['Kop'], 'descriptions'=>['Omschrijving'], 'landing_url'=>'', 'goal'=>'', 'region'=>'', 'budget_daily_eur'=>'0'] as $key=>$value) {
    $broken=$ads; $broken[$key]=$value;
    $assert(Draft::reviewErrors($broken) !== [], 'An incomplete campaign passed review: '.$key);
}
$assert(Draft::reviewErrors($ads + ['budget_cap_eur'=>'9']) !== [], 'A cap below the planned day budget passed review.');
$project=$base; $project['content_type']='website_project';
$assert(Draft::reviewErrors($project) !== [] && Draft::reviewErrors($project + ['project_id'=>'42']) === [], 'Website projects require their canonical source context.');
$assert(Draft::reviewErrors($base + ['media_reference'=>'fixture:photo']) !== [], 'Media needs an editorial description.');

$overlong=str_repeat('x', 20001);
$retained=Draft::formValues($base + ['budget_daily_eur'=>'not-a-number', 'project_id'=>'01', 'headlines'=>['valid',['nested']], 'csrf'=>'secret']);
$retainedBody=Draft::formValues(['body'=>$overlong,'campaign'=>'0']);
$assert($retainedBody['body'] === $overlong && $retainedBody['campaign'] === '0', 'Validation failure silently truncated or changed editor input.');
$assert($retained['budget_daily_eur'] === 'not-a-number' && $retained['project_id'] === '01'
    && $retained['headlines'] === ['valid',''] && !isset($retained['csrf']), 'Editor recovery must preserve scalar values without admitting control fields.');
$assert(Draft::reviewErrors($retainedBody) !== [], 'Malformed retained values must yield a review message, not pass or throw.');

$plan=Draft::validate(['content_type'=>'annual_plan','title'=>'Fictief jaarplan','plan_brand'=>'Testmerk','plan_year'=>'2030',
    'audience'=>'Fictieve doelgroep','goal'=>'Testdoel','source_facts'=>'Fictieve bron','source_reference'=>'fixture:plan',
    'body'=>'Teststrategie','plan_kpis'=>'Test-KPI','plan_channels'=>'Testkanalen','plan_owners'=>'Testverantwoordelijke',
    'plan_budget'=>"media | Fictieve advertentie | 100,20\nwerkzaamheden | Fictieve productie | 50,01",
    'plan_campaigns'=>'2030-01-01 | 2030-03-31 | Fictieve campagne | 99,99 | Test']);
$assert(Draft::validate($plan)===$plan && Draft::reviewErrors($plan)===[], 'Annual plan revision round trip failed');
$summary=\Brebo\Office\Marketing\OfficeMarketingAnnualPlan::summary($plan);
$assert($summary['total']===15021 && $summary['unallocated']===21 && $summary['allocated']===9999,'Exact cents or allocation failed');
$over=$plan;$over['plan_campaigns']='2030-01-01 | 2030-03-31 | Test | 101 | Test';
$assert(Draft::reviewErrors($over)!==[],'Overspent plan passed review');
foreach (['plan_budget'=>'media | Test | -0.01','plan_campaigns'=>'2031-01-01 | 2031-02-01 | Test | 1 | Test','plan_year'=>'203x','project_id'=>42] as $key=>$value) {
    $reject(array_replace($plan,[$key=>$value]),'Invalid annual plan accepted: '.$key);
}
$withId=$plan;$withId['plan_campaigns'].=' | 123';
$assert(\Brebo\Office\Marketing\OfficeMarketingAnnualPlan::summary(Draft::validate($withId))['campaigns'][0]['campaign_id']===123,'Explicit intake ID lost');
$reject(array_replace($withId,['plan_campaigns'=>$withId['plan_campaigns']."\n2030-04-01 | 2030-04-30 | Second | 0 | Test | 123"]),'Duplicate intake ID accepted');
$reject(array_replace($plan,['plan_campaigns'=>$plan['plan_campaigns'].' | 0']),'Zero intake ID accepted');
$assert(!array_key_exists('plan_budget',Draft::validate($base+['plan_budget'=>'private'])),'Existing public draft shape changed');
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingContentPrompt.php';
try { \Brebo\Office\Marketing\OfficeMarketingContentPrompt::build($plan); throw new RuntimeException('Private plan reached external prompt'); }
catch (InvalidArgumentException $expected) {}
echo "OfficeMarketingContentDraftTest: PASS\n";
