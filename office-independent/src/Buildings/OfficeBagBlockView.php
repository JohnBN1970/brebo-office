<?php
declare(strict_types=1);
namespace Brebo\Office\Buildings;
final class OfficeBagBlockView {
    public static function render(int $buildingId, array $location, array $pands, array $selected, ?array $rows, bool $ready, string $csrf): string {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $url='/office-test/gebouwen';
        $html='<div class="office-bag-block"><h3>Importeren uit BAG</h3><p>Selecteer één of meer panden op de kaart of in de lijst. Controleer daarna de gevonden woningen.</p>';
        $html.='<form method="get" action="'.$url.'" data-bag-pand-form><input type="hidden" name="id" value="'.$buildingId.'"><input type="hidden" name="tab" value="woningen"><input type="hidden" name="bag_search" value="1">';
        $html.='<div class="office-building-map-layout"><div class="office-building-map-stage"><img src="'.$h(OfficeBuildingHeaderMap::mapUrl($location)).'" alt="PDOK-luchtfoto van het selectiegebied" width="800" height="500" referrerpolicy="no-referrer"><svg viewBox="0 0 800 500" data-bag-map aria-hidden="true">';
        $bounds=OfficeBagBlockLookup::bounds($location['lat'],$location['lon']);
        foreach ($pands as $id=>$pand) foreach (OfficeBagBlockLookup::paths($pand,$bounds) as $path) $html.='<path class="office-bag-pand'.(in_array((string)$id,$selected,true)?' is-selected':'').'" data-bag-pand="'.$h($id).'" d="'.$h($path).'"><title>Pand '.$h($id).'</title></path>';
        $html.='</svg></div><div class="office-bag-pand-list">';
        foreach ($pands as $id=>$pand) $html.='<label><input type="checkbox" name="bag_pand[]" value="'.$h($id).'"'.(in_array((string)$id,$selected,true)?' checked':'').'> Pand '.$h($id).' · '.$h($pand['year']?:'onbekend').' · '.$h($pand['count']).' verblijfsobjecten</label>';
        if (!$pands) $html.='<p>Geen panden met verblijfsobjecten gevonden.</p>';
        $html.='</div></div><button>Woningen ophalen</button></form>';
        if ($rows!==null) {
            $html.='<h3>Gevonden woningen ('.count($rows).')</h3><p>Verdiepingen en portieken worden niet door BAG bepaald. Alleen hoofdadressen van woonfuncties; controleer de status.</p>';
            if (!$ready) $html.='<p role="status">Voorvertoning beschikbaar. Permanente BAG-opslag vereist de gecontroleerde database-uitbreiding.</p>';
            $html.='<form method="post" action="'.$url.'?id='.$buildingId.'&amp;tab=woningen"><input type="hidden" name="building_action" value="import_bag_dwellings"><input type="hidden" name="csrf_token" value="'.$h($csrf).'">';
            foreach ($selected as $id) $html.='<input type="hidden" name="bag_pand[]" value="'.$h($id).'">';
            $html.='<div class="office-building-projects"><table><thead><tr><th>Importeren</th><th>Adres</th><th>Oppervlakte</th><th>Status</th></tr></thead><tbody>';
            foreach ($rows as $id=>$row) $html.='<tr><td><input type="checkbox" aria-label="Selecteer '.$h($row['street'].' '.$row['number']).'" name="bag_vbo[]" value="'.$h($id).'"'.($ready?'':' disabled').'></td><td>'.$h($row['street'].' '.$row['number'].', '.$row['postal'].' '.$row['city']).'</td><td>'.$h($row['area']??'Onbekend').' m²</td><td>'.$h($row['status']).'</td></tr>';
            $html.='</tbody></table></div><button'.(!$ready||!$rows?' disabled':'').'>Geselecteerde woningen importeren</button></form>';
        }
        return $html.'</div>';
    }
}
