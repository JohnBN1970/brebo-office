<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildView.php';

use Brebo\Office\Marketing\OfficeMarketingTwelveBuildView;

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
$url = static fn(string $path, array $query = []): string => '/custom-office/'.$path
    .($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
$data = ['integration' => ['state' => 'unverified'], 'intake' => [
    'available' => true, 'state' => 'available', 'requests' => 4, 'canonical_requests' => 3,
    'legacy_requests' => 1, 'linked_requests' => 1, 'unlinked_requests' => 3, 'linked_leads' => 1,
    'recent_requests' => [
        ['id' => 11, 'source' => 'twelvebuild', 'source_request_id' => '<script>alert(1)</script>',
            'received_at' => '2026-03-11', 'status' => '<img src=x onerror=alert(2)>', 'lead_id' => 7],
        ['id' => 12, 'source' => 'twelvebuild', 'source_request_id' => '0',
            'received_at' => 'invalid date', 'status' => 'received', 'lead_id' => null],
        ['id' => 13, 'source' => '12build', 'source_request_id' => 'legacy-13',
            'received_at' => '2026-03-13', 'status' => 'received', 'lead_id' => null],
        ['id' => 14, 'source' => 'twelvebuild', 'source_request_id' => 'fourteen',
            'received_at' => '2026-03-14', 'status' => null, 'lead_id' => null],
    ],
]];
$html = OfficeMarketingTwelveBuildView::render($data, ['url' => $url, 'can_link_intake' => true]);
$xpath = $document($html);
$expect($xpath->query('//main|//h1|//header')->length === 0, 'Inner content duplicates the shared Marketing layout.');
$expect($xpath->query('//dt[text()="Eigenaar"]/following-sibling::dd[text()="Marketing"]')->length === 1, 'Marketing ownership is not visible.');
$expect($xpath->query('//script|//style|//*[@style]|//img|//form|//button')->length === 0, 'Read-only view contains active content or a mutation control.');
$expect(str_contains($html, '&lt;script&gt;') && str_contains($html, '&lt;img'), 'Stored reference/status were not escaped.');
$expect($text($xpath, '//*[@data-integration-state="unverified"]/h2') === 'Koppeling nog niet geverifieerd', 'API readiness was inferred from stored intake.');
$expect(!str_contains($html, 'sleutel ontbreekt') && !str_contains($html, 'Nu synchroniseren'), 'Unknown credentials or sync were misrepresented.');
$expect($text($xpath, '//*[@data-metric="requests"]/strong') === '4', 'Stored count changed.');
$expect($text($xpath, '//*[@data-metric="linked_leads"]/strong') === '1', 'Distinct linked lead count changed.');
$expect($xpath->query('//a[@href="/custom-office/crm/aanvragen?weergave=lijst&resultaten=alle"]')->length === 1, 'Historical CRM list context missing.');
$expect($xpath->query('//a[@href="/custom-office/crm/aanvragen/detail?id=7"]')->length === 1, 'Verified lead link missing.');
$expect($xpath->query('//a[@href="/custom-office/crm/aanvragen/intake-koppelen?intake_id=12"]')->length === 1, 'Canonical request has no authorized manual handoff.');
$expect($xpath->query('//li[@data-intake-id="13"]//a')->length === 0, 'Legacy source received a write handoff.');
$expect(str_contains($text($xpath, '//li[@data-intake-id="13"]'), 'historisch bronlabel 12build'), 'Legacy source is not distinguished.');
$expect($text($xpath, '//li[@data-intake-id="12"]//dd') === '0', 'External reference zero was discarded.');
$expect(str_contains($text($xpath, '//li[@data-intake-id="12"]'), 'Datum niet beschikbaar'), 'Invalid date was represented as a real date.');

$readOnly = $document(OfficeMarketingTwelveBuildView::render($data, ['url' => $url]));
$expect($readOnly->query('//a[contains(@href,"intake-koppelen")]')->length === 0, 'Manual link exposed without capability.');
$expect($readOnly->query('//a[contains(@href,"/detail?id=7")]')->length === 1, 'Read-only user lost a proven lead link.');

$unavailable = $data;
$unavailable['intake']['available'] = false;
$unknownHtml = OfficeMarketingTwelveBuildView::render($unavailable, ['url' => $url, 'can_link_intake' => true]);
$unknown = $document($unknownHtml);
$expect($unknown->query('//*[@data-data-state="unavailable"]/strong[text()="Niet beschikbaar"]')->length === 4, 'Unavailable intake showed numeric totals.');
$expect($unknown->query('//li[@data-intake-id]|//a[contains(@href,"intake-koppelen")]')->length === 0, 'Unavailable state leaked stale rows or write links.');
$expect(str_contains($unknownHtml, 'op dit moment niet beschikbaar'), 'Unavailable explanation missing.');

$empty = $data;
$empty['intake'] = ['available' => true, 'state' => 'empty', 'requests' => 0, 'canonical_requests' => 0,
    'legacy_requests' => 0, 'linked_requests' => 0, 'unlinked_requests' => 0, 'linked_leads' => 0, 'recent_requests' => []];
$emptyHtml = OfficeMarketingTwelveBuildView::render($empty, ['url' => $url]);
$emptyDom = $document($emptyHtml);
$expect($emptyDom->query('//*[@data-data-state="empty"]/strong[text()="0"]')->length === 4, 'Verified empty intake does not show real zeros.');
$expect(str_contains($emptyHtml, 'nog geen opgeslagen 12Build-aanvragen'), 'Empty state is ambiguous.');
$provider = ['state'=>'synced','last_success_at'=>'2026-12-16 07:55:00','generation'=>1,
    'counts'=>['current'=>1,'recent'=>1,'archive'=>0,'history'=>0,'stored'=>1],
    'groups'=>['recent'=>[['external_id'=>'11','project_name'=>'Fictief project','source_status'=>'open','source_last_updated'=>'1760000000','first_seen_at'=>'2026-12-16 07:30:00']], 'archive'=>[], 'history'=>[]]];
$providerHtml=OfficeMarketingTwelveBuildView::render($data, ['provider_sync'=>$provider]);
$expect(str_contains($providerHtml,'data-provider-sync-state="synced"') && str_contains($providerHtml,'Fictief project'), 'Provider projection not connected to existing view.');
$expect(!str_contains($providerHtml,'Koppeling nog niet geverifieerd') && str_contains($providerHtml,'geen live verbindingscontrole'), 'Stored snapshot misrepresented.');
$expect(!str_contains(OfficeMarketingTwelveBuildView::render($data), 'data-provider-id='), 'Provider data visible without caller-supplied access.');
echo 'office_marketing_twelvebuild_view=PASS'.PHP_EOL;
