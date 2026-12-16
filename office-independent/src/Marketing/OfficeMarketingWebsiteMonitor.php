<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

/** A bounded, on-demand observation of the public website; no history or uptime inference. */
final class OfficeMarketingWebsiteMonitor
{
    public const SITE_URL = 'https://brebobv.nl/';
    private const HOST = 'brebobv.nl';
    private const TARGETS = [
        'home' => self::SITE_URL,
        'robots' => self::SITE_URL.'robots.txt',
        'sitemap' => self::SITE_URL.'sitemap.xml',
    ];
    private const MAX_BODY_BYTES = 524288;
    private const MAX_HEADER_BYTES = 16384;
    private const CONNECT_TIMEOUT_SECONDS = 2;
    private const REQUEST_TIMEOUT_SECONDS = 5;

    private readonly \Closure $transport;
    private readonly \Closure $resolver;
    private readonly \Closure $clock;

    /**
     * The injected transport receives only (fixed HTTPS URL, validated public IP).
     * It returns http_status, response_time_ms, body, headers and optional error_code.
     * Injection is for server-side composition/tests, never for request parameters.
     */
    public function __construct(?callable $transport = null, ?callable $resolver = null, ?callable $clock = null)
    {
        $this->transport = \Closure::fromCallable($transport ?? self::request(...));
        $this->resolver = \Closure::fromCallable($resolver ?? self::resolve(...));
        $this->clock = \Closure::fromCallable($clock ?? static fn(): int => time());
    }

    public function check(): array
    {
        $checkedAt = gmdate('c', ($this->clock)());
        $address = null;
        $resolutionError = null;
        try {
            $addresses = ($this->resolver)(self::HOST);
            if (!is_array($addresses) || $addresses === []) {
                $resolutionError = 'dns_failed';
            } else {
                // Reject mixed public/private answers as well; do not allow fallback.
                foreach ($addresses as $candidate) {
                    if (!is_string($candidate) || !self::publicAddress($candidate)) {
                        $resolutionError = 'blocked_address';
                        break;
                    }
                    $address ??= $candidate;
                }
            }
        } catch (\Throwable) {
            $resolutionError = 'dns_failed';
        }

        $checks = [];
        foreach (self::TARGETS as $key => $url) {
            $check = [
                'url' => $url, 'checked_at' => gmdate('c', ($this->clock)()),
                'state' => 'unavailable', 'http_status' => null, 'response_time_ms' => null,
                'error_code' => $resolutionError, 'content_state' => 'not_checked', 'details' => null,
            ];
            if ($resolutionError !== null || $address === null) {
                $checks[$key] = $check;
                continue;
            }
            try {
                $response = ($this->transport)($url, $address);
                if (!is_array($response)) throw new \UnexpectedValueException('Invalid observation');
                $status = $response['http_status'] ?? null;
                $elapsed = $response['response_time_ms'] ?? null;
                $check['http_status'] = is_int($status) && $status >= 100 && $status <= 599 ? $status : null;
                $check['response_time_ms'] = is_int($elapsed) && $elapsed >= 0 ? $elapsed : null;
                $error = $response['error_code'] ?? null;
                if ($error !== null) {
                    $check['error_code'] = in_array($error, [
                        'timeout', 'body_limit', 'header_limit', 'transport_unavailable', 'transport_failed',
                    ], true) ? $error : 'transport_failed';
                    if (in_array($check['error_code'], ['body_limit', 'header_limit'], true)) $check['content_state'] = 'limited';
                } elseif ($check['http_status'] === null) {
                    $check['error_code'] = 'transport_failed';
                } else {
                    $check['state'] = $status >= 200 && $status < 300 ? 'ok'
                        : ($status >= 300 && $status < 400 ? 'redirect' : 'http_error');
                    if ($check['state'] === 'ok') {
                        $body = $response['body'] ?? null;
                        if (!is_string($body)) {
                            $check['content_state'] = 'unavailable';
                        } elseif (strlen($body) > self::MAX_BODY_BYTES) {
                            $check['state'] = 'unavailable';
                            $check['error_code'] = 'body_limit';
                            $check['content_state'] = 'limited';
                        } else {
                            $headers = is_array($response['headers'] ?? null) ? $response['headers'] : [];
                            $observation = self::observe($key, $body, $headers);
                            $check['content_state'] = $observation['state'];
                            $check['details'] = $observation['details'];
                        }
                    }
                }
            } catch (\Throwable) {
                $check['error_code'] = 'transport_failed';
            }
            $checks[$key] = $check;
        }
        return ['site_url' => self::SITE_URL, 'checked_at' => $checkedAt, 'checks' => $checks];
    }

    private static function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) return false;
        if (str_contains($address, ':')) {
            $packed = inet_pton($address);
            // Only native global unicast: reject mapped/translated IPv4 and tunnel ranges.
            return is_string($packed) && strlen($packed) === 16
                && (ord($packed[0]) & 0xe0) === 0x20
                && substr($packed, 0, 2) !== "\x20\x02"
                && substr($packed, 0, 4) !== "\x20\x01\x00\x00";
        }
        // FILTER_FLAG_GLOBAL_RANGE also admits IPv4 multicast; HTTP needs unicast.
        return (int)explode('.', $address, 2)[0] < 224;
    }

    private static function resolve(string $host): array
    {
        if ($host !== self::HOST || !function_exists('dns_get_record')) return [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records)) return [];
        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) $addresses[] = $address;
        }
        return array_values(array_unique($addresses));
    }

    private static function request(string $url, string $address): array
    {
        if (!in_array($url, self::TARGETS, true) || !self::publicAddress($address)) {
            return ['error_code' => 'transport_failed'];
        }
        if (!function_exists('curl_init')) return ['error_code' => 'transport_unavailable'];
        $curl = curl_init($url);
        if ($curl === false) return ['error_code' => 'transport_unavailable'];
        $body = '';
        $headers = [];
        $headerBytes = 0;
        $limitError = null;
        $pinned = str_contains($address, ':') ? '['.$address.']' : $address;
        $configured = curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_RESOLVE => [self::HOST.':443:'.$pinned],
            // cURL decodes any supported content encoding before the body-size callback.
            CURLOPT_ENCODING => 'identity',
            CURLOPT_HTTPHEADER => ['Accept: text/html, text/plain, application/xml, text/xml;q=0.9'],
            CURLOPT_USERAGENT => 'CompanyControl-WebsiteCheck/1.0',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers, &$headerBytes, &$limitError): int {
                $headerBytes += strlen($line);
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    $limitError = 'header_limit';
                    return 0;
                }
                if (preg_match('~^HTTP/\S+\s+\d{3}\b~', $line)) $headers = [];
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    if (in_array($name, ['content-type', 'x-robots-tag'], true)) {
                        $value = trim($parts[1]);
                        $headers[$name] = isset($headers[$name]) ? $headers[$name].', '.$value : $value;
                    }
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$limitError): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BODY_BYTES) {
                    $limitError = 'body_limit';
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$configured) {
            curl_close($curl);
            return ['error_code' => 'transport_unavailable'];
        }
        $success = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $elapsed = (int)round((float)curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000);
        $error = curl_errno($curl);
        curl_close($curl);
        return [
            'http_status' => $status > 0 ? $status : null, 'response_time_ms' => $elapsed,
            'body' => $body, 'headers' => $headers,
            'error_code' => $limitError ?? ($success === false ? ($error === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'transport_failed') : null),
        ];
    }

    private static function observe(string $key, string $body, array $headers): array
    {
        $unavailable = ['state' => 'unavailable', 'details' => null];
        if ($body === '') return $unavailable;
        $type = strtolower(trim(explode(';', (string)($headers['content-type'] ?? ''), 2)[0]));
        if ($key === 'robots') {
            if ($type !== '' && $type !== 'text/plain') return ['state' => 'unexpected_content', 'details' => null];
            if (preg_match('~<(?:!doctype\s+html|html|head|body)\b~i', $body)) return ['state' => 'unexpected_content', 'details' => null];
            preg_match_all('~^\s*disallow\s*:\s*/\s*(?:#.*)?$~im', $body, $rootRules);
            preg_match_all('~^\s*sitemap\s*:\s*\S+~im', $body, $sitemaps);
            return ['state' => 'available', 'details' => [
                'root_disallow_rules' => count($rootRules[0]), 'sitemap_declarations' => count($sitemaps[0]),
            ]];
        }
        if (!class_exists(\DOMDocument::class)) return $unavailable;
        if ($key === 'home' && !in_array($type, ['', 'text/html', 'application/xhtml+xml'], true)) {
            return ['state' => 'unexpected_content', 'details' => null];
        }
        // A public XML body is untrusted. Do not parse a DTD or expand entities.
        if ($key === 'sitemap' && stripos($body, '<!DOCTYPE') !== false) return ['state' => 'invalid_xml', 'details' => null];
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $key === 'home'
                ? $document->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET)
                : $document->loadXML($body, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded) return ['state' => $key === 'sitemap' ? 'invalid_xml' : 'unavailable', 'details' => null];
        if ($key === 'sitemap') {
            $kind = $document->documentElement?->localName;
            if (!in_array($kind, ['urlset', 'sitemapindex'], true)) return ['state' => 'invalid_xml', 'details' => null];
            $entryName = $kind === 'urlset' ? 'url' : 'sitemap';
            $entries = 0;
            foreach ($document->documentElement->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->localName === $entryName) $entries++;
            }
            return ['state' => 'available', 'details' => ['kind' => $kind, 'entry_count' => $entries]];
        }
        $xpath = new \DOMXPath($document);
        $lower = static fn(string $attribute): string => 'translate('.$attribute.',"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")';
        $first = static fn(string $query): ?string => self::plain($xpath->query($query)->item(0)?->nodeValue);
        $h1s = $xpath->query('//h1');
        $examples = [];
        foreach ($h1s as $h1) {
            $value = self::plain($h1->textContent);
            if ($value !== null) $examples[] = $value;
            if (count($examples) === 3) break;
        }
        $canonicals = $xpath->query('//link[contains(concat(" ",normalize-space('.$lower('@rel').')," ")," canonical ")]/@href');
        $robots = [];
        foreach ($xpath->query('//meta['.$lower('@name').'="robots"]/@content') as $meta) {
            $value = self::plain($meta->nodeValue);
            if ($value !== null) $robots[] = $value;
        }
        $robotsValue = self::plain(implode(', ', $robots));
        $headerRobots = self::plain($headers['x-robots-tag'] ?? null);
        return ['state' => 'available', 'details' => [
            'title' => $first('//title'),
            'meta_description' => $first('//meta['.$lower('@name').'="description"]/@content'),
            'h1_count' => $h1s->length, 'h1_examples' => $examples,
            'canonical' => self::plain($canonicals->item(0)?->nodeValue), 'canonical_count' => $canonicals->length,
            'robots_meta' => $robotsValue, 'x_robots_tag' => $headerRobots,
            'noindex_found' => preg_match('~(?:^|[\s,:;])(?:noindex|none)(?:$|[\s,;])~i', ($robotsValue ?? '').' '.($headerRobots ?? '')) === 1,
        ]];
    }

    private static function plain(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') return null;
        return mb_strlen($value, 'UTF-8') > 1000 ? mb_substr($value, 0, 1000, 'UTF-8').'…' : $value;
    }
}
