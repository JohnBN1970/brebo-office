<?php
declare(strict_types=1);

namespace Brebo\Office\Buildings;

use Closure;
use DomainException;
use RuntimeException;

/**
 * Country-aware official address search and exact server-side selection verification.
 * Dutch BAG identities must never be attached to a Belgian address.
 */
final class OfficeBuildingAddressSearch
{
    private const VLAANDEREN_LOCATION = 'https://geo.api.vlaanderen.be/geolocation/v4/Location';

    public static function source(string $query, ?string $requested = null): string
    {
        // An explicitly Belgian query must never be sent to Dutch PDOK, even
        // when a stale dropdown or link says "nl".
        if (preg_match('/(?<!\p{L})belgi(?:ë|e|um|que|en)(?!\p{L})/iu', $query) === 1) {
            return 'be';
        }
        if (in_array($requested, ['nl', 'be'], true)) {
            return $requested;
        }
        // A 4-digit Belgian postcode followed by a town name, as opposed
        // to the Dutch 4 digits + 2 letters address-postcode syntax.
        if (preg_match('/(?<!\d)[1-9]\d{3}(?!\d)\s+[\p{L}][\p{L}-]{2,}/u', $query) === 1
            && preg_match('/(?<!\d)[1-9]\d{3}\s*[A-Za-z]{2}(?![A-Za-z])/u', $query) !== 1) {
            return 'be';
        }
        return 'nl';
    }

    /** @return array<int,array<string,mixed>> Official address results, never a persistence authorization. */
    public static function flemishResults(string $query, ?Closure $transport = null): array
    {
        $query = trim($query);
        if (strlen($query) < 3 || strlen($query) > 160) {
            throw new DomainException('Invalid address query');
        }
        $clean = preg_replace('/\s*,?\s*belgi(?:ë|e|um|que|en)\s*$/iu', '', $query);
        $clean = trim((string)$clean, " \t\n\r\0\x0B,;");
        $url = self::VLAANDEREN_LOCATION . '?' . http_build_query([
            'q' => $clean, 'type' => 'Housenumber', 'c' => 5,
        ], '', '&', PHP_QUERY_RFC3986);

        $raw = $transport !== null ? $transport($url) : @file_get_contents(
            $url,
            false,
            stream_context_create(['http' => [
                'timeout' => 5,
                'follow_location' => 0,
                'header' => "Accept: application/json\r\nUser-Agent: BREBO-Office/1.0\r\n",
            ]]),
            0,
            200001
        );
        if (!is_string($raw) || strlen($raw) > 200000) {
            throw new RuntimeException('Flemish address service unavailable');
        }
        $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload['LocationResult'] ?? null)) {
            throw new RuntimeException('Invalid Flemish address response');
        }

        // Fuzzy geocoders may return a different street or postcode.
        // Require exact components whenever the operator provided them.
        $expectedStreet = null;
        $expectedNumber = null;
        $expectedPostal = null;
        $expectedTown = null;
        if (preg_match('/^(.+?)\s+(\d+[A-Za-z]?)\s*,?\s*([1-9]\d{3})(?:\s+(.+))?$/u', $clean, $m)) {
            $expectedStreet = trim($m[1]);
            $expectedNumber = trim($m[2]);
            $expectedPostal = $m[3];
            $expectedTown = trim($m[4] ?? '') ?: null;
        } elseif (preg_match('/(?<!\d)([1-9]\d{3})(?!\d)/', $clean, $m)) {
            $expectedPostal = $m[1];
        }

        $results = [];
        foreach ($payload['LocationResult'] as $doc) {
            if (!is_array($doc) || !is_array($doc['Location'] ?? null)) {
                continue;
            }
            $type = (string)($doc['LocationType'] ?? '');
            if (stripos($type, 'huisnummer') === false && stripos($type, 'housenumber') === false) {
                continue;
            }
            $street = (string)($doc['Thoroughfarename'] ?? '');
            $number = (string)($doc['Housenumber'] ?? '');
            $postal = (string)($doc['Zipcode'] ?? '');
            $town = (string)($doc['Municipality'] ?? '');
            $label = (string)($doc['FormattedAddress'] ?? '');
            if ($street === '' || $number === '' || $town === '' || $label === ''
                || preg_match('/^[1-9]\d{3}$/D', $postal) !== 1
                || strlen($street . ' ' . $number) > 255 || strlen($town) > 160) {
                continue;
            }
            if ($expectedPostal !== null && $postal !== $expectedPostal) {
                continue;
            }
            if ($expectedNumber !== null && strcasecmp($number, $expectedNumber) !== 0) {
                continue;
            }
            if ($expectedStreet !== null && mb_strtolower($street) !== mb_strtolower($expectedStreet)) {
                continue;
            }
            if ($expectedTown !== null && mb_strtolower($town) !== mb_strtolower($expectedTown)) {
                continue;
            }
            $loc = $doc['Location'];
            foreach (['Lat_WGS84', 'Lon_WGS84', 'X_Lambert72', 'Y_Lambert72'] as $key) {
                if (!is_numeric($loc[$key] ?? null)) {
                    continue 2;
                }
            }
            $lat = (float)$loc['Lat_WGS84'];
            $lon = (float)$loc['Lon_WGS84'];
            $x = (float)$loc['X_Lambert72'];
            $y = (float)$loc['Y_Lambert72'];
            if (!is_finite($lat) || !is_finite($lon) || !is_finite($x) || !is_finite($y)
                || $lat < 50.55 || $lat > 51.6 || $lon < 2.45 || $lon > 6.5
                || $x < 20000 || $x > 270000 || $y < 150000 || $y > 260000) {
                continue;
            }
            $results[] = [
                'source' => 'be', 'id' => (string)($doc['ID'] ?? ''),
                'bag_id' => '', 'label' => $label,
                'street_address' => $street . ' ' . $number, 'postal_code' => $postal, 'city' => $town,
                'lat' => $lat, 'lon' => $lon, 'x' => $x, 'y' => $y,
            ];
        }
        return $results;
    }

    /** Stable fingerprint of the actual selected result, never of its search rank. */
    public static function flemishSelectionKey(array $row): string
    {
        return hash('sha256', json_encode([
            $row['source'], $row['id'], $row['label'], $row['street_address'],
            $row['postal_code'], $row['city'], $row['lat'], $row['lon'], $row['x'], $row['y'],
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Re-query the official service and fail closed if the exact selection changed. */
    public static function verifyFlemishSelection(string $query, string $key, ?Closure $transport = null): array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $key) !== 1) {
            throw new DomainException('Invalid Flemish address selection');
        }
        $matches = array_values(array_filter(self::flemishResults($query, $transport),
            static fn(array $row): bool => hash_equals(self::flemishSelectionKey($row), $key)));
        if (count($matches) !== 1) {
            throw new DomainException('Flemish address selection is no longer unique or has changed');
        }
        return $matches[0];
    }

    /** Official Flemish winter ortho WMS in native Lambert72 meters. */
    public static function flemishMapUrl(array $location): string
    {
        if (!is_numeric($location['x'] ?? null) || !is_numeric($location['y'] ?? null)) {
            throw new DomainException('Invalid Flemish location');
        }
        $x = (float)$location['x'];
        $y = (float)$location['y'];
        if (!is_finite($x) || !is_finite($y) || $x < 20000 || $x > 270000 || $y < 150000 || $y > 260000) {
            throw new DomainException('Invalid Flemish location');
        }
        return 'https://geo.api.vlaanderen.be/OMWRGBMRVL/wms?' . http_build_query([
            'service' => 'WMS', 'version' => '1.3.0', 'request' => 'GetMap',
            'layers' => 'Ortho', 'styles' => '', 'crs' => 'EPSG:31370',
            'bbox' => implode(',', [$x - 90, $y - 52, $x + 90, $y + 52]),
            'width' => 900, 'height' => 520, 'format' => 'image/jpeg',
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
