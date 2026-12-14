<?php
declare(strict_types=1);
// Included inside the authenticated recipe form; never an independent route.
if (!isset($recipeEditor,$selectedElement,$recipeEscape,$recipeDwellingError)) return;
$recipeDwellingChoices=$recipeDwellingChoices??null;
$dwellingState=is_array($recipeEditor['dwelling_application']??null)?$recipeEditor['dwelling_application']:[];
$dwellingMode=($dwellingState['mode']??'source')==='selection'?'selection':'source';
$dwellingObjects=is_array($dwellingState['objects']??null)?$dwellingState['objects']:[];
$dwellingLoadedElement=(int)($dwellingState['element_id']??0);
$dwellingReview=($_POST['action']??'')==='review_recipe_dwellings';
$dwellingReplaced=false;
if($dwellingReview && is_array($recipeDwellingChoices)){
    if($dwellingLoadedElement!==0&&$dwellingLoadedElement!==$selectedElement){$dwellingObjects=[];$dwellingState['quantity_per_dwelling']='';$dwellingReplaced=true;}
    $dwellingLoadedElement=$selectedElement;
    $dwellingState['source_hash']=$recipeDwellingChoices['source_hash'];
}
$dwellingHash=is_string($dwellingState['source_hash']??null)?$dwellingState['source_hash']:'';
$dwellingLoaded=is_array($recipeDwellingChoices)&&$dwellingLoadedElement===$selectedElement&&preg_match('/^[a-f0-9]{64}$/D',$dwellingHash);
$dwellingStale=$dwellingLoaded&&!hash_equals($recipeDwellingChoices['source_hash'],$dwellingHash);
$dwellingFilter=is_string($dwellingState['filter']??null)?mb_substr(trim($dwellingState['filter']),0,80):'';
$recipeDwellingCanComplete=true;
echo '<details class="calc-dwelling-panel" data-dwelling-panel data-dwelling-element="'.$dwellingLoadedElement.'"'.($dwellingMode==='selection'?' open':'').'><summary>Toepassen op concrete woningen</summary>';
echo '<p>Gebruik het bestaande woningregister en een expliciet aantal bouwdelen per woning. Leeg bij een woning of regel erft de type-invoer; 0 legt een werkelijke nul vast. Verlies en verpakkingen worden éénmaal over het totaal berekend.</p>';
echo '<input type="hidden" name="dwelling_application[form_contract]" value="1"><input type="hidden" name="dwelling_application[element_id]" value="'.$dwellingLoadedElement.'">';
echo '<label>Hoeveelheidsbasis<select name="dwelling_application[mode]" data-dwelling-mode><option value="source"'.($dwellingMode==='source'?' selected':'').'>Gewone gebouwbron / losse receptinvoer</option><option value="selection"'.($dwellingMode==='selection'?' selected':'').'>Geselecteerde concrete woningen</option></select></label>';
echo '<button type="submit" name="action" value="review_recipe_dwellings" formnovalidate class="calc-secondary-button" data-dwelling-load>Bron controleren en woningen laden</button>';
echo '<p class="calc-dwelling-warning calc-alert" data-dwelling-reload-warning role="status"'.($dwellingLoadedElement!==0&&$dwellingLoadedElement!==$selectedElement?'':' hidden').'>Het bouwdeel is veranderd. Laad de woningbron opnieuw voordat u een woningselectie opslaat.</p>';
if($recipeDwellingError!=='')echo '<p class="calc-dwelling-warning calc-alert" role="status">'.$recipeEscape($recipeDwellingError).'</p>';
if($dwellingReplaced)echo '<p class="calc-dwelling-warning calc-alert" role="status">Nieuw bouwdeel geladen. Kies de woningen en hoeveelheid per woning opnieuw; de overige receptinvoer is behouden.</p>';
echo '<div data-dwelling-fields'.($dwellingMode==='source'?' hidden':'').'>';
echo '<p class="muted">Laat de losse recepthoeveelheid en globale handmatige regelhoeveelheden leeg. Leg een afwijkend verbruik of afwijkende uren hieronder vast bij de betreffende woning.</p>';
echo '<label>Hoeveelheid per woning<input name="dwelling_application[quantity_per_dwelling]" inputmode="decimal" maxlength="20" value="'.$recipeEscape($dwellingState['quantity_per_dwelling']??'').'" placeholder="Expliciete typehoeveelheid"></label>';
echo '<label>Woningcode zoeken<input name="dwelling_application[filter]" value="'.$recipeEscape($dwellingFilter).'" maxlength="80" placeholder="Filter toepassen met Woningen laden"></label>';
if(!$dwellingLoaded){
    echo '<p class="muted">Kies het juiste bouwdeel en laad eerst zijn woningen. Een ontbrekende woningbron wordt niet als nul beschouwd.</p>';
}else{
    echo '<input type="hidden" name="dwelling_application[source_hash]" value="'.$recipeEscape($dwellingHash).'">';
    if($dwellingStale){
        echo '<p class="calc-dwelling-warning calc-alert" role="status">Het woningregister of de bouwdeelbron is gewijzigd. De opgeslagen selectie en bedragen zijn behouden. Controleer hieronder de actuele codes, woningtypen en afwijkingen.</p>';
        echo '<input type="hidden" name="dwelling_application[review_source_hash]" value="'.$recipeEscape($recipeDwellingChoices['source_hash']).'">';
        echo '<label><input type="checkbox" name="dwelling_application[review_current_source]" value="1"> Ik heb de actuele woningbron en mijn selectie opnieuw gecontroleerd</label>';
    }
    $dwellingLines=[];
    foreach(($recipeEditor['lines']??[]) as $line)if(is_array($line)&&is_string($line['key']??null)&&preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$line['key']))
        $dwellingLines[$line['key']]=(string)($line['description']??$line['key']).' · '.(string)($line['unit']??'');
    $dwellingRows=[];$selectedIds=[];$overrideCount=0;
    $byId=array_column($recipeDwellingChoices['dwellings'],null,'id');
    foreach($dwellingObjects as $id=>$row){
        if(!is_array($row)||!ctype_digit((string)$id)||(int)$id<1)continue;
        if(in_array($row['selected']??null,['1',1,true],true)){
            $selectedIds[(int)$id]=true;
            $dwellingRows[(int)$id]=$byId[(int)$id]??['id'=>(int)$id,'code'=>(string)($row['dwelling_code']??('Woning #'.$id)),'missing'=>true];
            $overrideCount+=is_array($row['line_quantities']??null)?count($row['line_quantities']):0;
        }
    }
    foreach($recipeDwellingChoices['dwellings'] as $row){
        if(isset($dwellingRows[$row['id']]))continue;
        if($dwellingFilter!==''&&mb_stripos($row['code'],$dwellingFilter)===false)continue;
        $dwellingRows[$row['id']]=$row;
    }
    $maxVars=(int)ini_get('max_input_vars');if($maxVars<1)$maxVars=10000;
    $limit=min(100,max(0,intdiv(max(0,$maxVars-64-count($dwellingLines)*16-$overrideCount),5)));
    if(count($selectedIds)>$limit||$limit<1){
        $recipeDwellingCanComplete=false;
        echo '<p class="calc-dwelling-warning calc-alert" role="status">Deze selectie bevat te veel woningen of afwijkingen voor één formulier. Er wordt geen gedeeltelijke selectie opgeslagen. Gebruik een kleiner recept of keer expliciet terug naar de gewone gebouwbron.</p>';
    }
    $totalShown=count($dwellingRows);
    $dwellingRows=array_slice($dwellingRows,0,$limit,true);
    echo '<p>'.count($selectedIds).' woningen geselecteerd · '.count($recipeDwellingChoices['dwellings']).' actieve woningen in dit woningtype. In dit formulier maximaal '.$limit.' woningen; geselecteerde woningen staan vooraan.</p>';
    if($totalShown>count($dwellingRows))echo '<p class="muted">Niet alle beschikbare codes worden tegelijk getoond. Gebruik het codefilter en Woningen laden. Een grotere toepassing kan over meerdere recepten worden verdeeld; dezelfde woning telt in de hoeveelhedencontrole slechts eenmaal.</p>';
    if($dwellingRows===[])echo '<p class="muted">Geen passende woningen. Een bewust lege selectie wordt bij opslaan als nul vastgelegd.</p>';
    else{
        echo '<div class="calc-scroll"><table class="calc-dwelling-table"><thead><tr><th>Woning</th><th>Aantal bouwdelen</th><th>Regelafwijkingen vóór verlies</th><th>Toelichting</th></tr></thead><tbody>';
        foreach($dwellingRows as $id=>$row){
            $object=is_array($dwellingObjects[$id]??null)?$dwellingObjects[$id]:[];$prefix='dwelling_application[objects]['.$id.']';
            echo '<tr data-dwelling-row><td><label><input type="checkbox" name="'.$prefix.'[selected]" value="1"'.(isset($selectedIds[$id])?' checked':'').'> '.$recipeEscape($row['code']).'</label>';
            if(!empty($row['missing']))echo '<strong class="calc-dwelling-warning">Niet meer actief in dit woningtype; deselecteer of herstel de bron.</strong>';
            echo '</td><td><input aria-label="Aantal in '.$recipeEscape($row['code']).'" name="'.$prefix.'[quantity]" value="'.$recipeEscape($object['quantity']??'').'" inputmode="decimal" maxlength="20" placeholder="Leeg: typehoeveelheid"></td><td><details class="calc-dwelling-overrides"><summary>Afwijkende uren of verbruik</summary>';
            $overrides=is_array($object['line_quantities']??null)?$object['line_quantities']:[];
            foreach($overrides as $key=>$value){
                if(!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$key)){$recipeDwellingCanComplete=false;continue;}
                echo '<label>'.$recipeEscape($dwellingLines[$key]??('Verwijderde regel '.$key.' — leegmaken')).'<input name="'.$prefix.'[line_quantities]['.$recipeEscape($key).']" value="'.$recipeEscape($value).'" inputmode="decimal" maxlength="20" placeholder="Leeg: weer erven"></label>';
            }
            echo '<label>Afwijking toevoegen<select name="'.$prefix.'[add_line_key]" data-dwelling-add-line><option value="">Kies een receptregel</option>';
            foreach($dwellingLines as $key=>$label)echo '<option value="'.$recipeEscape($key).'"'.(($object['add_line_key']??'')===$key?' selected':'').'>'.$recipeEscape($label).'</option>';
            echo '</select></label><label>Netto hoeveelheid / uren<input name="'.$prefix.'[add_line_quantity]" value="'.$recipeEscape($object['add_line_quantity']??'').'" inputmode="decimal" maxlength="20" placeholder="Ook 0 is een afwijking"></label></details></td>';
            echo '<td><input aria-label="Toelichting bij '.$recipeEscape($row['code']).'" name="'.$prefix.'[reason]" value="'.$recipeEscape($object['reason']??'').'" maxlength="500"></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
echo '</div></details>';
