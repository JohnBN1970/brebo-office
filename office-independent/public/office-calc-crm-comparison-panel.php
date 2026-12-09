<?php
declare(strict_types=1);
// Authenticated workbench include only. All data is read through the draft comparison ACL.
if (!isset($h,$draft,$workbenchUrl)) return;
echo '<section class="panel" id="calc-comparison"><h2>Calculaties en revisies vergelijken</h2>';
if (($comparisonError??'')!=='') {
    echo '<p class="calc-alert" role="alert">'.$h($comparisonError).'</p><p><a href="'.$h($workbenchUrl).'?draft_id='.(int)$draft.'#calc-comparison">Open de actuele revisievergelijking</a></p></section>';
    return;
}
if (!is_array($comparison??null)) {
    echo '<p>Revisievergelijking is voor deze calculatie nog niet beschikbaar.</p></section>';
    return;
}
$comparisonCurrency=$comparison['from']['reference']['currency']??$comparison['to']['reference']['currency']??'EUR';
$comparisonFormat=static function(?string $value, bool $money=false)use($h,$comparisonCurrency):string{
    if ($value===null) return 'Niet vastgelegd';
    if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D',$value,$parts)) return $h($value);
    $whole=preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/','.',$parts[2]);
    $fraction=rtrim($parts[3]??'','0');
    if ($money) $fraction=str_pad($fraction,2,'0');
    return ($money?($comparisonCurrency==='EUR'?'€ ':$h($comparisonCurrency).' '):'').$parts[1].$whole.($fraction!==''?','.$fraction:'');
};
$comparisonValue=static function(string $field,?string $value)use($comparisonFormat,$h):string{
    $numeric=['Contracthoeveelheid','Berekende hoeveelheid','Werkelijke hoeveelheid','Btw (%)','Optiebedrag (buiten basis)','Nettohoeveelheid','Materiaalverlies (%)','Extra uren','Arbeidsnorm (uur per eenheid)','Arbeidsuren','Uurtarief','Bronprijs','Bouwdeelbronhoeveelheid','Receptinvoer hoeveelheid','Receptnorm / factor','Handmatige recepthoeveelheid','Receptverlies (%)','Verpakkingsgrootte'];
    return in_array($field,$numeric,true)?$comparisonFormat($value):$h($value??'Niet vastgelegd');
};
$comparisonLink=static function(array $replace=[])use($workbenchUrl,$draft,$comparison):string{
    $query=['draft_id'=>$draft,'compare_from'=>$comparison['from']['selector'],'compare_to'=>$comparison['to']['selector'],'compare_page'=>$comparison['page']];
    if (isset($comparison['references'])) $query+=['compare_reference_page'=>$comparison['references']['page'],'compare_reference_search'=>$comparison['references']['search']];
    if (($_GET['compare_unchanged']??'')==='1') $query['compare_unchanged']='1';
    return $workbenchUrl.'?'.http_build_query(array_replace($query,$replace),'','&',PHP_QUERY_RFC3986).'#calc-comparison';
};
echo '<p>Kies twee revisiemomenten of een goedgekeurde referentie uit een andere calculatie. De verschillen gebruiken de vastgelegde hoeveelheden, normen en prijzen. Het vergelijken wijzigt de calculatie niet.</p>';
echo '<form method="get" action="'.$h($workbenchUrl).'#calc-comparison" id="calc-comparison-form"><input type="hidden" name="draft_id" value="'.(int)$draft.'"><input type="hidden" name="compare_page" value="'.(int)$comparison['page'].'"><div class="calc-recipe-fields">';
foreach (['from'=>'Van','to'=>'Naar'] as $side=>$label) {
    echo '<label>'.$label.'<select name="compare_'.$side.'">';
    foreach (['revision'=>'Deze calculatie','reference'=>'Andere goedgekeurde calculaties'] as $kind=>$groupLabel) {
        $choices=array_filter($comparison['options'],static fn(array $option):bool=>($option['kind']??'revision')===$kind);
        if ($choices===[]) continue;
        echo '<optgroup label="'.$groupLabel.'">';
        foreach ($choices as $option) echo '<option value="'.$h($option['selector']).'"'.($comparison[$side]['selector']===$option['selector']?' selected':'').(!empty($option['unavailable'])?' disabled':'').'>'.$h($option['label']).'</option>';
        echo '</optgroup>';
    }
    echo '</select></label>';
}
if (!empty($comparison['references_available'])) echo '<label>Referenties zoeken op dossier of offertenummer<input type="search" name="compare_reference_search" maxlength="120" value="'.$h($comparison['references']['search']).'" placeholder="Dossiernaam of offerte-ID"></label>';
echo '</div><div class="calc-form-actions"><label><input type="checkbox" name="compare_unchanged" value="1"'.(($_GET['compare_unchanged']??'')==='1'?' checked':'').'> Ook ongewijzigde regels tonen</label><button type="submit">Vergelijken / zoeken</button><a href="'.$h($comparisonLink(['compare_from'=>$comparison['to']['selector'],'compare_to'=>$comparison['from']['selector']])).'">Van en naar omwisselen</a></div></form>';
if (isset($comparison['reference_notice'])) echo '<p class="muted">'.$h($comparison['reference_notice']).'</p>';
if (!empty($comparison['references_available'])) {
    $catalog=$comparison['references'];
    echo '<nav class="calc-form-actions" aria-label="Goedgekeurde referenties"><span>'.(int)$catalog['count'].' toegankelijke referentieversies · pagina '.(int)$catalog['page'].' van '.(int)$catalog['pages'].'</span>';
    if ($catalog['page']>1) echo '<a href="'.$h($comparisonLink(['compare_reference_page'=>$catalog['page']-1])).'">Nieuwere referenties</a>';
    if ($catalog['page']<$catalog['pages']) echo '<a href="'.$h($comparisonLink(['compare_reference_page'=>$catalog['page']+1])).'">Oudere referenties</a>';
    echo '</nav>';
}
if ($comparison['pages']>1) {
    echo '<nav class="calc-form-actions" aria-label="Revisiehistorie"><span>Keuzelijst pagina '.(int)$comparison['page'].' van '.(int)$comparison['pages'].' · '.(int)$comparison['history_count'].' registraties. De gekozen momenten blijven beschikbaar.</span>';
    if ($comparison['page']>1) echo '<a href="'.$h($comparisonLink(['compare_page'=>$comparison['page']-1])).'">Nieuwere revisiemomenten</a>';
    if ($comparison['page']<$comparison['pages']) echo '<a href="'.$h($comparisonLink(['compare_page'=>$comparison['page']+1])).'">Oudere revisiemomenten</a>';
    echo '</nav>';
}
echo '<div class="calc-recipe-summary">';
foreach (['from'=>'Van','to'=>'Naar'] as $side=>$label) {
    $point=$comparison[$side]; $version=$point['state']['version'];
    $versionStatus=['draft'=>'Concept','accepted'=>'Vastgesteld','approved'=>'Goedgekeurd','archived'=>'Gearchiveerd'][(string)($version['status']??'')]??(string)($version['status']??'');
    echo '<div><strong>'.$label.': '.$h($point['label']).'</strong><p>'.($version===null?'Nog geen calculatieversie':'Calculatieversie '.(int)$version['version_no'].($versionStatus===''?'':' · '.$h($versionStatus)));
    if (isset($point['reference'])) echo ' · '.$h($point['reference']['approval']).'</p><p>'.$h($point['reference']['evidence']).' Dossier #'.(int)$point['reference']['opportunity_id'].($point['reference']['project_id']===null?'':' · project #'.(int)$point['reference']['project_id']);
    elseif ($point['event']!==null) echo ' · '.$h((string)($point['event']['username']??'Office-gebruiker')).' · <a href="'.$h($workbenchUrl).'?draft_id='.(int)$draft.'&amp;change_id='.(int)$point['event']['id'].'#wijzigingsdetail">Vastgelegde registratie</a> · controle geslaagd';
    else echo ' · actuele stand bij het openen';
    echo '</p></div>';
}
echo '</div><p class="muted">'.$h($comparison['scope_notice']).'</p>';
foreach ($comparison['warnings'] as $warning) echo '<p class="calc-alert" role="status">'.$h($warning).'</p>';
$counts=$comparison['counts'];$crossCalculation=!empty($comparison['cross_calculation']);
echo '<p role="status">'.(int)$counts['added'].($crossCalculation?' alleen in Naar':' toegevoegd').' · '.(int)$counts['removed'].($crossCalculation?' alleen in Van':' verwijderd').' · '.(int)$counts['changed'].' gewijzigd · '.(int)$counts['unchanged'].' ongewijzigd.</p>';
if ($crossCalculation) {
    echo '<h3>Regelhoeveelheden per eenheid</h3><p>Dit zijn opgetelde hoeveelheden van financiële basisregels, geen fysieke aantallen bouwdelen. Meerdere regels kunnen hetzelfde bouwdeel beschrijven. De aparte hoeveelhedencontrole blijft leidend voor fysieke aantallen. Eenheden worden niet omgerekend. Opties en notities vallen buiten deze basis.</p>';
    foreach ($comparison['unit_summary'] as $group) {
        echo '<details class="calc-section" open><summary>Eenheid: '.$h($group['unit']===''?'Niet vastgelegd':$group['unit']).'</summary><div class="calc-scroll"><table><thead><tr><th>Kenmerk</th><th>Van</th><th>Naar</th></tr></thead><tbody>';
        foreach (['line_count'=>'Aantal basisregels','contract_quantity'=>'Som contractregelhoeveelheden','quantity'=>'Som effectieve regelhoeveelheden','hours'=>'Vastgelegde arbeidsuren (bron)','total'=>'Directe kosten','average'=>'Gemiddelde kosten per opgetelde regelhoeveelheid'] as $field=>$label) {
            echo '<tr><th scope="row">'.$label.'</th>';
            foreach (['before','after'] as $side) {
                $point=$group[$side];$value=$point===null?'—':$comparisonFormat($point[$field]===null?null:(string)$point[$field],in_array($field,['total','average'],true));
                if ($field==='hours' && $point!==null && $point['missing_hours']>0) $value.=' · onvolledig: '.(int)$point['missing_hours'].' arbeidsregels zonder vastgelegde uren';
                echo '<td class="numeric">'.$value.'</td>';
            }
            echo '</tr>';
        }
        foreach (\Brebo\Office\Calculation\OfficeCalcDraftComparison::COMPONENTS as $type=>$label) {
            foreach (['components'=>' totaal','component_average'=>' per opgetelde regelhoeveelheid'] as $field=>$suffix) {
                echo '<tr><th scope="row">'.$label.$suffix.'</th>';
                foreach (['before','after'] as $side) echo '<td class="numeric">'.($group[$side]===null?'—':$comparisonFormat($group[$side][$field][$type],true)).'</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table></div></details>';
    }
}
echo '<h3>Vijf kostencomponenten</h3><div class="calc-scroll"><table><caption>Bedragen exclusief btw die meetellen in de directe kostprijs</caption><thead><tr><th>Component</th><th class="numeric">Van</th><th class="numeric">Naar</th><th class="numeric">Verschil</th></tr></thead><tbody>';
foreach ($comparison['totals'] as $total) {
    echo '<tr><th scope="row">'.$h($total['label']).'</th>';
    foreach (['before','after','difference'] as $key) echo '<td class="numeric">'.$comparisonFormat($total[$key],true).'</td>';
    echo '</tr>';
}
echo '</tbody></table></div><h3>Calculatiebedragen en centrale percentages</h3><div class="calc-scroll"><table><thead><tr><th>Onderdeel</th><th class="numeric">Van</th><th class="numeric">Naar</th><th class="numeric">Verschil</th></tr></thead><tbody>';
foreach ($comparison['commercial'] as $row) {
    $money=!str_contains($row['label'],'(%)');
    echo '<tr><th scope="row">'.$h($row['label']).'</th>';
    foreach (['before','after','difference'] as $key) echo '<td class="numeric">'.$comparisonFormat($row[$key],$money).'</td>';
    echo '</tr>';
}
echo '</tbody></table></div>';
if ($comparison['overrides']!==[]) {
    echo '<details class="calc-section"><summary>Receptpercentages</summary><div class="calc-scroll"><table><thead><tr><th>Recept</th><th>Percentage</th><th>Van</th><th>Naar</th></tr></thead><tbody>';
    foreach ($comparison['overrides'] as $row) echo '<tr><td>'.$h($row['recipe']).'</td><td>'.$h($row['label']).'</td><td>'.$comparisonFormat($row['before']).'</td><td>'.$comparisonFormat($row['after']).'</td></tr>';
    echo '</tbody></table></div></details>';
}
echo '<h3>Regelverschillen</h3>';
if ($counts['added']+$counts['removed']+$counts['changed']===0) echo '<p>De vastgelegde calculatieregels zijn gelijk.</p>';
echo '<div class="calc-scroll"><table class="calc-comparison-lines"><thead><tr><th>Verschil</th><th>Calculatieregel</th><th>Hoeveelheid van</th><th>Hoeveelheid naar</th><th class="numeric">Regeltotaal van</th><th class="numeric">Regeltotaal naar</th><th class="numeric">Verschil</th></tr></thead><tbody>';
$statusLabels=['added'=>$crossCalculation?'Alleen in Naar':'Toegevoegd','removed'=>$crossCalculation?'Alleen in Van':'Verwijderd','changed'=>'Gewijzigd','unchanged'=>'Ongewijzigd'];
$shown=0;
foreach ($comparison['rows'] as $row) {
    if ($row['status']==='unchanged'&&($_GET['compare_unchanged']??'')!=='1') continue;
    ++$shown; $old=$row['before']; $new=$row['after'];
    echo '<tr><td><span class="calc-status">'.$statusLabels[$row['status']].'</span></td><td>'.$h((string)($new['description']??$old['description'])).'</td>';
    foreach ([$old,$new] as $point) echo '<td>'.($point===null?'—':$comparisonFormat($point['quantity']).' '.$h($point['unit'])).'</td>';
    foreach ([$old,$new] as $point) echo '<td class="numeric">'.($point===null?'—':$comparisonFormat($point['total'],true)).'</td>';
    echo '<td class="numeric">'.$comparisonFormat($row['difference'],true).'</td></tr><tr><td colspan="7"><details><summary>Hoeveelheden, normen, prijzen en bronnen · '.$h((string)($new['code']??$old['code'])).'</summary><table><thead><tr><th>Veld</th><th>Van</th><th>Naar</th></tr></thead><tbody>';
    foreach (array_unique([...array_keys($old['values']??[]),...array_keys($new['values']??[])]) as $field) {
        $a=$old['values'][$field]??null; $b=$new['values'][$field]??null;
        if ($a===null&&$b===null) continue;
        echo '<tr'.($a!==$b?' class="calc-status-warning"':'').'><th scope="row">'.$h($field).'</th><td>'.($old===null?'—':$comparisonValue($field,$a)).'</td><td>'.($new===null?'—':$comparisonValue($field,$b)).'</td></tr>';
    }
    echo '</tbody></table><table><thead><tr><th>Component</th><th>Eenheidsprijs van</th><th>Eenheidsprijs naar</th><th>Regelbedrag van</th><th>Regelbedrag naar</th><th>Verschil</th></tr></thead><tbody>';
    foreach (\Brebo\Office\Calculation\OfficeCalcDraftComparison::COMPONENTS as $type=>$label) {
        echo '<tr><th scope="row">'.$h($label).'</th>';
        foreach (['unit','total'] as $field) foreach ([$old,$new] as $point) echo '<td class="numeric">'.($point===null?'—':$comparisonFormat($point['costs'][$type][$field],true)).'</td>';
        echo '<td class="numeric">'.$comparisonFormat(bcsub($new['costs'][$type]['total']??'0',$old['costs'][$type]['total']??'0',8),true).'</td></tr>';
    }
    echo '</tbody></table>';
    if ($old!==null&&$new!==null&&$old['source_hash']!==$new['source_hash']) echo '<p>De vastgelegde brongegevens zijn gewijzigd. De relevante waarden staan hierboven; de volledige registratie blijft via de revisielink beschikbaar.</p>';
    echo '</details></td></tr>';
}
if ($shown===0) echo '<tr><td colspan="7">Geen regelverschillen. Kies een ander moment of toon ook ongewijzigde regels.</td></tr>';
echo '</tbody></table></div></section>';
