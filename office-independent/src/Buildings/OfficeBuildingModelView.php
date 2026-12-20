<?php
declare(strict_types=1);
namespace Brebo\Office\Buildings;

final class OfficeBuildingModelView
{
    public static function render(int $building,array $snapshot,array $elements,bool $manage,bool $ready,string $token): string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $json=static fn(array $v):string=>$h(json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $html='<section id="gebouwmodel" data-building-model data-model="'.$json($snapshot['model']).'" data-elements="'.$json(array_values($elements)).'" data-manage="'.($manage?'1':'0').'"><h2>3D-gebouwmodel</h2>'
            .'<p>Concept · revisie '.(int)$snapshot['revision'].' · lokale gebouwcoördinaten in mm. Niet vrijgegeven voor productie of calculatie.</p>'
            .(!$ready?'<p role="status">Centrale modelopslag is nog niet geïnstalleerd. Concepten kunnen als JSON worden geëxporteerd.</p>':'')
            .'<div class="office-building-model-layout"><div><div class="office-building-model-stage"><canvas data-model-canvas width="960" height="600" aria-label="Draaibaar draadmodel van het gebouw"></canvas></div>'
            .'<div class="office-building-map-tools"><button type="button" data-view="iso">3D</button><button type="button" data-view="front">Voor</button><button type="button" data-view="side">Zij</button><button type="button" data-view="top">Boven</button><button type="button" data-zoom="-1">−</button><button type="button" data-zoom="1">+</button><button type="button" data-view="iso" data-reset>Passend</button></div>'
            .'<p data-model-notice role="status"></p><h3>Posities</h3><div data-position-list></div><noscript>JavaScript is nodig voor de 3D-weergave.</noscript></div><div>';
        if ($manage) {
            $html.='<h3>Gebouwomhulling</h3><p>Neem de gecontroleerde maten over van een tekening of opname.</p><div class="office-building-model-fields">';
            foreach (['width'=>'Breedte X','depth'=>'Diepte Y','height'=>'Hoogte Z'] as $name=>$label) $html.='<label>'.$label.' (mm)<input type="number" min="1" max="10000000" step="1" data-envelope="'.$name.'"></label>';
            $html.='</div><button type="button" data-envelope-apply>Omhulling toepassen</button><details><summary>Tekening of foto als lokale referentie</summary><p>Gebruik uitsluitend een rechte, frontale gevelafbeelding zonder perspectief. Kalibreer linksboven en rechtsonder op de ingevoerde gevelmaat, markeer daarna twee hoekpunten van een bouwdeel. Alleen lokaal zichtbaar; geen automatische herkenning of upload.</p><input type="file" accept="image/png,image/jpeg,image/webp" data-reference-file aria-label="Referentieafbeelding"><img class="office-building-model-reference" data-reference-image alt="Lokale referentie" hidden><div class="office-building-map-tools"><button type="button" data-trace-calibrate>Gevel kalibreren</button><button type="button" data-trace-opening>Opening markeren</button></div><p data-trace-status role="status"></p></details>'
                .'<h3>Positie toevoegen of bewerken</h3><label>Bestaand bouwdeel<select data-element><option value="">Selecteer bouwdeel</option>';
            foreach ($elements as $e) $html.='<option value="'.$e['id'].'">'.$h($e['code'].' — '.$e['description'].' ('.$e['quantity'].' '.$e['unit'].')').'</option>';
            $html.='</select></label><div class="office-building-model-fields"><label>Unieke positiecode<input data-position maxlength="64" placeholder="K01-01"></label><label>Bronverwijzing<input data-source-label maxlength="160" placeholder="Tekeningnummer / foto / opname"></label>';
            foreach(['x'=>'X','y'=>'Y','z'=>'Z','width'=>'Breedte','depth'=>'Diepte','height'=>'Hoogte'] as $name=>$label) $html.='<label>'.$label.' (mm)<input type="number" min="'.(in_array($name,['x','y','z'],true)?'0':'1').'" max="10000000" step="1" data-geometry="'.$name.'"></label>';
            $html.='</div><details><summary>Measure-observaties importeren</summary><p>Open een JSON-meetbestand of plak handmatige observaties (manual, manual_tape of manual_laser) voor één opening. Geen automatische synchronisatie of LiDAR. Middenmaten zijn een conceptvoorstel; controleer het oorspronkelijke meetbewijs.</p><label>Meetbestand (JSON)<input type="file" accept=".json,application/json" data-measure-file></label><textarea data-measure rows="5" aria-label="Measure JSON"></textarea><button type="button" data-measure-apply>Meetvoorstel overnemen</button><button type="button" data-measure-clear>Meetvoorstel wissen</button><p data-measure-status role="status"></p></details>'
                .'<div class="office-building-map-tools"><button type="button" data-position-apply>Positie toepassen</button><button type="button" data-position-new>Nieuwe positie</button><button type="button" data-place-graphic aria-pressed="false">Grafisch plaatsen</button></div>'
                .'<p>Kies Voor, Zij of Boven. Vul de maten en de niet zichtbare as in (Y, X of Z). Kies Grafisch plaatsen en klik op het gewenste middelpunt. De derde as en de maten blijven gelijk.</p>'
                .'<div class="office-building-map-tools"><button type="button" data-model-export>Concept exporteren</button><label>Concept importeren <input type="file" accept=".json,application/json" data-model-import></label></div>';
            if ($ready&&$token!=='') $html.='<form method="post" action="/office-test/gebouwen?id='.$building.'&amp;tab=gebouwmodel" data-model-save><input type="hidden" name="action" value="save_building_model"><input type="hidden" name="csrf_token" value="'.$h($token).'"><input type="hidden" name="revision" value="'.(int)$snapshot['revision'].'"><input type="hidden" name="model_json" data-model-json><button type="submit" disabled data-save-button>Conceptrevisie opslaan</button></form>';
        } else $html.='<p>Alleen lezen. Een projectbeheerder kan posities vastleggen.</p>';
        return $html.'</div></div></section>';
    }
}
