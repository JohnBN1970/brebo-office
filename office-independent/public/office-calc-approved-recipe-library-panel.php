<?php
declare(strict_types=1);
// Only inside the authenticated recipe workbench; existing comparison reader owns all ACLs.
if(!isset($h,$draft,$workbenchUrl))return;
if(!is_array($comparison??null)||empty($comparison['references_available'])){
    echo '<section id="calc-recipe-library" class="panel"><h3>Receptenbibliotheek · goedgekeurde referenties</h3><p role="status">Goedgekeurde referenties zijn voor deze calculatie momenteel niet beschikbaar. Controleer de bestaande referentiebron en toegangsrechten.</p></section>';
    return;
}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcApprovedRecipeLibrary.php';
$libraryReference=$comparison['from'];
$libraryOptions=$comparison['references']['options']??[];
if(isset($libraryReference['reference'])&&!in_array($libraryReference['selector'],array_column($libraryOptions,'selector'),true))
    $libraryOptions[]=['selector'=>$libraryReference['selector'],'label'=>$libraryReference['label'],'unavailable'=>false];
echo '<details class="calc-section" id="calc-recipe-library"'.(isset($libraryReference['reference'])?' open':'').'><summary>Receptenbibliotheek · goedgekeurde referenties</summary><section class="panel">';
echo '<p>Bekijk de versievaste recepten uit andere goedgekeurde calculaties waarvoor je leesrecht hebt. Normen, formules, materiaalbronnen en vijf historische kostencomponenten blijven gescheiden van nieuwe projecthoeveelheden en actuele prijzen. Dit overzicht is alleen-lezen.</p>';
echo '<form method="get" action="'.$h($workbenchUrl).'#calc-recipe-library"><input type="hidden" name="draft_id" value="'.(int)$draft.'"><input type="hidden" name="compare_to" value="current"><div class="calc-recipe-fields"><label>Zoek een goedgekeurde referentie<input type="search" name="compare_reference_search" maxlength="120" value="'.$h($comparison['references']['search']??'').'" placeholder="Dossier of offertenummer"></label><label>Exacte offerteversie<select name="compare_from"><option value="current">Kies een referentie</option>';
foreach($libraryOptions as $option)echo '<option value="'.$h($option['selector']).'"'.($libraryReference['selector']===$option['selector']?' selected':'').(!empty($option['unavailable'])?' disabled':'').'>'.$h($option['label']).'</option>';
echo '</select></label></div><div class="calc-form-actions"><button type="submit">Zoeken / recepten bekijken</button></div></form>';
$libraryPage=(int)($comparison['references']['page']??1);$libraryPages=(int)($comparison['references']['pages']??1);
$libraryLink=static function(int $page)use($workbenchUrl,$draft,$comparison,$libraryReference):string{
    return $workbenchUrl.'?'.http_build_query(['draft_id'=>$draft,'compare_from'=>$libraryReference['selector'],
        'compare_to'=>'current','compare_reference_search'=>$comparison['references']['search']??'','compare_reference_page'=>$page],'','&',PHP_QUERY_RFC3986).'#calc-recipe-library';
};
echo '<p class="muted">'.(int)($comparison['references']['count']??0).' toegankelijke offerteversies · pagina '.$libraryPage.' van '.$libraryPages.'</p>';
if((int)($comparison['references']['count']??0)===0)echo '<p role="status">Geen toegankelijke goedgekeurde offerteversies gevonden.</p>';
if($libraryPage>1)echo '<a href="'.$h($libraryLink($libraryPage-1)).'">Nieuwere referenties</a> ';
if($libraryPage<$libraryPages)echo '<a href="'.$h($libraryLink($libraryPage+1)).'">Oudere referenties</a>';
if(isset($libraryReference['reference'])){
    try{
        $library=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::fromVerifiedReference($libraryReference);
        echo '<p><strong>'.$h($libraryReference['label']).'</strong> · '.$h($libraryReference['reference']['approval']).'</p>';
        if($library['recipes']===[])echo '<p>Deze exacte offerteversie bevat geen volledig controleerbare bouwdeelrecepten.</p>';
        if($library['unavailable_count']>0)echo '<p class="calc-alert" role="status">Niet alle historische receptgegevens zijn volledig controleerbaar. Onvolledige recepten worden niet aangeboden.</p>';
        require __DIR__.'/office-calc-housing-package-panel.php';
        $libraryCostLabels=['labor'=>'Arbeid','material'=>'Materiaal','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overig'];
        $libraryBasisLabels=['source'=>'Bouwdeelhoeveelheid','item'=>'Aantal elementen','perimeter_m'=>'Omtrek (m)','area_m2'=>'Oppervlakte (m²)','line'=>'Benodigd van bronregel'];
        foreach($library['recipes'] as $candidate){
            echo '<details class="calc-section"><summary>'.$h($candidate['name']).' · '.count($candidate['lines']).' regels · historische directe kosten '.$h($libraryReference['reference']['currency']).' '.$h($candidate['historical_direct_cost']).'</summary>';
            echo '<p>Bronmeeteenheid '.$h($candidate['source_unit']).' · receptversie <code>'.$h(substr($candidate['recipe_snapshot_hash'],0,12)).'</code>. Geen actuele prijs of nieuw projectaantal.</p>';
            $blockers=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::applicationBlockers($candidate);
            if($blockers===[]){
                $applyUrl=$workbenchUrl.'?'.http_build_query(['draft_id'=>$draft,'recipe_id'=>'new','compare_from'=>$candidate['reference_selector'],'compare_to'=>'current','library_recipe'=>$candidate['instance_id']],'','&',PHP_QUERY_RFC3986).'#calc-recipes';
                echo '<p><a href="'.$h($applyUrl).'">Toepassen op nieuw bouwdeel</a></p>';
            }else foreach($blockers as $blocker)echo '<p class="muted">Overname nog geblokkeerd: '.$h($blocker).'</p>';
            if($candidate['review_notes']!==[]){echo '<ul>';foreach($candidate['review_notes'] as $note)echo '<li>'.$h($note).'</li>';echo '</ul>';}
            echo '<div class="calc-scroll"><table><thead><tr><th>Werkzaamheid</th><th>Norm en meetbasis</th><th>Bron</th><th>Verlies / verpakking</th><th>Historische hoeveelheid</th>';
            foreach($libraryCostLabels as $label)echo '<th>'.$h($label).' / eenheid</th>';
            echo '<th>Historische directe kosten</th></tr></thead><tbody>';
            foreach($candidate['lines'] as $line){
                $historical=$line['historical'];
                echo '<tr><td>'.$h($line['description']).'</td><td>'.$h($line['factor']).' '.$h($line['unit']).' / '.$h($libraryBasisLabels[$line['basis']]).($line['parent_line_key']!==null?' ('.$h($line['parent_line_key']).')':'').'</td><td>'.$h($line['norm_source']).' '.$h($line['rate_code']).' '.$h($historical['price_reference']).' '.$h($historical['price_date']).($historical['article_id']!==''?' · artikel '.$h($historical['article_id']).' / prijsversie '.$h($historical['price_id']):'').'</td><td>'.$h($line['loss_pct']).'% / '.$h($line['package_size']).' · '.$h($line['price_basis']).'</td><td>'.$h($historical['quantity']).' '.$h($historical['unit']).'</td>';
                foreach($historical['unit_costs'] as $cost)echo '<td class="numeric">'.$h($cost).'</td>';
                echo '<td class="numeric">'.$h($historical['direct_cost']).'</td></tr>';
            }
            echo '</tbody><tfoot><tr><th colspan="5">Historische componenttotalen</th>';
            foreach($candidate['historical_component_totals'] as $amount)echo '<td class="numeric">'.$h($amount).'</td>';
            echo '<td class="numeric">'.$h($candidate['historical_direct_cost']).'</td></tr></tfoot></table></div></details>';
        }
    }catch(DomainException $error){echo '<p class="calc-alert" role="status">'.$h($error->getMessage()).'</p>';}
}
echo '</section></details>';
