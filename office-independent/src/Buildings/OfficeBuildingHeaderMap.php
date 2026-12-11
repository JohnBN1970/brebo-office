<?php
declare(strict_types=1);

namespace Brebo\Office\Buildings;

/** Building dossier map: official regional background and building-owned circular clock zones. */
final class OfficeBuildingHeaderMap
{
    private const R = 6378137.0;

    public static function location(mixed $latitude, mixed $longitude, string $source='nl'): ?array
    {
        if (OfficeBuildingMapCards::mapUrl($latitude,$longitude,$source)===null) return null;
        $lat=(float)$latitude;
        $lon=(float)$longitude;
        return ['source'=>$source,'lat'=>$lat,'lon'=>$lon,'x'=>self::R*deg2rad($lon),
            'y'=>self::R*log(tan(M_PI/4+deg2rad($lat)/2))];
    }

    public static function mapUrl(array $location): string
    {
        return OfficeBuildingMapCards::mapUrl($location['lat'],$location['lon'],$location['source']??'nl',800,500,200,125) ?? '';
    }

    public static function render(int $buildingId, ?array $location, ?array $zones, string $token, ?string $editId=null): string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $source=$location['source']??'nl';
        $provider=$source==='be'?'Digitaal Vlaanderen':'PDOK';
        [$minLat,$maxLat,$minLon,$maxLon]=OfficeBuildingMapCards::bounds($source);
        $edit=null;
        if ($token!=='' && $location!==null && $editId!==null) {
            foreach ($zones??[] as $z) if ((string)($z['id']??'')===$editId && isset($z['revision']) && self::location($z['latitude']??null,$z['longitude']??null,$source)!==null) {$edit=$z;break;}
        }
        $url='/office-test/gebouwen?id='.$buildingId.'&amp;tab=gebouwkaart';
        $html='<section id="gebouwkaart" class="office-building-header-map"><h2>Gebouwkaart en zones</h2>';
        $html.='<div class="office-building-map-layout"><div>';
        if ($location===null) {
            $html.='<p role="status">Geen geldige kaartlocatie. <a href="/office-test/gebouwen?id='.$buildingId.'&amp;tab=locatie">Koppel eerst het adres.</a></p>';
        } else {
            $html.='<div class="office-building-map-stage" data-building-map data-country="'.$h($source).'" data-x="'.$h($location['x']).'" data-y="'.$h($location['y']).'">';
            $html.='<img data-map-image src="'.$h(self::mapUrl($location)).'" alt="'.$h($provider).'-luchtfoto van het gebouw" width="800" height="500" referrerpolicy="no-referrer">';
            $html.='<svg data-map-overlay viewBox="0 0 800 500" aria-hidden="true"><circle class="office-building-map-centre" cx="400" cy="250" r="5"/>';
            foreach ($zones??[] as $zone) {
                if ($edit!==null && (string)($zone['id']??'')===(string)$edit['id']) continue;
                $p=self::location($zone['latitude']??null,$zone['longitude']??null,$source);
                $r=$zone['radius_metres']??null;
                if ($p===null || !is_numeric($r) || !is_finite((float)$r) || (float)$r<=0 || (float)$r>5000) continue;
                $px=400+2*($p['x']-$location['x']); $py=250-2*($p['y']-$location['y']);
                $radius=2*(float)$r/cos(deg2rad($p['lat']));
                $html.='<circle class="office-building-map-zone" data-zone-lat="'.$h($p['lat']).'" data-zone-lon="'.$h($p['lon']).'" data-zone-radius="'.$h($r).'" cx="'.$h($px).'" cy="'.$h($py).'" r="'.$h($radius).'"><title>'.$h($zone['zone_name']).'</title></circle>';
            }
            if ($token!=='') $html.='<circle class="office-building-map-draft" data-zone-preview visibility="hidden" cx="400" cy="250" r="'.$h(50/cos(deg2rad($location['lat']))).'"/>';
            $html.='</svg></div><div class="office-building-map-tools"><label>Kaartbereik <select data-map-scale><option value="1">Gebouw</option><option value="2">Omgeving</option><option value="4">Wijk</option><option value="8">Ruim gebied</option><option value="32">Regio</option></select></label><small>Bron: '.$h($provider).'</small></div>';
        }
        $html.='</div><div class="office-building-zone-panel"><h3>Actieve zones</h3>';
        if ($zones===null) $html.='<p>Zonegegevens tijdelijk niet beschikbaar.</p>';
        elseif ($zones===[]) $html.='<p>Nog geen zones geregistreerd.</p>';
        else {
            $html.='<ul class="office-building-zone-list">';
            foreach ($zones as $zone) {
                $html.='<li><strong>'.$h($zone['zone_name']).'</strong> · '.$h($zone['radius_metres']).' m';
                if ($token!=='' && isset($zone['id'],$zone['revision'])) {
                    $html.=' <a href="'.$url.'&amp;zone_edit='.$h($zone['id']).'#gebouwkaart">Aanpassen</a>';
                    $html.='<details><summary>Verwijderen</summary><p>Deactiveer deze zone voor alle gekoppelde projecten. Eerdere klokregistraties blijven behouden.</p><form method="post" action="'.$url.'"><input type="hidden" name="building_action" value="remove_map_zone"><input type="hidden" name="csrf_token" value="'.$h($token).'"><input type="hidden" name="zone_id" value="'.$h($zone['id']).'"><input type="hidden" name="zone_revision" value="'.$h($zone['revision']).'"><button type="submit">Zone definitief deactiveren</button></form></details>';
                }
                $html.='</li>';
            }
            $html.='</ul>';
        }
        if ($location!==null && $token!=='') {
            $html.='<h3>'.($edit===null?'Zone toevoegen':'Zone aanpassen').'</h3><p>Klik op de kaart of wijzig de zonegegevens. De oranje cirkel is het onopgeslagen concept.</p>';
            $html.='<form data-zone-form'.($edit===null?'':' data-zone-edit'). ' method="post" action="'.$url.'"><input type="hidden" name="building_action" value="'.($edit===null?'create_map_zone':'update_map_zone').'"><input type="hidden" name="csrf_token" value="'.$h($token).'">';
            if ($edit!==null) $html.='<input type="hidden" name="zone_id" value="'.$h($edit['id']).'"><input type="hidden" name="zone_revision" value="'.$h($edit['revision']).'">';
            $html.='<label>Zonenaam <input name="zone_name" maxlength="160" required value="'.$h($edit['zone_name']??'').'" placeholder="Bijv. Werkgebied"></label><label>Straal (m) <input name="radius_metres" type="number" min="1" max="5000" step="0.01" value="'.$h($edit['radius_metres']??25).'" required></label>';
            $html.='<details><summary>Coördinaten handmatig aanpassen</summary><label>Breedtegraad <input name="latitude" type="number" min="'.$h($minLat).'" max="'.$h($maxLat).'" step="0.0000001" value="'.$h(number_format((float)($edit['latitude']??$location['lat']),7,'.','')).'" required></label><label>Lengtegraad <input name="longitude" type="number" min="'.$h($minLon).'" max="'.$h($maxLon).'" step="0.0000001" value="'.$h(number_format((float)($edit['longitude']??$location['lon']),7,'.','')).'" required></label></details>';
            $html.='<button type="submit">Zone opslaan</button>'.($edit===null?'<button type="reset">Annuleren</button>':'<a href="'.$url.'#gebouwkaart">Annuleren</a>').'<p data-map-notice role="status"></p></form>';
        } elseif ($location!==null && $zones!==null) $html.='<p>Alleen bekijken. Voor zoneopslag zijn projectbeheerrechten en de bestaande Office-test zoneactivering nodig.</p>';
        return $html.'</div></div></section>';
    }
}
