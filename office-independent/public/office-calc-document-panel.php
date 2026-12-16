<?php
declare(strict_types=1);
if (!isset($draft,$actor,$csrf,$h,$expectedRevision,$workbenchUrl,$calcDealBuildings)) return;
$takeoffBuilding=0;$takeoffDocuments=[];$documentProposal=null;$takeoffReceipt=null;
$buildingChoice=$_GET['takeoff_building_id']??$_POST['takeoff_building_id']??'';
if (is_string($buildingChoice)&&preg_match('/^[1-9][0-9]{0,17}$/D',$buildingChoice)) $takeoffBuilding=(int)$buildingChoice;
elseif ($buildingChoice===''&&count($calcDealBuildings)===1) $takeoffBuilding=(int)$calcDealBuildings[0]['building_id'];
$reviewToken=$_GET['document_review']??$_POST['document_review']??'';
if (is_string($reviewToken)&&preg_match('/^[a-f0-9]{32}$/D',$reviewToken)) {
    $pending=$_SESSION['calc_document_reviews'][$reviewToken]??null;
    if (is_array($pending)&&($pending['actor_id']??null)===$actor&&($pending['draft_id']??null)===$draft&&($pending['expires']??0)>=time()) {
        try {
            if ($documentTakeoff===null) throw new DomainException('Documentreview is niet beschikbaar.');
            $documentProposal=$documentTakeoff->validatePendingReview($actor,$draft,$pending);
            $takeoffBuilding=(int)$documentProposal['building_id'];
        } catch (Throwable) {
            unset($_SESSION['calc_document_reviews'][$reviewToken]);
            $documentProposal=null;
            $documentTakeoffNotice='Deze documentreview is niet meer beschikbaar. Controleer de huidige bron en toegangsrechten.';
        }
    } else $documentTakeoffNotice='De documentreview is verlopen. Selecteer de documenten opnieuw.';
}
if ($documentTakeoff!==null&&$takeoffBuilding>0) {
    try {
        $takeoffDocuments=$documentTakeoff->candidates($actor,$draft,$takeoffBuilding);
        if (is_string($_GET['document_receipt']??null)) $takeoffReceipt=$documentTakeoff->receipt($actor,$draft,$takeoffBuilding,$_GET['document_receipt']);
    } catch (DomainException $error) { $documentTakeoffNotice=$error->getMessage(); }
    catch (Throwable) { $documentTakeoffNotice='Documenten voor dit gebouw konden niet worden gelezen. Controleer de dossierkoppeling en toegangsrechten.'; }
}
$documentUrl=static fn(int $id):string=>$workbenchUrl.'?draft_id='.$draft.'&amp;takeoff_building_id='.$takeoffBuilding.'&amp;document_preview_id='.$id;
echo '<details id="calc-documents" class="calc-section"'.($documentProposal!==null||$takeoffReceipt!==null?' open':'').'><summary>Tekeningen en hoeveelheden</summary><section class="panel">';
echo '<p>Selecteer documenten uit het gebouw- of projectdossier. Controleer de herkende posities en maatvoering; de bevestigde gegevens worden een bouwdeelbron voor deze calculatie.</p>';
if ($takeoffReceipt!==null) {
    echo '<p class="calc-status calc-status-ok" role="status">Documentreview verwerkt: '.count($takeoffReceipt['elements']).' bouwdeelbron(nen) opgeslagen. De herkomst en gecontroleerde maatvoering staan in de gebouwgeschiedenis.</p><p class="calc-context-links">';
    foreach ($takeoffReceipt['elements'] as $element) echo '<a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;recipe_id=new&amp;recipe_element='.(int)$element['element_id'].'#calc-recipes">Recept maken voor '.$h($element['position']).'</a>';
    echo '</p>';
}
if ($documentTakeoffNotice!=='') echo '<p class="muted" role="status">'.$h($documentTakeoffNotice).'</p>';
if ($documentTakeoff!==null&&$calcDealBuildings!==[]) {
    echo '<form method="get" action="'.$workbenchUrl.'#calc-documents" class="calc-recipe-fields"><input type="hidden" name="draft_id" value="'.$draft.'"><label>Gebouw<select name="takeoff_building_id" required><option value="">Kies het gebouw</option>';
    foreach ($calcDealBuildings as $building) echo '<option value="'.(int)$building['building_id'].'"'.((int)$building['building_id']===$takeoffBuilding?' selected':'').'>'.$h($building['name']).'</option>';
    echo '</select></label><div><button type="submit" class="calc-secondary-button">Documenten bekijken</button></div></form>';
    if ($takeoffDocuments!==[]) {
        echo '<form method="post" action="'.$workbenchUrl.'"><input type="hidden" name="action" value="propose_document_takeoff"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="takeoff_building_id" value="'.$takeoffBuilding.'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><fieldset><legend>Brondocumenten · maximaal vijf tegelijk</legend>';
        foreach ($takeoffDocuments as $document) echo '<label class="calc-document-choice"><input type="checkbox" name="document_ids[]" value="'.(int)$document['id'].'"> '.$h($document['title']).' <small>'.$h($document['filename']).'</small> <a href="'.$documentUrl((int)$document['id']).'" target="_blank" rel="noopener">Bron bekijken</a></label>';
        echo '</fieldset><p class="muted">Herkenning leest tabellen met Merk/Positie, Aantal en expliciete maateenheden. Ontbrekende waarden blijven open voor controle.</p><button type="submit">Hoeveelheden voorstellen</button></form>';
    } elseif ($takeoffBuilding>0&&$documentTakeoffNotice==='') echo '<p>Geen toegankelijke documenten met een ondersteund formaat bij dit gebouw gevonden.</p>';
}
if ($documentProposal!==null) {
    echo '<h3>Posities controleren · '.$h($documentProposal['building_name']).'</h3><p>Bevestig iedere positie die moet worden verwerkt. Bij een bestaand merk kies je expliciet welk bouwdeel wordt herzien. De maten hieronder zijn meters.</p>';
    foreach ($documentProposal['issues'] as $issue) echo '<p class="calc-alert">'.$h($issue).'</p>';
    if ($documentProposal['rows']!==[]) {
        echo '<form method="post" action="'.$workbenchUrl.'"><input type="hidden" name="action" value="publish_document_takeoff"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="document_review" value="'.$h($documentProposal['id']).'"><input type="hidden" name="takeoff_building_id" value="'.$takeoffBuilding.'"><div class="calc-scroll"><table class="calc-document-review"><thead><tr><th>Controle</th><th>Positie en bron</th><th>Aantal</th><th>Breedte (m)</th><th>Hoogte (m)</th><th>Indeling en verwerking</th></tr></thead><tbody>';
        foreach ($documentProposal['rows'] as $index=>$source) {
            $values=$source;$posted=$_POST['document_rows'][$index]??null;
            if (is_array($posted)) foreach (['position','description','quantity','width_m','height_m','classification','target','reviewed'] as $field) if (is_string($posted[$field]??null)) $values[$field]=$posted[$field];
            $prefix='document_rows['.$index.']';$document=$documentProposal['documents'][(string)$source['document_id']];
            echo '<tr><td><label><input type="checkbox" name="'.$prefix.'[reviewed]" value="1"'.(($values['reviewed']??'')==='1'?' checked':'').'> Gecontroleerd</label></td><td><label>Merk / positie<input name="'.$prefix.'[position]" maxlength="100" value="'.$h($values['position']).'"></label><label>Omschrijving<input name="'.$prefix.'[description]" maxlength="255" value="'.$h($values['description']).'"></label><details><summary>Bron en herkenning</summary><p><a href="'.$documentUrl((int)$source['document_id']).'" target="_blank" rel="noopener">'.$h($document['filename']).'</a> · bronregel '.(int)$source['source_row'].($source['source_page']!==null?' · pagina '.(int)$source['source_page']:'').'</p><blockquote>'.$h($source['source_fragment']).'</blockquote>';
            foreach ($source['issues'] as $issue) echo '<p class="calc-alert">'.$h($issue).'</p>';
            echo '</details></td>';
            foreach (['quantity'=>'Aantal','width_m'=>'Breedte in meters','height_m'=>'Hoogte in meters'] as $field=>$label) echo '<td><label>'.$label.'<input name="'.$prefix.'['.$field.']" inputmode="decimal" maxlength="20" value="'.$h($values[$field]).'" placeholder="Onbekend"></label></td>';
            echo '<td><label>Bouwdeelcode<input name="'.$prefix.'[classification]" maxlength="2" pattern="[0-9]{2}" value="'.$h($values['classification']).'" placeholder="Bijv. 31"></label><label>Verwerken als<select name="'.$prefix.'[target]"><option value="">Nieuw bouwdeel</option>';
            foreach ($documentProposal['existing_elements'] as $element) {
                $key=(int)$element['id'].':'.(int)$element['revision'];
                echo '<option value="'.$key.'"'.(($values['target']??'')===$key?' selected':'').'>'.$h($element['element_code'].' · '.$element['description']).' · revisie '.(int)$element['revision'].'</option>';
            }
            echo '</select></label></td></tr>';
        }
        echo '</tbody></table></div><label>Toelichting op de controle<textarea name="document_review_reason" maxlength="1000" required>'.$h(is_string($_POST['document_review_reason']??null)?$_POST['document_review_reason']:'').'</textarea></label><input type="hidden" name="document_review_complete" value="1"><div class="calc-form-actions"><button type="submit">Gecontroleerde posities in gebouw opslaan</button></div></form>';
    }
}
echo '</section></details>';
