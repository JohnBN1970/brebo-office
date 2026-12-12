<?php
declare(strict_types=1);
// Only within the existing authenticated approved-reference panel.
if(!isset($library,$libraryReference,$h,$draft,$workbenchUrl))return;
$packageModel=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::housingPackages($library);
echo '<section class="panel" id="calc-housing-packages"><h3>Woningtypepakketten</h3><p>Alle controleerbare bouwdeelrecepten van één bronwoningtype in deze exacte offerteversie. Historische bedragen zijn receptkosten voor de oude scope, geen prijs per woning of volledige aanneemsom. Losse en niet-getypeerde kosten worden niet stilzwijgend toegevoegd.</p>';
if($packageModel['untyped_recipe_count']>0)echo '<p class="muted">'.(int)$packageModel['untyped_recipe_count'].' niet-getypeerde recepten blijven afzonderlijk.</p>';
$requestedPackage=is_string($_GET['housing_package']??null)?$_GET['housing_package']:'';
$selectedPackage=null;
foreach($packageModel['packages'] as $pack){
    echo '<details class="calc-section"'.($requestedPackage===$pack['package_hash']?' open':'').'><summary>Brongebouw #'.(int)$pack['source_building_id'].' · woningtype #'.(int)$pack['source_housing_type_id'].' · '.count($pack['recipes']).' recepten</summary>';
    echo '<p>Historische directe receptkosten '.$h($libraryReference['reference']['currency']).' '.$h($pack['historical_direct_cost']).' · pakketversie <code>'.$h(substr($pack['package_hash'],0,12)).'</code></p><ul>';
    foreach($pack['recipes'] as $member)echo '<li>'.$h($member['name']).' · '.$h($member['source_unit']).' · '.count($member['lines']).' regels</li>';
    echo '</ul>';
    if($pack['blockers']!==[])foreach($pack['blockers'] as $blocker)echo '<p class="calc-alert">'.$h($blocker).'</p>';
    elseif(isset($db,$actor,$rights,$csrf,$expectedRevision)){
        $url=$workbenchUrl.'?'.http_build_query(['draft_id'=>$draft,'compare_from'=>$pack['reference_selector'],'compare_to'=>'current','housing_package'=>$pack['package_hash']],'','&',PHP_QUERY_RFC3986).'#calc-housing-packages';
        echo '<p><a href="'.$h($url).'">Volledig woningtypepakket toepassen</a></p>';
        if($requestedPackage===$pack['package_hash'])$selectedPackage=$pack;
    }
    echo '</details>';
}
if($packageModel['packages']===[])echo '<p>Geen controleerbare woningtypepakketten in deze referentie.</p>';
if($selectedPackage===null){echo '</section>';return;}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDwellingSource.php';
$dwellingReader=new \Brebo\Office\Calculation\OfficeCalcDwellingSource($db);
if(!$dwellingReader::available()){echo '<p class="calc-alert">Het woningregister is nog niet vrijgegeven.</p></section>';return;}
$targets=[];$units=array_unique(array_column($selectedPackage['recipes'],'source_unit'));
foreach(($buildingElements??[]) as $entries)foreach($entries as $entry){
    $building=(int)($entry['building_id']??0);$type=(int)($entry['housing_type_id']??0);
    if($building<1||$type<1||!in_array((string)$entry['unit'],$units,true))continue;
    $key=$building.':'.$type;
    if(!isset($targets[$key]))$targets[$key]=['building'=>$building,'type'=>$type,'label'=>($entry['source_building_name']??('Gebouw #'.$building)).' · woningtype #'.$type,'elements'=>[]];
    $targets[$key]['elements'][]=$entry;
}
// Bounds keep the review form and independent building ACL queries manageable.
if(count($targets)>50){echo '<p class="calc-alert">Te veel woningtypen in deze Deal voor één pakketformulier.</p></section>';return;}
foreach($targets as $key=>&$target){
    $availableUnits=array_unique(array_map(static fn(array $e):string=>(string)$e['unit'],$target['elements']));
    if(array_diff($units,$availableUnits)!==[]){unset($targets[$key]);continue;}
    try{$sample=$dwellingReader->choicesForElement($draft,$actor,(int)$target['elements'][0]['id'],$rights);}
    catch(DomainException){unset($targets[$key]);continue;}
    if($sample['dwellings']===[]){unset($targets[$key]);continue;}
    $target['label']=($target['label']).' · '.count($sample['dwellings']).' actieve woningen';
}
unset($target);
$targetKey=is_string($_GET['package_target']??null)?$_GET['package_target']:'';
echo '<h4>Nieuw doelwoningtype kiezen</h4><form method="get" action="'.$h($workbenchUrl).'#calc-housing-packages">';
foreach(['draft_id'=>$draft,'compare_from'=>$selectedPackage['reference_selector'],'compare_to'=>'current','housing_package'=>$selectedPackage['package_hash']] as $name=>$value)
    echo '<input type="hidden" name="'.$name.'" value="'.$h((string)$value).'">';
echo '<label>Doelgebouw en woningtype<select name="package_target" required><option value="">Maak een keuze</option>';
foreach($targets as $key=>$target)echo '<option value="'.$h($key).'"'.($targetKey===$key?' selected':'').'>'.$h($target['label']).'</option>';
echo '</select></label><label>Actuele materialen zoeken<input type="search" name="material_q" value="'.$h($materialQuery??'').'" maxlength="120" placeholder="Optioneel: artikel of leverancier"></label><button type="submit">Woningtype en prijsbronnen laden</button></form>';
if($targets===[])echo '<p>Geen toegankelijk woningtype met passende bronmeeteenheden en actieve woningen.</p>';
if(!isset($targets[$targetKey])){echo '</section>';return;}
$target=$targets[$targetKey];
if(count($target['elements'])>100){echo '<p class="calc-alert">Te veel bouwdelen voor één pakketformulier.</p></section>';return;}
$choices=[];$dwellingList=null;
try{
    foreach($target['elements'] as $entry){
        $selection=$dwellingReader->choicesForElement($draft,$actor,(int)$entry['id'],$rights);
        if($selection['building_id']!==$target['building']||$selection['housing_type_id']!==$target['type'])throw new DomainException('Het doelwoningtype is gewijzigd.');
        if($dwellingList!==null&&$dwellingList!==$selection['dwellings'])throw new DomainException('Het woningregister is gewijzigd tijdens het laden.');
        $dwellingList=$selection['dwellings'];
        $choices[]=['element'=>$entry,'identity'=>$selection['element_id'].':'.$selection['element_revision'].':'.$selection['source_hash']];
    }
}catch(DomainException $error){echo '<p class="calc-alert">'.$h($error->getMessage()).'</p></section>';return;}
if($dwellingList===null||count($dwellingList)>100){echo '<p class="calc-alert">Gebruik voor meer dan honderd woningen een afzonderlijke gecontroleerde selectie per recept.</p></section>';return;}
$posted=is_array($_POST['package']??null)&&($_POST['package']['package_hash']??null)===$selectedPackage['package_hash']?$_POST['package']:[];
$actionUrl=$workbenchUrl.'?'.http_build_query(['compare_from'=>$selectedPackage['reference_selector'],'compare_to'=>'current',
    'housing_package'=>$selectedPackage['package_hash'],'package_target'=>$targetKey,'material_q'=>$materialQuery??''],'','&',PHP_QUERY_RFC3986).'#calc-housing-packages';
echo '<form method="post" id="calc-housing-package-form" action="'.$h($actionUrl).'">';
foreach(['action'=>'apply_housing_recipe_package','draft_id'=>$draft,'csrf'=>$csrf,'expected_revision'=>$expectedRevision,
    'package[selector]'=>$selectedPackage['reference_selector'],'package[package_hash]'=>$selectedPackage['package_hash'],
    'package[target_building_id]'=>$target['building'],'package[target_housing_type_id]'=>$target['type']] as $name=>$value)
    echo '<input type="hidden" name="'.$h($name).'" value="'.$h((string)$value).'">';
echo '<p>Kies de woningen waarop alle pakketonderdelen van toepassing zijn. De nieuwe aantallen worden per recept ingevuld. Oude adressen en afwijkingen worden niet gekopieerd. Pas individuele afwijkingen na opslag aan in de bestaande recepteditor. Controleer of geen werkzaamheden dubbel zijn begroot.</p><fieldset><legend>Concrete woningen</legend>';
$selectedIds=is_array($posted['dwelling_ids']??null)?array_map('strval',array_filter($posted['dwelling_ids'],'is_scalar')):[];
foreach($dwellingList as $dwelling)echo '<label><input type="checkbox" name="package[dwelling_ids][]" value="'.(int)$dwelling['id'].'"'.(in_array((string)$dwelling['id'],$selectedIds,true)?' checked':'').'> '.$h($dwelling['code']).'</label> ';
echo '</fieldset>';
$scalar=static fn(mixed $v):string=>is_scalar($v)?(string)$v:'';
foreach($selectedPackage['recipes'] as $member){
    $id=$member['instance_id'];$prefix='package[members]['.$id.']';
    $old=is_array($posted['members'][$id]??null)?$posted['members'][$id]:[];
    echo '<fieldset class="panel"><legend>'.$h($member['name']).'</legend>';
    foreach($member['review_notes'] as $note)echo '<p class="muted">'.$h($note).'</p>';
    echo '<div class="calc-recipe-fields"><label>Doelbouwdeel<select name="'.$h($prefix.'[element]').'" required><option value="">Kies hetzelfde meettype</option>';
    foreach($choices as $choice){
        $entry=$choice['element'];if((string)$entry['unit']!==$member['source_unit'])continue;
        echo '<option value="'.$h($choice['identity']).'"'.(($old['element']??null)===$choice['identity']?' selected':'').'>'.$h(($entry['element_code']??('#'.$entry['id'])).' · '.$entry['description'].' · '.$entry['unit']).'</option>';
    }
    echo '</select></label>';
    foreach(['quantity_per_dwelling'=>'Aantal / hoeveelheid per woning ('.$member['source_unit'].')','width_m'=>'Nieuwe breedte (m)','height_m'=>'Nieuwe hoogte (m)'] as $field=>$label)
        echo '<label>'.$h($label).'<input name="'.$h($prefix.'['.$field.']').'" inputmode="decimal" maxlength="20" value="'.$h($scalar($old[$field]??'')).'"'.($field==='quantity_per_dwelling'?' required':'').'></label>';
    echo '</div><div class="calc-scroll"><table><thead><tr><th>Werkzaamheid / norm</th><th>Historische prijs</th><th>Nieuwe prijsbron</th><th>Handmatige nieuwe prijs</th></tr></thead><tbody>';
    foreach($member['lines'] as $line){
        $pricePrefix=$prefix.'[prices]['.$line['key'].']';
        $oldPrice=is_array($old['prices'][$line['key']]??null)?$old['prices'][$line['key']]:[];
        $selected=$oldPrice['source']??'manual';
        $options=['manual'=>'Handmatig beoordeelde prijs'];
        if($line['cost_type']==='material'&&$line['price_basis']==='consumption_unit'&&isset($materialSource)&&$materialSource!==null)
            foreach(($materialRows??[]) as $article)if((string)$article['unit']===$line['unit'])
                $options['article:'.(int)$article['supplier_article_id'].':'.(int)$article['price_id']]=(string)$article['supplier'].' · '.$article['article_code'].' · € '.$article['net_price'].'/'.$article['unit'];
        if($line['cost_type']==='labor')foreach(($laborRates??[]) as $rate)if((int)$rate['active']===1)
            $options['rate:'.$rate['code']]=$rate['code'].' · € '.$rate['hourly_rate'].'/uur';
        echo '<tr><td>'.$h($line['description']).' · '.$h($line['factor']).' '.$h($line['unit']).' · '.$h($line['norm_source']).'</td><td>€ '.$h($line['historical']['unit_costs'][$line['cost_type']]).' / '.$h($line['historical']['unit']).'</td><td><select name="'.$h($pricePrefix.'[source]').'">';
        foreach($options as $value=>$label)echo '<option value="'.$h($value).'"'.($selected===$value?' selected':'').'>'.$h($label).'</option>';
        echo '</select></td><td><input aria-label="Nieuwe handmatige prijs voor '.$h($line['description']).'" name="'.$h($pricePrefix.'[manual]').'" inputmode="decimal" maxlength="20" value="'.$h($scalar($oldPrice['manual']??'')).'" placeholder="Alleen handmatige prijs"></td></tr>';
    }
    echo '</tbody></table></div></fieldset>';
}
echo '<label><input type="checkbox" name="package[confirmed]" value="1" required> Alle recepten, nieuwe bouwdelen, normen, prijzen en gekozen woningen gecontroleerd.</label><input type="hidden" name="package[complete]" value="1"><button type="submit">Volledig pakket toepassen en doorrekenen</button><p class="muted">Alle onderdelen worden in één transactie opgeslagen; bij één fout wordt niets toegepast.</p></form></section>';
