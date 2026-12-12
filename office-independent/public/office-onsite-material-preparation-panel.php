<?php
declare(strict_types=1);

// Called only from the existing authorized project-manager release screen.
if(!isset($db,$operatorId,$projectId,$node,$nodeId,$h))return;
require_once dirname(__DIR__).'/src/WorkingBudget/OfficeProjectMaterialPreparation.php';
echo '<details class="project-panel"><summary><strong>Materiaal- en zaagvoorbereiding uit werkbegroting</strong></summary>';
$prep=null;
try{
    $prep=(new \Brebo\Office\WorkingBudget\OfficeProjectMaterialPreparation($db))->forWorkPackage($operatorId,$projectId,$nodeId,(int)$node['revision']);
    if($prep===null){
        echo '<p>Geen vergrendelde uitvoeringsgrondslag met materiaalgegevens beschikbaar. Er wordt niets uit een actuele conceptcalculatie overgenomen.</p>';
    }else{
        echo '<p>Werkbegroting #'.$h($prep['baseline_id']).' · versie '.$h($prep['baseline_version']).' · geaccepteerde calculatiebron '.$h(substr($prep['source_sha256'],0,12)).'.</p>';
        echo '<p class="project-muted">Dit is de geaccepteerde materiaalbehoefte van het volledige project, nog niet toegedeeld aan dit werkpakket. Controleer scope en actuele netto zaagmaten. Er is niets vrijgegeven, besteld of gewijzigd.</p>';
        if($prep['material_count']>count($prep['materials']))echo '<p role="status">Getoond: '.count($prep['materials']).' van '.$h($prep['material_count']).' materiaalregels. Geen volledige stuklijst.</p>';
        echo '<table><thead><tr><th>Geaccepteerde materiaalregel</th><th>Artikel / prijsrevisie</th><th>Fysieke begrotingshoeveelheid</th><th>Netto receptbasis</th><th>Benodigd recept</th><th>Voorbereiding</th></tr></thead><tbody>';
        foreach($prep['materials'] as $material){
            $basis=$material['cutting_basis'];$unit=$material['unit']??'';
            echo '<tr><td>'.$h($material['description']).' <small>Bron #'.$h($material['source_row_id']).'</small></td><td>'.$h($material['article_code']??'Onbekend').($material['price_revision_id']===null?'':' · #'.$h($material['price_revision_id'])).'</td>';
            foreach(['physical_quantity','recipe_base_quantity','recipe_required_quantity'] as $field)echo '<td>'.($material[$field]===null?'Onbekend':$h($material[$field].' '.$unit)).'</td>';
            echo '<td>';
            if($basis===null)echo 'Gecontroleerde zaaggrondslag ontbreekt.';
            else{
                echo '<strong>Receptbasis — niet vrijgegeven</strong><br>Gebouw #'.$h($basis['building_id']).' · bouwdeel #'.$h($basis['element_id']).' · revisie '.$h($basis['element_revision']).'.<br>'.$h($basis['element_count']).' elementen · '.$h($basis['width_mm']).' × '.$h($basis['height_mm']).' mm.<br>Netto omtrek '.$h(bcdiv((string)$basis['net_perimeter_mm'],'1000',3)).' m. Geen definitieve zaagmaten, zaagverlies of handelslengtes vastgesteld.';
            }
            echo '</td></tr>';
        }
        if($prep['materials']===[])echo '<tr><td colspan="6">Geen opgenomen materiaalregels in de geaccepteerde uitvoeringsgrondslag.</td></tr>';
        echo '</tbody></table><p>Voeg na technische controle de definitieve stuk-/zaaglijst als afzonderlijk projectdocument toe en selecteer de exacte bronregel en het document bij Technische beoordeling hieronder. Toewijzing geldt voor één volledige materiaalregel; geen verdeling over meerdere werkpakketten. Alleen de geselecteerde medewerkers ontvangen de vrijgegeven revisie.</p>';
    }
}catch(Throwable $e){echo '<p role="status">De geaccepteerde materiaalgrondslag is niet beschikbaar. De bestaande handmatige werkpakketvrijgave blijft beschikbaar.</p>';}
echo '</details>';
