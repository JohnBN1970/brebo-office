<?php
declare(strict_types=1);
// Rendered inside the authenticated Calc workbench; all writes use its
// existing actor/CSRF/revision gate and canonical commercial repository.
if(!isset($h,$draft,$workbenchUrl,$csrf,$expectedRevision,$canonicalTotal))return;
echo '<section id="calc-tail" class="panel calc-commercial-panel"><h2>Staart · kostprijs en verkoopprijs</h2>';
if($commercial===null){
    echo '<p>Directe kostprijs: <strong>€ '.number_format((float)$canonicalTotal,2,',','.').'</strong></p><p class="calc-alert" role="status">Commerciële instellingen zijn voor deze omgeving nog niet vrijgegeven. De bestaande offertecontrole blijft van toepassing.</p></section>';
    return;
}
$commercialMoney=static fn(int $cents):string=>'€ '.number_format($cents/100,2,',','.');
$commercialFields=static function()use($draft,$csrf,$expectedRevision,$h):string{
    return '<input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'">';
};
$labels=['ak'=>'Algemene kosten','risk'=>'Risico / onvoorzien','profit'=>'Winst'];
$marginReady=\Brebo\Office\Calculation\OfficeCalcCommercialRepository::marginAvailable();
$method=$marginReady?($commercial['method']??'tail_costs'):'tail_costs';
$defaults=$commercial['defaults'];
$adjustment=$commercial['adjustment'];
$singleMargin=$commercial['single_margin']??'0.00';
if(($_POST['action']??'')==='save_commercial_defaults'&&($actionError!==''||$conflict!=='')){
    foreach(array_keys($labels) as $key)if(is_string($_POST[$key]??null))$defaults[$key]=$_POST[$key];
    if(is_string($_POST['adjustment']??null))$adjustment=$_POST['adjustment'];
    if($marginReady){
        if(in_array($_POST['method']??null,['tail_costs','single_margin'],true))$method=$_POST['method'];
        if(is_string($_POST['margin']??null))$singleMargin=$_POST['margin'];
    }
}
echo '<p>Maak per calculatie een keuze. Er wordt nooit zowel een enkele marge als een staartopbouw toegepast. Een afwijkend percentage per recept of losse regel erft anders het centrale percentage.</p>';
if(!$marginReady){
    echo '<p class="calc-alert" role="status">Enkele marge en afwijkingen op losse regels wachten op de afzonderlijke, gecontroleerde schema-activering. Bestaande staartkosten en receptpercentages blijven beschikbaar.</p>';
}
echo '<form method="post" action="'.$workbenchUrl.'" id="calc-commercial-default-form">'.$commercialFields()
    .'<input type="hidden" name="action" value="save_commercial_defaults">';
if($marginReady){
    echo '<fieldset class="calc-commercial-method-choice"><legend>Commerciële rekenmethode</legend><label>Methode<select name="method" data-calc-commercial-method-select>'
        .'<option value="tail_costs"'.($method==='tail_costs'?' selected':'').'>Staartkosten (AK + risico + winst)</option>'
        .'<option value="single_margin"'.($method==='single_margin'?' selected':'').'>Enkele marge (opslag op kostprijs)</option>'
        .'</select></label></fieldset>';
}
echo '<div class="calc-commercial-method-fields" data-calc-commercial-for="tail_costs"'.($method==='single_margin'?' hidden':'').'>'
    .'<h3>Staartkosten · per kostencomponent</h3><div class="calc-recipe-fields">';
foreach($labels as $key=>$label){
    echo '<label>'.$h($label).' (%)<input name="'.$key.'" inputmode="decimal" maxlength="6" value="'.$h((string)$defaults[$key]).'" required></label>';
}
echo '</div><p class="muted">AK over directe kosten; risico over directe kosten + AK; winst over direct + AK + risico. Iedere stap wordt op centen afgerond.</p></div>';
if($marginReady){
    echo '<div class="calc-commercial-method-fields" data-calc-commercial-for="single_margin"'.($method!=='single_margin'?' hidden':'').'>'
        .'<h3>Enkele marge · een opslag op de kostprijs</h3><div class="calc-recipe-fields">'
        .'<label>Centrale marge-opslag (%)<input name="margin" inputmode="decimal" maxlength="6" value="'.$h((string)$singleMargin).'" required></label>'
        .'</div><p class="muted">De opslag wordt over de directe kostprijs per onderdeel berekend. Bijvoorbeeld € 1.000 + 20% = € 1.200. Dit is een opslagpercentage en niet de brutomarge als percentage van de verkoopprijs. AK, risico en winst uit de andere methode worden niet erbij opgeteld.</p></div>';
}
echo '<div class="calc-recipe-fields"><label>Commerciële correctie (€)<input name="adjustment" inputmode="decimal" maxlength="16" value="'.$h((string)$adjustment).'" required></label>'
    .'<label>Toelichting (optioneel)<input name="reason" maxlength="1000" placeholder="Waarom deze prijsopbouw?"></label></div>'
    .'<button type="submit">Rekenmethode en percentages opslaan</button></form>';
echo '<h3>Prijsopbouw per onderdeel</h3><p class="muted">Stel afwijkende tarieven in per bouwdeelrecept of losse regel. Een leeg veld neemt het centrale percentage over. In de actieve methode worden uitsluitend de daarbij horende percentages berekend.</p>';
echo '<div class="calc-scroll"><table class="calc-commercial-table"><thead><tr><th>Onderdeel</th><th>Directe kosten</th><th>Algemene kosten</th><th>Risico</th><th>Winst</th>';
if($marginReady)echo '<th>Marge-opslag</th>';
echo '<th>Verkoop excl. btw</th><th>Instellingen onderdeel</th></tr></thead><tbody>';
$rows=array_merge(array_values($commercial['recipes']),array_values($commercial['non_recipe_lines']));
foreach($rows as $row){
    $recipe=$row['recipe_instance_id']!==null;
    $name=(string)$row['name'];
    echo '<tr><td><strong>'.$h($name).'</strong><small>'.($recipe?'Recept':'Losse calculatieregel').'</small></td>';
    $cols=['direct_cents','ak_cents','risk_cents','profit_cents'];
    if($marginReady)$cols[]='margin_cents';
    $cols[]='sale_cents';
    foreach($cols as $key)echo '<td class="numeric">'.$commercialMoney((int)($row[$key]??0)).'</td>';
    echo '<td>';
    if(!$recipe&&!$marginReady){
        echo '<span class="calc-status">Centrale percentages</span>';
    }else{
        $rates=$row['override_percentages'];
        $isEdited=($_POST['action']??'')===($recipe?'save_recipe_overrides':'save_line_overrides')
            && ($recipe?($_POST['recipe_instance_id']??'')===$row['recipe_instance_id']:(string)($_POST['calculation_line_id']??'')===(string)$row['id'])
            && ($actionError!==''||$conflict!=='');
        if($isEdited){
            foreach([...array_keys($labels),...($marginReady?['margin']:[])] as $key){
                if(is_string($_POST[$key]??null))$rates[$key]=$_POST[$key];
            }
        }
        $overridePresent=in_array(false,$row['inherited'],true);
        echo '<details class="calc-commercial-part"><summary>'.($overridePresent?'Afwijkende percentages':'Centrale percentages').' · bewerken</summary><form method="post" action="'.$workbenchUrl.'">'.$commercialFields();
        echo '<input type="hidden" name="action" value="'.($recipe?'save_recipe_overrides':'save_line_overrides').'">';
        if($recipe)echo '<input type="hidden" name="recipe_instance_id" value="'.$h((string)$row['recipe_instance_id']).'">';
        else echo '<input type="hidden" name="calculation_line_id" value="'.$h((string)$row['id']).'">';
        echo '<div class="calc-recipe-fields">';
        foreach($labels as $key=>$label){
            echo '<label>'.$h($label).' (%)<input name="'.$key.'" inputmode="decimal" maxlength="6" value="'.$h((string)($rates[$key]??'')).'" placeholder="Centraal '.$h((string)$defaults[$key]).'%"></label>';
        }
        if($marginReady){
            echo '<label>Marge-opslag (%)<input name="margin" inputmode="decimal" maxlength="6" value="'.$h((string)($rates['margin']??'')).'" placeholder="Centraal '.$h((string)$singleMargin).'%"></label>';
        }
        echo '<label>Toelichting (optioneel)<input name="reason" maxlength="1000"></label></div>'
            .'<div class="calc-form-actions"><button type="submit">Instellingen onderdeel opslaan</button>'
            .'<button type="button" class="calc-commercial-reset calc-secondary-button">Terug naar centraal</button></div></form></details>';
    }
    echo '</td></tr>';
}
if($rows===[])echo '<tr><td colspan="'.($marginReady?'8':'7').'">Voeg eerst calculatieregels toe om de prijsopbouw per onderdeel te berekenen.</td></tr>';
$totals=$commercial['totals'];
echo '<tr><td>Commerciële correctie</td><td colspan="'.($marginReady?'5':'4').'"></td><td class="numeric">'.$commercialMoney((int)$totals['commercial_adjustment_cents']).'</td><td>Eenmalig op totaal</td></tr>';
echo '<tr class="calc-commercial-total"><td>Totaal</td>';
foreach(['direct_cents','ak_cents','risk_cents','profit_cents'] as $key)echo '<td class="numeric">'.$commercialMoney((int)$totals[$key]).'</td>';
if($marginReady)echo '<td class="numeric">'.$commercialMoney((int)($totals['margin_cents']??0)).'</td>';
echo '<td class="numeric">'.$commercialMoney((int)$totals['sale_cents']).'</td><td>Exclusief btw</td></tr></tbody></table></div>';
echo '<p class="muted">Offerte-uitgifte neemt de gekozen rekenmethode en de exacte vastgelegde verkoopprijs over. De werkbegroting blijft gebaseerd op de vergrendelde directe kosten; geen automatische overname van marge of staartopslagen. Oude offertes veranderen niet mee.</p></section>';
