<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Marketing/OfficeMarketingWebsiteMonitor.php';
require_once __DIR__.'/../src/Marketing/OfficeMarketingMonitoringView.php';

use Brebo\Office\Marketing\OfficeMarketingMonitoringView;
use Brebo\Office\Marketing\OfficeMarketingWebsiteMonitor;

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$clock = static fn(): int => 1796806800;
$resolver = static fn(string $host): array => $host === 'brebobv.nl' ? ['8.8.8.8'] : [];
$page = '<!doctype html><html><head><title>BREBO &amp; &lt;script&gt;voorbeeld&lt;/script&gt;</title>'
    .'<meta NAME="Description" content="Fictieve omschrijving &quot;helder&quot; &amp; veilig">'
    .'<meta name="robots" content="index, follow"><meta name="ROBOTS" content="max-image-preview:large">'
    .'<link rel="alternate canonical" href="javascript:alert(&quot;test&quot;)"></head>'
    .'<body><h1>Een echte kop</h1><h1>Tweede kop</h1><p>Fictieve browserfixture, geen websitebezoek.</p></body></html>';
$bodies = [
    'https://brebobv.nl/' => ['body' => $page, 'headers' => ['content-type' => 'text/html; charset=UTF-8', 'x-robots-tag' => 'googlebot: noindex']],
    'https://brebobv.nl/robots.txt' => ['body' => "User-agent: ExampleBot\nDisallow: /\nSitemap: https://brebobv.nl/sitemap.xml\n", 'headers' => ['content-type' => 'text/plain']],
    'https://brebobv.nl/sitemap.xml' => ['body' => '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://brebobv.nl/pages.xml</loc></sitemap></sitemapindex>', 'headers' => ['content-type' => 'application/xml']],
];
$called = [];
$transport = static function (string $url, string $address) use ($bodies, &$called, $expect): array {
    $expect(array_key_exists($url, $bodies), 'Monitor requested an unapproved target');
    $expect($address === '8.8.8.8', 'Transport did not receive the validated public address');
    $called[] = $url;
    return ['http_status' => 200, 'response_time_ms' => 37, 'error_code' => null] + $bodies[$url];
};
$snapshot = (new OfficeMarketingWebsiteMonitor($transport, $resolver, $clock))->check();
$expect($called === array_keys($bodies), 'Monitor followed a canonical, sitemap entry or another unapproved URL');
$expect($snapshot['site_url'] === OfficeMarketingWebsiteMonitor::SITE_URL && $snapshot['checked_at'] === gmdate('c', $clock()), 'Real check identity or clock lost');
$home = $snapshot['checks']['home'];
$expect($home['http_status'] === 200 && $home['response_time_ms'] === 37 && $home['state'] === 'ok', 'HTTP observation changed');
$expect($home['details']['title'] === 'BREBO & <script>voorbeeld</script>', 'HTML title was not read as text');
$expect($home['details']['meta_description'] === 'Fictieve omschrijving "helder" & veilig', 'Meta description not parsed');
$expect($home['details']['h1_count'] === 2 && count($home['details']['h1_examples']) === 2, 'H1 observations lost');
$expect($home['details']['canonical'] === 'javascript:alert("test")' && $home['details']['canonical_count'] === 1, 'Canonical should remain an observation, never a request');
$expect($home['details']['noindex_found'] === true && str_contains($home['details']['robots_meta'], 'max-image-preview'), 'Meta/header robots directives lost');
$expect($snapshot['checks']['robots']['details'] === ['root_disallow_rules' => 1, 'sitemap_declarations' => 1], 'robots.txt statements changed');
$expect($snapshot['checks']['sitemap']['details'] === ['kind' => 'sitemapindex', 'entry_count' => 1], 'Sitemap index entries were confused with page URLs');

$calls = 0;
$never = static function () use (&$calls): array { $calls++; throw new RuntimeException('Unexpected network request'); };
foreach (['127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1',
    '0.0.0.0', '192.0.2.1', '198.18.0.1', '224.0.0.1', '::1', 'fc00::1', 'fe80::1', '::ffff:127.0.0.1',
    '2001:db8::1', '2002:7f00:1::1', '2001:0:1::1', 'invalid-address'] as $address) {
    $blocked = (new OfficeMarketingWebsiteMonitor($never, static fn(): array => ['8.8.8.8', $address], $clock))->check();
    foreach ($blocked['checks'] as $check) {
        $expect($check['state'] === 'unavailable' && $check['error_code'] === 'blocked_address'
            && $check['http_status'] === null && $check['response_time_ms'] === null, 'Private/reserved address was accepted: '.$address);
    }
}
$expect($calls === 0, 'Rejected DNS answers reached the transport');
$dnsMissing = (new OfficeMarketingWebsiteMonitor($never, static fn(): array => [], $clock))->check();
$expect($dnsMissing['checks']['home']['error_code'] === 'dns_failed' && $calls === 0, 'Missing DNS response caused a request');
$dnsException = (new OfficeMarketingWebsiteMonitor($never, static fn() => throw new RuntimeException('private configuration'), $clock))->check();
$expect($dnsException['checks']['home']['error_code'] === 'dns_failed' && $calls === 0, 'DNS failure leaked through or caused a request');
$ipv6 = (new OfficeMarketingWebsiteMonitor(static function (string $url, string $address) use ($expect): array {
    $expect($address === '2606:4700:4700::1111', 'Public IPv6 address changed');
    return ['http_status' => 503, 'response_time_ms' => 11];
}, static fn(): array => ['2606:4700:4700::1111'], $clock))->check();
$expect($ipv6['checks']['home']['state'] === 'http_error', 'Public IPv6 was rejected or HTTP error hidden');

$failureSnapshot = static function (array $response) use ($resolver, $clock): array {
    return (new OfficeMarketingWebsiteMonitor(static fn(): array => $response, $resolver, $clock))->check();
};
$httpError = $failureSnapshot(['http_status' => 503, 'response_time_ms' => 24, 'body' => '<title>Unavailable</title>']);
$expect($httpError['checks']['home']['state'] === 'http_error' && $httpError['checks']['home']['details'] === null, 'HTTP error page was assessed as website content');
$redirect = $failureSnapshot(['http_status' => 302, 'response_time_ms' => 8, 'body' => '', 'headers' => ['location' => 'http://127.0.0.1/secret']]);
$expect($redirect['checks']['home']['state'] === 'redirect' && $redirect['checks']['home']['details'] === null, 'Redirect was followed or treated as complete content');
$timeout = $failureSnapshot(['http_status' => null, 'response_time_ms' => 5000, 'error_code' => 'timeout']);
$expect($timeout['checks']['home']['state'] === 'unavailable' && $timeout['checks']['home']['http_status'] === null, 'Timeout was turned into HTTP zero');
$exception = (new OfficeMarketingWebsiteMonitor(static fn() => throw new RuntimeException('credential-like-private-value'), $resolver, $clock))->check();
$expect($exception['checks']['home']['error_code'] === 'transport_failed' && !str_contains(json_encode($exception), 'credential-like-private-value'), 'Transport exception contents leaked');
$oversized = $failureSnapshot(['http_status' => 200, 'response_time_ms' => 41, 'body' => str_repeat('x', 524289)]);
$expect($oversized['checks']['home']['error_code'] === 'body_limit' && $oversized['checks']['home']['state'] === 'unavailable'
    && $oversized['checks']['home']['details'] === null, 'Oversized content was parsed or treated as a complete response');
$partial = $failureSnapshot(['http_status' => 200, 'response_time_ms' => 15, 'body' => '<title>Partial</title>', 'error_code' => 'body_limit']);
$expect($partial['checks']['home']['content_state'] === 'limited' && $partial['checks']['home']['details'] === null, 'Partial body was interpreted as complete');
$missingFields = $failureSnapshot(['http_status' => 200, 'response_time_ms' => 0, 'body' => '<!doctype html><html><head></head><body><p>Fictief</p></body></html>', 'headers' => ['content-type' => 'text/html']]);
$expect($missingFields['checks']['home']['content_state'] === 'available' && $missingFields['checks']['home']['details']['title'] === null
    && $missingFields['checks']['home']['details']['h1_count'] === 0, 'Observed absent fields were confused with failed fetch');
$expect($missingFields['checks']['robots']['content_state'] === 'unexpected_content', 'HTML fallback was interpreted as robots.txt');
$json = $failureSnapshot(['http_status' => 200, 'response_time_ms' => 2, 'body' => '{"ok":true}', 'headers' => ['content-type' => 'application/json']]);
$expect($json['checks']['home']['state'] === 'ok' && $json['checks']['home']['content_state'] === 'unexpected_content'
    && $json['checks']['home']['details'] === null, 'Successful non-HTML response created false SEO findings');
$dtd = $failureSnapshot(['http_status' => 200, 'response_time_ms' => 3,
    'body' => '<!DOCTYPE urlset [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><urlset><url><loc>&xxe;</loc></url></urlset>',
    'headers' => ['content-type' => 'application/xml']]);
$expect($dtd['checks']['sitemap']['content_state'] === 'invalid_xml' && $dtd['checks']['sitemap']['details'] === null, 'Sitemap DTD was accepted');

$document = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
};
$options = ['url' => static fn(string $path): string => '/office-test/'.$path,
    'csrf' => 'token"<safe>', 'error' => '<script>alert("error")</script>'];
$html = OfficeMarketingMonitoringView::render($snapshot, $options);
$xpath = $document($html);
$expect(!preg_match('~<(?:html|head|body|main)\b~i', $html), 'Inner monitoring view duplicates the shared document or main');
$expect($xpath->query('//form[@method="post" and @action="/office-test/marketing/monitoring"]')->length === 1, 'Explicit POST check form missing');
$expect($xpath->query('//input[@type="hidden" and @name="csrf"]')->item(0)?->getAttribute('value') === $options['csrf'], 'CSRF field missing or not escaped');
$expect($xpath->query('//input[not(@type="hidden")]|//textarea|//select')->length === 0, 'Arbitrary target input was added');
$expect($xpath->query('//script|//style|//*[@style]|//a[starts-with(@href,"javascript:")]')->length === 0, 'Website contents became executable markup or inline styling');
$expect(str_contains($html, '&lt;script&gt;') && str_contains($html, 'credential-like-private-value') === false, 'Text escaping or safe errors regressed');
$expect(str_contains($html, 'noindex of none gevonden') && str_contains($html, '2 gevonden'), 'Observed SEO fields not visible');
$expect(str_contains($html, 'Sitemapindex met 1 sitemap-verwijzingen.') && !str_contains($html, '1 geïndexeerd'), 'Sitemap entries were misrepresented as indexed pages');
$expect(str_contains($html, 'op welke crawlers') && str_contains($html, 'Automatische monitoring en historie zijn nog niet actief'), 'Manual scope or robots qualification missing');
$empty = OfficeMarketingMonitoringView::render(null, $options);
$expect(str_contains($empty, 'Nog niet gecontroleerd in deze sessie') && !str_contains($empty, 'data-metric='), 'Initial view invented a check or metric');
$unknown = OfficeMarketingMonitoringView::render($dnsMissing, $options);
$expect(str_contains($unknown, '>Onbekend</strong>') && str_contains($unknown, 'Niet beoordeeld') && !str_contains($unknown, '>0</strong>'), 'Unavailable observation shown as zero or missing SEO fields');
$expect(str_contains(OfficeMarketingMonitoringView::render($httpError, $options), 'HTTP-fout'), 'Real HTTP error was presented as an unknown technical result');
$expect(str_contains(OfficeMarketingMonitoringView::render($redirect, $options), 'doorverwijzing niet gevolgd'), 'Redirect scope is unclear');
$expect(str_contains(OfficeMarketingMonitoringView::render($missingFields, $options), '0 gevonden')
    && str_contains(OfficeMarketingMonitoringView::render($missingFields, $options), '0 ms'), 'Valid measured zero was discarded');

echo "MARKETING_WEBSITE_MONITOR=PASS\n";
