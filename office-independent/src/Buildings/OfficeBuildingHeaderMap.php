<?php
declare(strict_types=1);

namespace Brebo\Office\Buildings;

/** Building dossier map: PDOK background, building-owned circular clock zones. */
final class OfficeBuildingHeaderMap
{
    private const R = 6378137.0;

    public static function location(mixed $latitude, mixed $longitude): ?array
    {
        if (OfficeBuildingMapCards::mapUrl($latitude,$longitude)===null) return null;
        $lat=(float)$latitude;
        $lon=(float)$longitude;
        return ['lat'=>$lat,'lon'=>$lon,'x'=>self::R*deg2rad($lon),
            'y'=>self::R*log(tan(M_PI/4+deg2rad($lat)/2))];
    }

    public static function mapUrl(array $location): string
    {
        $x=$location['x']; $y=$location['y'];
        return 'https://service.pdok.nl/hwh/luchtfotorgb/wms/v1_0?'.http_build_query([
            'service'=>'WMS','version'=>'1.3.0','request'=>'GetMap','layers'=>'Actueel_orthoHR',
            'styles'=>'','crs'=>'EPSG:3857','bbox'=>implode(',',[$x-200,$y-125,$x+200,$y+125]),
            'width'=>800,'height'=>500,'format'=>'image/jpeg','transparent'=>'false',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function render(int $buildingId, ?array $location, ?array $zones, string $token): string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section id="gebouwkaart" class="office-building-header-map"><h2>Gebouwkaart en zones</h2>';
        $html.='<div class="office-building-map-layout"><div>';
        if ($location===null) {
            $html.='<p role="status">Geen geldige kaartlocatie. <a href="/office-test/gebouwen?id='.$buildingId.'&amp;tab=locatie">Koppel eerst het BAG-adres.</a></p>';
        } else {
            $html.='<div class="office-building-map-stage" data-building-map data-x="'.$h($location['x']).'" data-y="'.$h($location['y']).'">';
            $html.='<img data-map-image src="'.$h(self::mapUrl($location)).'" alt="PDOK-luchtfoto van het gebouw" width="800" height="500" referrerpolicy="no-referrer">';
            $html.='<svg data-map-overlay viewBox="0 0 800 500" aria-hidden="true"><circle class="office-building-map-centre" cx="400" cy="250" r="5"/>';
            foreach ($zones??[] as $zone) {
                $p=self::location($zone['latitude']??null,$zone['longitude']??null);
                $r=$zone['radius_metres']??null;
                if ($p===null || !is_numeric($r) || !is_finite((float)$r) || (float)$r<=0 || (float)$r>5000) continue;
                $px=400+2*($p['x']-$location['x']); $py=250-2*($p['y']-$location['y']);
                $radius=2*(float)$r/cos(deg2rad($p['lat']));
                $html.='<circle class="office-building-map-zone" data-zone-lat="'.$h($p['lat']).'" data-zone-lon="'.$h($p['lon']).'" data-zone-radius="'.$h($r).'" cx="'.$h($px).'" cy="'.$h($py).'" r="'.$h($radius).'"><title>'.$h($zone['zone_name']).'</title></circle>';
            }
            if ($token!=='') $html.='<circle class="office-building-map-draft" data-zone-preview visibility="hidden" cx="400" cy="250" r="'.$h(50/cos(deg2rad($location['lat']))).'"/>';
            $html.='</svg></div><div class="office-building-map-tools"><label>Kaartbereik <select data-map-scale><option value="1">Gebouw</option><option value="2">Omgeving</option><option value="4">Wijk</option><option value="8">Ruim gebied</option><option value="32">Regio</option></select></label><small>Bron: PDOK</small></div>';
        }
        $html.='</div><div class="office-building-zone-panel"><h3>Actieve zones</h3>';
        if ($zones===null) $html.='<p>Zonegegevens tijdelijk niet beschikbaar.</p>';
        elseif ($zones===[]) $html.='<p>Nog geen zones geregistreerd.</p>';
        else {
            $html.='<ul class="office-building-zone-list">';
            foreach ($zones as $zone) $html.='<li><strong>'.$h($zone['zone_name']).'</strong> · '.$h($zone['radius_metres']).' m</li>';
            $html.='</ul>';
        }
        if ($location!==null && $token!=='') {
            $html.='<h3>Zone toevoegen</h3><p>Klik op de kaart of wijzig de zonegegevens om een nieuwe zone te tekenen. De oranje cirkel is het onopgeslagen concept.</p>';
            $html.='<form data-zone-form method="post" action="/office-test/gebouwen?id='.$buildingId.'"><input type="hidden" name="building_action" value="create_map_zone"><input type="hidden" name="csrf_token" value="'.$h($token).'">';
            $html.='<label>Zonenaam <input name="zone_name" maxlength="160" required placeholder="Bijv. Werkgebied"></label><label>Straal (m) <input name="radius_metres" type="number" min="1" max="5000" step="1" value="25" required></label>';
            $html.='<details><summary>Coördinaten handmatig aanpassen</summary><label>Breedtegraad <input name="latitude" type="number" min="50.7" max="53.8" step="0.0000001" value="'.$h(number_format($location['lat'],7,'.','')).'" required></label><label>Lengtegraad <input name="longitude" type="number" min="3" max="7.4" step="0.0000001" value="'.$h(number_format($location['lon'],7,'.','')).'" required></label></details>';
            $html.='<button type="submit">Zone opslaan</button><button type="reset">Annuleren</button><p data-map-notice role="status"></p></form>';
        } elseif ($location!==null && $zones!==null) $html.='<p>Alleen bekijken. Voor zoneopslag zijn projectbeheerrechten en de bestaande Office-test zoneactivering nodig.</p>';
        return $html.'</div></div></section>';
    }
}
