<?php
declare(strict_types=1);
// Included only inside the authenticated workbench, never as a public route.
if (!isset($repo,$draft,$actor,$rights,$h,$csrf,$expectedRevision,$workbenchUrl)) return;
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcGlassHandoff.php';
require_once dirname(__DIR__).'/src/Calculation/OfficeGlassSupplierKnowledge.php';
echo '<section id="calc-glass-source" class="panel"><h3>Glasmodule</h3>';
echo '<p>Neem technisch vrijgegeven glasposities over in de werkbegroting. Maten, glastype, materiaalbron en normtijden blijven aan de glasstaat gekoppeld.</p>';
echo \Brebo\Office\Calculation\OfficeGlassSupplierKnowledge::render();
try {
    $glassBatch=\Brebo\Office\Calculation\OfficeCalcGlassHandoff::forDraft($actor,$draft,$collaboration??null);
    if($glassBatch===null||!$repo::linkedRecipesAvailable()){
        echo '<p role="status">Er is nog geen gecontroleerde glasstaat voor deze calculatie beschikbaar. Er worden geen aannames of ongeprijsde glasregels toegevoegd.</p></section>';
        return;
    }
    $glassGroups=[];
    foreach($recipeGroups as $group)if(isset($group['glass_origin']))$glassGroups[$group['instance_id']]=$group['glass_origin'];
    foreach($glassBatch['positions'] as $position){
        $scopeLabels=['supply'=>'Leveren','install'=>'Monteren','supply_install'=>'Leveren en monteren'];
        $prior=$glassGroups[$position['instance']]??null;
        $needsMaterial=$position['scope']!=='install';$needsLabor=$position['scope']!=='supply';
        $options=[];
        if($needsMaterial&&$catalog!==null&&$materialSource!==null){
            $priceQuantity=\Brebo\Office\Calculation\OfficeCalcGlassHandoff::materialQuantity($position);
            foreach($catalog->search($position['price']['supplier_article_no'],null,$glassBatch['price_date'],0,true,$priceQuantity) as $candidate){
                try{
                    $choice=$materialSource->choose((string)$actor,(int)$candidate['supplier_article_id'],(int)$candidate['price_id'],$glassBatch['price_date'],$priceQuantity);
                    if(\Brebo\Office\Calculation\OfficeCalcGlassHandoff::matchesPrice($position,$choice))$options[]=$candidate;
                }catch(DomainException){continue;}
            }
        }
        echo '<article class="calc-recipe-template"><h4>'.$h($position['position_code'].' · '.$position['composition']).'</h4><p>'.$h((string)$position['quantity'].' st × '.$position['width_mm'].' × '.$position['height_mm'].' mm · '.$position['area_total_m2'].' m² · '.$scopeLabels[$position['scope']]).'</p>';
        echo '<p class="muted">Glasproduct '.$h($position['product_code']).' · bouwdeel #'.(int)$position['target_element_id'].' · bronrevisie '.$h(substr($position['approval_checksum'],0,12)).'</p>';
        if($needsMaterial)echo '<p>Materiaalbron: '.$h($position['price']['supplier'].' · '.$position['price']['supplier_article_no'].' · € '.$position['price']['net_price'].'/m²').'</p>';
        if($needsMaterial&&\Brebo\Office\Calculation\OfficeGlassSupplierKnowledge::appliesTo($position['price']['supplier'])){
            echo '<p class="calc-alert">Vandaglas: de geselecteerde bronprijs betreft alleen materiaal. Controleer actuele modeltoeslag, minimum berekeningsoppervlak, transport en verpakking afzonderlijk op orderniveau. De historische toeslagen worden niet automatisch bijgeteld.</p>';
        }
        if($prior!==null&&$prior['position']===$position&&$prior['price_date']===$glassBatch['price_date']){
            echo '<p role="status">Deze bronversie is al overgenomen. Bestaande regels blijven behouden.</p></article>';continue;
        }
        if($needsMaterial&&$options===[]){
            echo '<p class="calc-alert" role="status">Geen bijbehorende actuele, beoordeelde prijs in de native prijslijst; positie niet overgenomen.</p></article>';continue;
        }
        $activeRates=array_values(array_filter($laborRates??[],static fn(array $rate):bool=>(int)$rate['active']===1&&bccomp((string)$rate['hourly_rate'],'0',4)>0));
        if($needsLabor&&$activeRates===[]){
            echo '<p class="calc-alert" role="status">Geen actueel arbeidstarief beschikbaar.</p></article>';continue;
        }
        echo '<form method="post" action="'.$workbenchUrl.'#calc-glass-source"><input type="hidden" name="action" value="apply_glass_position"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><input type="hidden" name="batch_sha256" value="'.$h($glassBatch['sha256']).'"><input type="hidden" name="position_id" value="'.(int)$position['position_id'].'">';
        if($needsMaterial){
            echo '<label>Beoordeelde materiaalprijs <select name="material_choice" required><option value="">Kies prijsversie</option>';
            foreach($options as $option)echo '<option value="'.(int)$option['supplier_article_id'].':'.(int)$option['price_id'].'">'.$h($option['supplier'].' · '.$option['article_code'].' · € '.$option['net_price']).'</option>';
            echo '</select></label>';
        }
        if($needsLabor){
            echo '<label>Arbeidstarief <select name="rate_code" required><option value="">Kies tarief</option>';
            foreach($activeRates as $rate)echo '<option value="'.$h((string)$rate['code']).'">'.$h($rate['description'].' · € '.$rate['hourly_rate'].'/uur').'</option>';
            echo '</select></label>';
        }
        echo '<label><input type="checkbox" name="confirmed" value="1" required> Ik bevestig de bouwdeelbron, opdrachtscope en prijspeildatum.</label><button type="submit">'.($prior===null?'Glaspositie overnemen':'Glaspositie als revisie bijwerken').'</button></form></article>';
    }
}catch(DomainException $e){echo '<p class="calc-alert" role="alert">'.$h($e->getMessage()).'</p>';}
catch(Throwable){echo '<p class="calc-alert" role="alert">Glasbron tijdelijk niet beschikbaar. Er is niets gewijzigd.</p>';}
echo '</section>';
