<?php
declare(strict_types=1);

namespace Brebo\Office\Buildings;

/** Read-only presentation of the already authorized building list. */
final class OfficeBuildingMapCards
{
    /** Complete Belgian postcodes have four digits; Dutch BAG postcodes also have two letters. */
    public static function sourceForPostalCode(mixed $postal): string
    {
        return is_string($postal) && preg_match('/^[1-9]\d{3}$/D',trim($postal))===1 ? 'be' : 'nl';
    }

    public static function bounds(string $source): array
    {
        return $source==='be' ? [50.55,51.6,2.45,6.5] : [50.7,53.8,3.0,7.4];
    }

    public static function mapUrl(mixed $latitude, mixed $longitude, string $source='nl',
        int $width=512, int $height=512, float $halfWidth=110, float $halfHeight=110): ?string
    {
        if (!is_numeric($latitude) || !is_numeric($longitude)) return null;
        $lat = (float)$latitude;
        $lon = (float)$longitude;
        [$minLat,$maxLat,$minLon,$maxLon]=self::bounds($source);
        if (!is_finite($lat) || !is_finite($lon) || $lat < $minLat || $lat > $maxLat || $lon < $minLon || $lon > $maxLon) return null;
        $r = 6378137.0;
        $x = $r * deg2rad($lon);
        $y = $r * log(tan(M_PI / 4 + deg2rad($lat) / 2));
        $base=$source==='be'?'https://geo.api.vlaanderen.be/OMWRGBMRVL/wms':'https://service.pdok.nl/hwh/luchtfotorgb/wms/v1_0';
        return $base.'?' . http_build_query([
            'service'=>'WMS', 'version'=>'1.3.0', 'request'=>'GetMap',
            'layers'=>$source==='be'?'Ortho':'Actueel_orthoHR', 'styles'=>'', 'crs'=>'EPSG:3857',
            'bbox'=>implode(',', [$x-$halfWidth, $y-$halfHeight, $x+$halfWidth, $y+$halfHeight]),
            'width'=>$width, 'height'=>$height, 'format'=>'image/jpeg', 'transparent'=>'false',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function render(array $buildings): string
    {
        $h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<div class="office-building-card-grid">';
        foreach ($buildings as $building) {
            $name = $h($building['building_name']);
            $address = trim(implode(' ', array_filter([
                $building['street_address'] ?? '', $building['postal_code'] ?? '', $building['city'] ?? '',
            ], static fn($part): bool => is_string($part) && trim($part) !== '')));
            $source = self::sourceForPostalCode($building['postal_code']??null);
            $url = self::mapUrl($building['latitude'] ?? null, $building['longitude'] ?? null,$source);
            $html .= '<a class="office-building-card" href="/office-test/gebouwen?id='.(int)$building['id'].'">';
            if ($url !== null) {
                $html .= '<img class="office-building-card-image" src="'.$h($url).'" alt="" width="512" height="512" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
                $html .= '<span class="office-building-card-pin" aria-hidden="true"></span><span class="office-building-card-source">'.($source==='be'?'Digitaal Vlaanderen':'PDOK').'</span>';
            } else {
                $html .= '<span class="office-building-card-no-location">Geen kaartlocatie beschikbaar</span>';
            }
            $html .= '<span class="office-building-card-info"><strong>'.$name.'</strong><span class="office-building-card-address">'.$h($address).'</span>';
            $html .= '<span class="office-building-card-counts">Projecten: '.$h($building['project_count']).' · Actieve zones: ';
            $html .= ($building['active_zone_count'] === null ? 'Niet beschikbaar' : $h($building['active_zone_count'])).'</span></span></a>';
        }
        return $html.'</div>';
    }
}
