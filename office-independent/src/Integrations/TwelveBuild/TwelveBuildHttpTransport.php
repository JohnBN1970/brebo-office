<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** HTTPS JSON response transport. Never log URLs, request data, headers or response bodies. */
final class TwelveBuildHttpTransport
{
    private static function requestUrl(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $request): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Invalid HTTPS API URL.');
        }
        if (!array_key_exists('query', $request)) {
            return $url;
        }
        if (!is_array($request['query'])) {
            throw new \InvalidArgumentException('Invalid API query parameters.');
        }
        foreach ($request['query'] as $name => $value) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $name)
                || (!is_string($value) && !is_int($value))) {
                throw new \InvalidArgumentException('Invalid API query parameter.');
            }
        }
        $query = http_build_query($request['query'], '', '&', PHP_QUERY_RFC3986);
        return $query === '' ? $url : $url . '?' . $query;
    }

    public function __invoke(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $request, #[\SensitiveParameter] array $headers): array
    {
        $url = self::requestUrl($url, $request);
        $method = strtoupper((string) ($request['method'] ?? 'GET'));
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new \InvalidArgumentException('Unsupported method.');
        }
        $httpHeaders = ['Accept: application/json'];
        foreach ($headers as $name => $value) {
            if ($name !== 'X-Auth-Token' || !is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('Unsupported request header.');
            }
            $httpHeaders[] = $name . ': ' . $value;
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $httpHeaders,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_VERBOSE => false,
            CURLOPT_PROXY => '',
        ];
        if (array_key_exists('json', $request)) {
            if ($method !== 'POST' || array_key_exists('query', $request)) {
                throw new \InvalidArgumentException('JSON body requires POST without query parameters.');
            }
            try {
                $options[CURLOPT_POSTFIELDS] = json_encode($request['json'], JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new \UnexpectedValueException('Invalid 12Build request payload.');
            }
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new \RuntimeException('Unable to initialize 12Build request.');
        }
        try {
            if (!curl_setopt_array($curl, $options)) {
                throw new \RuntimeException('Unable to configure 12Build request.');
            }
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_errno($curl);
        } finally {
            curl_close($curl);
        }
        if (!is_string($body) || $error !== 0) {
            throw new \RuntimeException('12Build network request failed.');
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('12Build HTTP status ' . $status . '.');
        }
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \UnexpectedValueException('12Build returned invalid JSON.');
        }
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('12Build returned an unexpected JSON payload.');
        }
        return $decoded;
    }
}
