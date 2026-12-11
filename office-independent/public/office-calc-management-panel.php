<?php
declare(strict_types=1);
// Only rendered by authorized native Calc draft. Site-admin writes remain server-authorized.
if(!isset($printProfileRepository,$printCompanyProfiles,$h,$draft,$workbenchUrl,$csrf))return;
echo '<section id="calc-management" class="panel"><h2>Beheer · afdruksjablonen</h2>';
echo '<p>Bedrijfsbrede interne sjablonen. Elke wijziging maakt een nieuwe revisie; eerdere revisies blijven raadpleegbaar. Alleen afdrukinstellingen, geen bedragen of klantgegevens.</p>';
if(!$collaborationEnabled||!$printProfileRepository::available()){
    echo '<p role="status">Bedrijfssjablonen zijn nog niet vrijgegeven. De vaste standaardprofielen blijven beschikbaar.</p></section>';
    return;
}
if($printProfileWarning!==''){
    echo '<p role="alert">'.$h($printProfileWarning).'</p></section>';
    return;
}
$mayManage=$printProfileRepository->canManage((string)$actor);
$selectedKey=is_string($_GET['manage_profile']??null)?$_GET['manage_profile']:'';
$selected=null;
foreach($printCompanyProfiles as $preset)if($preset['key']===$selectedKey)$selected=$preset;
echo '<div class="table-scroll"><table><thead><tr><th>Sjabloon</th><th>Actuele revisie</th><th>Gewijzigd (UTC)</th><th>Acties</th></tr></thead><tbody>';
foreach($printCompanyProfiles as $preset){
    echo '<tr><td>'.$h($preset['label']).'</td><td>v'.$preset['version'].'</td><td>'.$h($preset['created_at']).'</td><td><a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;print_profile='.$h($preset['id']).'" target="_blank" rel="noopener">Voorbeeld</a> · <a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;manage_profile='.$h($preset['key']).'#calc-management">Revisies'.($mayManage?' / wijzigen':'').'</a></td></tr>';
}
if($printCompanyProfiles===[])echo '<tr><td colspan="4">Nog geen eigen bedrijfssjablonen.</td></tr>';
echo '</tbody></table></div>';
if($selected!==null){
    echo '<h3>Historie · '.$h($selected['label']).'</h3>';
    try{
        $profileHistory=$printProfileRepository->history($selected['key']);
        echo '<div class="table-scroll"><table><thead><tr><th>Revisie</th><th>Naam</th><th>Datum (UTC)</th><th>Operator</th><th>Reden</th><th>Voorbeeld</th></tr></thead><tbody>';
        foreach($profileHistory as $prior)echo '<tr><td>v'.$prior['version'].'</td><td>'.$h($prior['label']).'</td><td>'.$h($prior['created_at']).'</td><td>'.$h($prior['actor']).'</td><td>'.$h($prior['reason']).'</td><td><a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;print_profile='.$h($prior['id']).'" target="_blank" rel="noopener">Open met deze instellingen</a></td></tr>';
        echo '</tbody></table></div><p class="muted">De opgeslagen indeling blijft exact bewaard; het voorbeeld gebruikt de huidige toegankelijke conceptcalculatie, geen historische uitgifte.</p>';
    }catch(Throwable){echo '<p role="alert">Revisiehistorie tijdelijk niet beschikbaar.</p>';}
    echo '<p><a href="'.$workbenchUrl.'?draft_id='.$draft.'#calc-management">Nieuw bedrijfssjabloon</a></p>';
}
if($mayManage){
    $defaults=$selected['columns']??array_fill_keys(array_keys($printProfileRepository::COLUMNS),true);
    echo '<h3>'.($selected===null?'Nieuw bedrijfssjabloon':'Nieuwe revisie van bestaand sjabloon').'</h3><form method="post" action="'.$workbenchUrl.'" class="calc-company-profile-form"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="save_company_print_profile"><input type="hidden" name="profile_key" value="'.$h($selected['key']??'').'"><input type="hidden" name="expected_profile_revision" value="'.(int)($selected['version']??0).'">';
    echo '<label>Naam <input name="profile_label" maxlength="100" required value="'.$h($selected['label']??'').'"></label><fieldset><legend>Standaard zichtbaarheid</legend><label><input type="checkbox" name="profile_details" value="1"'.(($selected['details']??true)?' checked':'').'> Toon regeldetails</label><label><input type="checkbox" name="profile_notes" value="1"'.(($selected['notes']??false)?' checked':'').'> Toon interne notities</label></fieldset>';
    echo '<fieldset><legend>Standaardkolommen</legend><div class="calc-print-selection">';
    foreach($printProfileRepository::COLUMNS as $column=>$label)echo '<label><input type="checkbox" name="profile_columns[]" value="'.$h($column).'"'.(!empty($defaults[$column])?' checked':'').'> '.$h($label).'</label>';
    echo '</div><p>Omschrijving, directe kosten en opties blijven altijd beschikbaar.</p></fieldset><label>Wijzigingsreden <textarea name="profile_reason" maxlength="255" required></textarea></label><button type="submit">'.($selected===null?'Sjabloon opslaan':'Nieuwe revisie opslaan').'</button></form>';
}else echo '<p class="muted">Alleen een bevoegde sitebeheerder kan bedrijfssjablonen maken of wijzigen.</p>';
echo '</section>';
