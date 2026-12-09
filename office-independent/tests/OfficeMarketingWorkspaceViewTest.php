<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Marketing/OfficeMarketingWorkspaceView.php';

use Brebo\Office\Marketing\OfficeMarketingWorkspaceView;

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$document = static function (string $html): DOMXPath {
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($dom);
};
$text = static fn(DOMXPath $xpath, string $query): string => trim($xpath->query($query)->item(0)?->textContent ?? '');
$links = static function (DOMXPath $xpath): array {
    $values = [];
    foreach ($xpath->query('//a[@href]') as $node) $values[] = $node->getAttribute('href');
    return $values;
};
$campaign = 'Zomer "A" & <script>alert(1)</script>';
$sourceLabel = '<img src=x onerror=alert(2)> & bron';
$metrics = ['leads' => 3, 'eligible_leads' => 2, 'converted_leads' => 1, 'deals' => 1,
    'conversion_percent' => 50.0, 'junk' => 1, 'without_campaign' => 1, 'unknown_source' => 0];
$data = [
    'year' => 2026, 'available' => true, 'state' => 'available', 'limited' => false,
    'filters' => ['source_id' => 1, 'source_code' => 'website', 'campaign' => $campaign],
    'summary' => $metrics,
    'source_options' => [['id' => 1, 'code' => 'website', 'label' => $sourceLabel, 'active' => true],
        ['id' => 2, 'code' => 'old', 'label' => 'Historische bron', 'active' => false]],
    'campaign_options' => [$campaign, '0', 'zomer'],
    'sources' => [['source_id' => 1, 'source_code' => 'website', 'label' => $sourceLabel] + $metrics],
    'campaigns' => [['campaign' => $campaign] + $metrics, ['campaign' => '0'] + $metrics],
    'recent_leads' => [
        ['id' => 11, 'title' => 'Aanvraag <svg onload=alert(3)>', 'source_label' => $sourceLabel,
            'campaign' => $campaign, 'received_at' => '2026-03-10 09:00:00', 'stage' => 'qualified',
            'status' => 'active', 'converted_opportunity_id' => 31],
        ['id' => 12, 'title' => 'Historische aanvraag', 'source_label' => 'Website', 'campaign' => '0',
            'received_at' => 'bad date', 'stage' => 'rejected', 'status' => 'archived', 'converted_opportunity_id' => null],
    ],
    'intake' => ['available' => true, 'state' => 'available', 'scope' => 'received_year', 'requests' => 2,
        'linked_requests' => 1, 'linked_leads' => 1, 'unlinked_requests' => 1,
        'recent_requests' => [
            ['id' => 101, 'source' => 'website', 'source_request_id' => 'IN-101', 'received_at' => '2026-03-10',
                'campaign_id' => 500, 'campaign_source_code' => 'canonical-code', 'first_touch_channel' => 'search', 'lead_id' => 11],
            ['id' => 102, 'source' => 'website', 'source_request_id' => '<b>IN-102</b>', 'received_at' => '2026-03-11',
                'campaign_id' => null, 'campaign_source_code' => null, 'first_touch_channel' => null, 'lead_id' => null],
        ]],
];
$routes = [];
$options = [
    'url' => static function (string $path, array $query = []) use (&$routes): string {
        $routes[] = [$path, $query];
        return '/office-test/'.$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    },
    'can_create_lead' => true, 'can_link_intake' => true, 'deals_available' => true,
    'documents_available' => true, 'projects_available' => true,
];

$html = OfficeMarketingWorkspaceView::render($data, $options);
$xpath = $document($html);
$expect($xpath->query('//main[@class="office-marketing-page"]')->length === 1, 'Marketing main is not unique');
$expect($text($xpath, '//h1') === 'Marketing', 'Marketing identity missing');
$expect($xpath->query('//script|//style|//*[@style]|//img|//svg|//b')->length === 0, 'Untrusted content became active markup or inline styling');
$expect(str_contains($html, '&lt;script&gt;') && str_contains($html, '&lt;img'), 'Source or campaign text not escaped');
$expect($text($xpath, '//*[@data-metric="leads"]/strong') === '3', 'Real lead count changed');
$expect($text($xpath, '//*[@data-metric="deals"]/strong') === '1', 'Real linked deal count changed');
$expect($text($xpath, '//*[@data-metric="conversion"]/strong') === '50,0%', 'Conversion formatting changed');
$expect(str_contains($text($xpath, '//*[@data-metric="conversion"]/p'), '1 van 2 geldige leads'), 'Conversion denominator not disclosed');
$expect($xpath->query('//form[@method="get"]')->length === 1 && $xpath->query('//form[not(@method="get")]')->length === 0, 'Read-only workspace contains a mutation form');
foreach (['jaar', 'bron', 'campagne'] as $name) {
    $expect($xpath->query('//label/*[@name="'.$name.'"]')->length === 1, 'Filter lacks visible label: '.$name);
}
$expect($xpath->query('//select[@name="bron"]/option[@selected and @value="website"]')->length === 1, 'Source filter selection lost');
$expect($text($xpath, '//select[@name="campagne"]/option[@selected]') === $campaign, 'Exact campaign selection changed');
$expect($xpath->query('//select[@name="campagne"]/option[@value="0"]')->length === 1, 'Campaign text zero treated as empty');
$expect(str_contains($html, 'Historische bron (inactief)'), 'Inactive source history lost');
$expect(str_contains($html, 'Datum niet beschikbaar') && str_contains($html, 'Gearchiveerd'), 'Historical lead state was inferred incorrectly');
$actualLinks = $links($xpath);
foreach (['crm/aanvragen/detail?id=11', 'crm/verkoopkansen/fase?id=31', 'documenten', 'projecten', 'crm/aanvragen/intake-koppelen', 'crm/aanvragen/intake-koppelen?intake_id=102'] as $route) {
    $expect(in_array('/office-test/'.$route, $actualLinks, true), 'Existing route not linked: '.$route);
}
$expect(str_contains($html, 'canonical-code') && str_contains($html, 'Intake-aanvragen ontvangen in 2026'), 'Verified intake attribution or separate year scope lost');
foreach ($routes as [$path, $query]) {
    if ($path === 'crm/aanvragen/nieuw') $expect(!array_key_exists('jaar', $query) && ($query['campagne'] ?? null) === $campaign, 'New lead received historical year or lost campaign');
    if ($path === 'crm/aanvragen') $expect(($query['jaar'] ?? null) === 2026 && ($query['resultaten'] ?? null) === 'alle', 'Lead drilldown lost the selected year or excluded completed leads');
}

$inactive = $data;
$inactive['filters']['source_id'] = 2;
$inactive['filters']['source_code'] = 'old';
$routes = [];
OfficeMarketingWorkspaceView::render($inactive, $options);
$historicalReportLinked = false;
foreach ($routes as [$path, $query]) {
    if ($path === 'crm/aanvragen/nieuw') {
        $expect(!array_key_exists('bron', $query) && ($query['campagne'] ?? null) === $campaign,
            'New lead prefilled an inactive source or lost its campaign');
    }
    if ($path === 'crm/aanvragen' && ($query['bron'] ?? null) === 'old') $historicalReportLinked = true;
}
$expect($historicalReportLinked, 'Inactive source disappeared from historical report links');

$restricted = $options;
foreach (['can_create_lead', 'can_link_intake', 'deals_available', 'documents_available', 'projects_available'] as $flag) $restricted[$flag] = false;
$restrictedLinks = $links($document(OfficeMarketingWorkspaceView::render($data, $restricted)));
foreach ($restrictedLinks as $link) {
    $expect(!preg_match('~/(?:aanvragen/nieuw|intake-koppelen|verkoopkansen/fase|documenten|projecten)(?:\?|$)~', $link), 'Unavailable capability still advertised: '.$link);
}

$empty = $data;
$empty['state'] = 'empty';
$empty['summary'] = array_fill_keys(['leads', 'eligible_leads', 'converted_leads', 'deals', 'junk', 'without_campaign', 'unknown_source'], 0)
    + ['conversion_percent' => null];
$empty['sources'] = $empty['campaigns'] = $empty['recent_leads'] = [];
$emptyHtml = OfficeMarketingWorkspaceView::render($empty, $restricted);
$emptyXpath = $document($emptyHtml);
$expect($text($emptyXpath, '//*[@data-metric="leads"]/strong') === '0', 'Empty cohort was mistaken for unavailable data');
$expect($text($emptyXpath, '//*[@data-metric="conversion"]/strong') === 'Geen grondslag', 'Empty denominator produced a percentage');
$expect(str_contains($emptyHtml, 'Geen leads in deze selectie'), 'Empty selection has no explanation');

$unavailable = $data;
$unavailable['available'] = false;
$unavailable['state'] = 'unavailable';
$missing = $document(OfficeMarketingWorkspaceView::render($unavailable, $restricted));
$expect($missing->query('//*[@data-metric and @data-data-state="unavailable"]')->length === 4, 'Unavailable source shows stale metric values');
$expect($missing->query('//*[contains(concat(" ",normalize-space(@class)," ")," mk-lead-row ")]')->length === 0, 'Unavailable source shows stale leads');
$expect($text($missing, '//*[@data-metric="leads"]/strong') === 'Niet beschikbaar', 'Unavailable source was presented as zero');

$noDeals = $data;
foreach (['deals', 'converted_leads', 'conversion_percent'] as $key) $noDeals['summary'][$key] = null;
$noDealsHtml = $document(OfficeMarketingWorkspaceView::render($noDeals, $restricted));
$expect($text($noDealsHtml, '//*[@data-metric="leads"]/strong') === '3', 'Missing deal source hid valid leads');
$expect($text($noDealsHtml, '//*[@data-metric="deals"]/strong') === 'Niet beschikbaar'
    && $text($noDealsHtml, '//*[@data-metric="conversion"]/strong') === 'Niet beschikbaar', 'Missing deal source produced a conversion claim');

$limited = $data;
$limited['limited'] = true;
$expect(str_contains(OfficeMarketingWorkspaceView::render($limited, $restricted), 'de totalen omvatten de volledige selectie'), 'Bounded display rows were confused with partial totals');

echo "MARKETING_WORKSPACE_VIEW=PASS\n";
