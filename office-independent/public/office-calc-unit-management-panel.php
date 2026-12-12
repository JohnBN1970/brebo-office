<?php
declare(strict_types=1);
if(!isset($unitCatalog,$actor,$h,$draft,$workbenchUrl,$csrf))return;
echo '<section class="panel" id="calc-unit-management"><h2>Beheer · eenheden</h2><p>Vaste fysieke eenheden zijn centraal vastgelegd. Eigen eenheden hebben geen automatische omrekenfactor. Bestaande regels en historische eenheden worden nooit hernoemd.</p>';
if(!$collaborationEnabled||!$unitCatalog::available()){echo '<p>Bedrijfseenheden nog niet vrijgegeven. Standaardeenheden blijven beschikbaar.</p></section>';return;}
try{$units=$unitCatalog->latest();$mayManage=$unitCatalog->canManage((string)$actor);}
catch(Throwable){echo '<p role="alert">Eenhedenbeheer tijdelijk niet beschikbaar.</p></section>';return;}
$selectedCode=is_string($_GET['manage_unit']??null)?$_GET['manage_unit']:'';
$selected=$units[$selectedCode]??null;
echo '<details><summary>Vaste eenheden</summary><p>';
foreach($unitCatalog::standard() as $code=>$label)echo $h($code.' · '.$label).' &nbsp; ';
echo '</p></details><div class="table-scroll"><table><thead><tr><th>Code</th><th>Naam</th><th>Status</th><th>Revisie</th><th>Actie</th></tr></thead><tbody>';
foreach($units as $item)echo '<tr><td>'.$h($item['code']).'</td><td>'.$h($item['label']).'</td><td>'.($item['active']?'Actief':'Inactief').'</td><td>'.$item['revision'].'</td><td><a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;manage_unit='.rawurlencode($item['code']).'#calc-unit-management">Historie'.($mayManage?' / wijzigen':'').'</a></td></tr>';
if($units===[])echo '<tr><td colspan="5">Nog geen bedrijfseigen eenheden.</td></tr>';
echo '</tbody></table></div>';
if($selected!==null){
    echo '<h3>Historie · '.$h($selected['code']).'</h3><div class="table-scroll"><table><thead><tr><th>Revisie</th><th>Naam</th><th>Status</th><th>Datum (UTC)</th><th>Gebruiker</th><th>Reden</th></tr></thead><tbody>';
    foreach($unitCatalog->history($selected['code']) as $row)echo '<tr><td>'.$row['revision'].'</td><td>'.$h($row['label']).'</td><td>'.($row['active']?'Actief':'Inactief').'</td><td>'.$h($row['created_at']).'</td><td>'.$h($row['actor']).'</td><td>'.$h($row['reason']).'</td></tr>';
    echo '</tbody></table></div><p><a href="'.$workbenchUrl.'?draft_id='.$draft.'#calc-unit-management">Nieuwe bedrijfseenheid</a></p>';
}
if($mayManage){
    echo '<form method="post" action="'.$workbenchUrl.'"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="save_company_unit"><input type="hidden" name="expected_unit_revision" value="'.($selected['revision']??0).'">';
    echo '<label>Eenheidscode <input name="unit_code" maxlength="32" required pattern="[a-z][a-z0-9_-]{0,31}" value="'.$h($selected['code']??'').'"'.($selected!==null?' readonly':'').'></label>';
    echo '<label>Omschrijving <input name="unit_label" required maxlength="100" value="'.$h($selected['label']??'').'"></label><label><input type="checkbox" name="unit_active" value="1"'.(($selected['active']??true)?' checked':'').'> Actief voor nieuwe regels</label>';
    echo '<label>Wijzigingsreden <input name="unit_reason" required maxlength="255"></label><button type="submit">'.($selected===null?'Eenheid toevoegen':'Eenheid reviseren').'</button></form>';
}else echo '<p>Alleen bevoegd sitebeheer mag bedrijfseenheden wijzigen.</p>';
echo '</section>';
