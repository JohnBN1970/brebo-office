<?php
declare(strict_types=1);
if(!isset($h,$draft,$workbenchUrl,$csrf,$expectedRevision,$canonicalTotal))return;
echo '<section id="calc-tail" class="panel"><h2>Staart · kostprijs en verkoopprijs</h2>';
if($commercial===null){
    echo '<p>Directe kostprijs: <strong>€ '.number_format((float)$canonicalTotal,2,',','.').'</strong></p><p class="calc-alert" role="status">De opslag van commerciële percentages is voor deze omgeving nog niet vrijgegeven. De bestaande offertecontrole blijft van toepassing.</p></section>';
    return;
}
$commercialMoney=static fn(int $cents):string=>'€ '.number_format($cents/100,2,',','.');
$commercialFields=static function()use($draft,$csrf,$expectedRevision,$h):string{
    return '<input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'">';
};
$commercialLabels=['ak'=>'Algemene kosten (%)','risk'=>'Risico / onvoorzien (%)','profit'=>'Winst (%)'];
$defaults=$commercial['defaults'];
$adjustment=$commercial['adjustment'];
if(($_POST['action']??'')==='save_commercial_defaults'&&($actionError!==''||$conflict!=='')){
    foreach(array_keys($commercialLabels) as $key)if(is_string($_POST[$key]??null))$defaults[$key]=$_POST[$key];
    if(is_string($_POST['adjustment']??null))$adjustment=$_POST['adjustment'];
}
echo '<p>De centrale percentages gelden voor alle recepten en losse regels. Per recept kunnen percentages afwijken. Leegmaken herstelt het centrale percentage.</p>';
echo '<form method="post" action="'.$workbenchUrl.'">'.$commercialFields().'<input type="hidden" name="action" value="save_commercial_defaults"><div class="calc-recipe-fields">';
foreach($commercialLabels as $key=>$label)echo '<label>'.$h($label).'<input name="'.$key.'" inputmode="decimal" maxlength="6" value="'.$h((string)$defaults[$key]).'" required></label>';
echo '<label>Commerciële correctie (€)<input name="adjustment" inputmode="decimal" maxlength="16" value="'.$h((string)$adjustment).'" required></label><label>Toelichting (optioneel)<input name="reason" maxlength="1000"></label></div><button type="submit">Centrale percentages opslaan</button></form>';
echo '<p class="muted">Berekeningsvolgorde: algemene kosten over directe kosten; risico over directe kosten plus algemene kosten; winst over dat subtotaal inclusief risico. Elke stap rondt af op centen. De commerciële correctie wordt één keer op het totaal verwerkt.</p>';
echo '<div class="calc-scroll"><table class="calc-commercial-table"><thead><tr><th>Onderdeel</th><th>Directe kosten</th><th>Algemene kosten</th><th>Risico</th><th>Winst</th><th>Verkoop excl. btw</th><th>Percentages</th></tr></thead><tbody>';
$commercialRows=array_merge(array_values($commercial['recipes']),array_values($commercial['non_recipe_lines']));
foreach($commercialRows as $row){
    echo '<tr><td>'.$h((string)$row['name']).'</td>';
    foreach(['direct_cents','ak_cents','risk_cents','profit_cents','sale_cents'] as $key)echo '<td class="numeric">'.$commercialMoney((int)$row[$key]).'</td>';
    echo '<td>';
    if($row['recipe_instance_id']===null)echo '<span class="calc-status">Centrale percentages</span>';
    else{
        $rates=$row['override_percentages'];
        if(($_POST['action']??'')==='save_recipe_overrides'&&($_POST['recipe_instance_id']??'')===$row['recipe_instance_id']&&($actionError!==''||$conflict!==''))foreach(array_keys($commercialLabels) as $key)if(is_string($_POST[$key]??null))$rates[$key]=$_POST[$key];
        echo '<details><summary>'.(in_array(false,$row['inherited'],true)?'Afwijkende percentages':'Centrale percentages').'</summary><form method="post" action="'.$workbenchUrl.'">'.$commercialFields().'<input type="hidden" name="action" value="save_recipe_overrides"><input type="hidden" name="recipe_instance_id" value="'.$h((string)$row['recipe_instance_id']).'"><div class="calc-recipe-fields">';
        foreach($commercialLabels as $key=>$label)echo '<label>'.$h($label).'<input name="'.$key.'" inputmode="decimal" maxlength="6" value="'.$h((string)($rates[$key]??'')).'" placeholder="Centraal: '.$h((string)$commercial['defaults'][$key]).'%"></label>';
        echo '<label>Toelichting (optioneel)<input name="reason" maxlength="1000"></label></div><div class="calc-form-actions"><button type="submit">Receptpercentages opslaan</button><button type="button" class="calc-commercial-reset calc-secondary-button">Terug naar centraal</button></div></form></details>';
    }
    echo '</td></tr>';
}
if($commercialRows===[])echo '<tr><td colspan="7">Voeg calculatieregels toe om de commerciële opbouw te berekenen.</td></tr>';
$totals=$commercial['totals'];
echo '<tr><td>Commerciële correctie</td><td colspan="4"></td><td class="numeric">'.$commercialMoney((int)$totals['commercial_adjustment_cents']).'</td><td>Eenmalig op totaal</td></tr><tr class="calc-commercial-total"><td>Totaal</td>';
foreach(['direct_cents','ak_cents','risk_cents','profit_cents','sale_cents'] as $key)echo '<td class="numeric">'.$commercialMoney((int)$totals[$key]).'</td>';
echo '<td>Exclusief btw</td></tr></tbody></table></div><p class="muted">Een nieuwe offerte-uitgifte bewaart deze verkoopprijs, directe kosten en vastgelegde uitvoeringsgegevens. De werkbegroting gebruikt na acceptatie precies die uitgifte. Niet vastgelegde uren of artikelbronnen blijven onbekend.</p></section>';
