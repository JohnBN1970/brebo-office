<?php
declare(strict_types=1);
if (!isset($h,$draft,$actor,$workbenchUrl,$csrf,$expectedRevision)) return;
echo '<section class="panel calc-ai-panel" id="calc-ai"><h2>Calculatiespecialist</h2>';
if (!isset($calcAi) || !$calcAi instanceof \Brebo\Office\Calculation\OfficeCalcAiAssistant) {
    echo '<p>De calculatiespecialist is nog niet vrijgegeven voor deze omgeving.</p></section>';return;
}
$calcAiForm=$workbenchUrl.'?draft_id='.(int)$draft.'#calc-ai';
$calcAiHidden=static function(string $action)use($h,$draft,$csrf,$expectedRevision):string {
    return '<input type="hidden" name="action" value="'.$h($action).'"><input type="hidden" name="draft_id" value="'.(int)$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'">';
};
$calcAiPosted=($_POST['action']??'')==='ai_suggest'?$_POST:[];
$calcAiValue=static fn(string $key,string $fallback=''):string=>is_string($calcAiPosted[$key]??null)?$calcAiPosted[$key]:$fallback;
$calcAiCostLabels=['labor'=>'Arbeid','material'=>'Materiaal','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overig'];
$calcAiBasisLabels=['source'=>'Bouwdeelbron','item'=>'Aantal bouwdelen','area_m2'=>'Oppervlakte (m²)','perimeter_m'=>'Omtrek (m)','line'=>'Andere receptregel'];
echo '<p>Vraag een voorstel op basis van geselecteerde calculatieregels of één bouwdeel. Controleer daarna de bron, hoeveelheid, norm en prijs. Alleen jouw bevestigde beoordeling wijzigt de calculatie.</p>';
if (($calcAiWarning??'')!=='') echo '<p class="calc-alert" role="status">'.$h($calcAiWarning).'</p>';
echo '<form method="post" action="'.$h($calcAiForm).'">'.$calcAiHidden('ai_suggest').'<div class="calc-recipe-fields">';
echo '<label>Vraagsoort <select name="ai_mode">';
foreach (['recipe'=>'Nieuw bouwdeelrecept','quantity'=>'Hoeveelheden controleren','labor_norm'=>'Arbeidsnorm beoordelen','review'=>'Calculatie beoordelen'] as $value=>$label) echo '<option value="'.$value.'"'.($calcAiValue('ai_mode','review')===$value?' selected':'').'>'.$h($label).'</option>';
echo '</select></label><label>Vraag <textarea name="ai_question" rows="3" maxlength="2000" required>'.$h($calcAiValue('ai_question')).'</textarea></label>';
echo '<label>Calculatieregels (maximaal 20) <select name="ai_line_ids[]" multiple size="5">';
$selected=is_array($calcAiPosted['ai_line_ids']??null)?$calcAiPosted['ai_line_ids']:[];
foreach ($lines??[] as $line) echo '<option value="'.$h($line['line_id']).'"'.(in_array($line['line_id'],$selected,true)?' selected':'').'>'.$h($line['description'].' · '.$line['quantity_decimal'].' '.$line['unit']).'</option>';
echo '</select></label><label>Bouwdeel voor nieuw recept <select name="ai_element"><option value="">Geen bouwdeel geselecteerd</option>';
foreach ($calcAiElements??[] as $element) {
    $value=$element['id'].'@'.$element['revision'];
    echo '<option value="'.$h($value).'"'.($calcAiValue('ai_element')===$value?' selected':'').'>'.$h($element['description'].' · '.$element['quantity'].' '.$element['unit'].' · bronrevisie '.$element['revision']).'</option>';
}
echo '</select></label><label>Gecontroleerde breedte (m, indien nodig) <input name="ai_width_m" inputmode="decimal" value="'.$h($calcAiValue('ai_width_m')).'"></label><label>Gecontroleerde hoogte (m, indien nodig) <input name="ai_height_m" inputmode="decimal" value="'.$h($calcAiValue('ai_height_m')).'"></label></div>';
if (($calcAiKnowledge??[])!==[]) {
    echo '<fieldset><legend>Afzonderlijk geautoriseerde projectkennis</legend><input type="hidden" name="ai_knowledge_project" value="'.(int)$calcAiProject.'"><input type="hidden" name="ai_knowledge_domain" value="'.$h($calcAiDomain).'">';
    $calcAiKnowledgeSelected=is_array($calcAiPosted['ai_knowledge_ids']??null)?$calcAiPosted['ai_knowledge_ids']:[];
    foreach ($calcAiKnowledge as $source) echo '<label><input type="checkbox" name="ai_knowledge_ids[]" value="'.$h($source['knowledge_id']).'"'.(in_array($source['knowledge_id'],$calcAiKnowledgeSelected,true)?' checked':'').'> '.$h($source['title'].' · revisie '.$source['revision'].' · '.$source['source_reference']).'</label>';
    echo '</fieldset>';
} else echo '<p class="muted">Zonder geselecteerde kennis gebruikt het voorstel alleen jouw geselecteerde calculatie- en bouwdeelgegevens. Ontbrekende normen en prijzen blijven leeg.</p>';
echo '<button type="submit">Voorstel aanvragen</button></form>';
echo '<details><summary>Goedgekeurde projectkennis selecteren</summary><form method="get" action="'.$h($workbenchUrl).'#calc-ai"><input type="hidden" name="draft_id" value="'.(int)$draft.'"><label>Kennisprojectnummer <input type="number" min="1" name="ai_project" required value="'.($calcAiProject===null?'':(int)$calcAiProject).'"></label><label>Kennisgebied <select name="ai_domain">';
foreach (\Brebo\Office\Documents\OfficeAiKnowledgeView::DOMAINS as $value=>$label) echo '<option value="'.$h($value).'"'.($calcAiDomain===$value?' selected':'').'>'.$h($label).'</option>';
echo '</select></label><button>Beschikbare goedgekeurde kennis tonen</button></form>';
if (($calcAiKnowledgeError??'')!=='') echo '<p class="calc-alert" role="alert">'.$h($calcAiKnowledgeError).'</p>';
elseif ($calcAiProject!==null && $calcAiKnowledge===[]) echo '<p>Geen actuele goedgekeurde kennis in dit toegankelijke project en kennisgebied.</p>';
echo '</details><h3>Voorstellen en beoordelingen</h3>';
try { $calcAiRows=$calcAi->list($actor,$draft); }
catch (Throwable) { echo '<p class="calc-alert" role="alert">De voorstelhistorie is tijdelijk niet beschikbaar.</p></section>';return; }
if ($calcAiRows===[]) echo '<p>Er zijn nog geen voorstellen die je binnen je huidige leesrechten kunt bekijken.</p>';
foreach ($calcAiRows as $row) {
    $proposal=$row['payload'];$kind=$proposal['kind'];$pending=$row['status']==='pending';
    $status=['pending'=>'Te beoordelen','applied'=>'Toegepast','rejected'=>'Afgehandeld zonder wijziging'][$row['status']]??$row['status'];
    echo '<details class="calc-ai-proposal"'.($pending?' open':'').'><summary>'.$h(($kind==='recipe'?$proposal['name']:($kind==='line'?($row['context']['lines'][$proposal['line_id']]['description']??$proposal['line_id']):'Advies')).' · '.$status).'</summary>';
    echo '<p class="calc-ai-advice">'.nl2br($h($row['advice_text'])).'</p><p>'.$h((string)($proposal['reason']??'')).'</p>';
    if (($proposal['source_refs']??[])!==[]) echo '<p class="muted">Bronnen: '.$h(implode(' · ',$proposal['source_refs'])).'</p>';
    if (!$pending) {
        $reviewTime=(new DateTimeImmutable((string)$row['reviewed_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i');
        echo '<p>'.$h((string)$row['review_reason']).' · '.$h($reviewTime).'</p></details>';continue;
    }
    if ($row['stale']) echo '<p class="calc-alert">De calculatie is sinds dit voorstel gewijzigd. Vraag een nieuw voorstel voordat je iets toepast.</p>';
    $reviewPosted=($_POST['action']??'')==='ai_review'&&($_POST['ai_proposal_id']??'')===$row['id']?$_POST:[];
    echo '<form method="post" action="'.$h($calcAiForm).'">'.$calcAiHidden('ai_review').'<input type="hidden" name="ai_proposal_id" value="'.$h($row['id']).'">';
    if ($kind==='line') {
        $label=['quantity'=>'Nettohoeveelheid','labor_norm'=>'Arbeidsnorm (uur per eenheid)','unit_price'=>'Eenheidsprijs'][$proposal['field']];
        echo '<p><strong>'.$h($label).'</strong>: '.$h($proposal['original_value']).' → '.$h($proposal['proposed_value']??'Nog in te vullen').'</p><label>Aangepaste waarde <input name="ai_value" inputmode="decimal" value="'.$h(is_string($reviewPosted['ai_value']??null)?$reviewPosted['ai_value']:'').'" placeholder="'.$h($proposal['proposed_value']??'Vul gecontroleerde waarde in').'"></label>';
    } elseif ($kind==='recipe') {
        echo '<p>Bouwdeel: '.$h($row['context']['element']['description'].' · '.$row['context']['element']['quantity'].' '.$row['context']['element']['unit']).'. Bronrevisie '.(int)$row['context']['element']['revision'].'.</p><div class="calc-scroll"><table><thead><tr><th>Receptregel</th><th>Meetbasis</th><th>Norm / factor</th><th>Prijs per eenheid</th><th>Normbron</th></tr></thead><tbody>';
        foreach ($proposal['lines'] as $line) {
            $fields=is_array($reviewPosted['ai_recipe_lines'][$line['key']]??null)?$reviewPosted['ai_recipe_lines'][$line['key']]:$line;
            $name='ai_recipe_lines['.$line['key'].']';
            echo '<tr><td><input aria-label="Omschrijving" name="'.$h($name.'[description]').'" maxlength="500" required value="'.$h(is_string($fields['description']??null)?$fields['description']:$line['description']).'"><small>'.$h(($calcAiCostLabels[$line['cost_type']]??$line['cost_type']).' · '.$line['unit']).'</small></td><td>'.$h(($calcAiBasisLabels[$line['basis']]??$line['basis']).($line['parent_line_key']===null?'':' · '.$line['parent_line_key'])).'</td>';
            foreach (['factor'=>'Norm of factor','unit_cost'=>'Prijs per eenheid','norm_source'=>'Normbron'] as $field=>$label) echo '<td><input aria-label="'.$h($label).'" name="'.$h($name.'['.$field.']').'"'.($field==='norm_source'?' maxlength="255"':' inputmode="decimal" required').' value="'.$h(is_string($fields[$field]??null)?$fields[$field]:'').'"'.($field==='norm_source'?'':' placeholder="Nog te controleren"').'></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<label>Beoordeling en broncontrole <textarea name="ai_reason" maxlength="1000" required>'.(is_string($reviewPosted['ai_reason']??null)?$h($reviewPosted['ai_reason']):'').'</textarea></label><label><input type="checkbox" name="ai_confirm" value="1" required'.(($reviewPosted['ai_confirm']??'')==='1'?' checked':'').'> Ik heb het voorstel en de bronnen gecontroleerd.</label><div class="calc-form-actions">';
    if (!$row['stale'] && $kind!=='advice') {
        if ($kind==='line'&&$proposal['proposed_value']!==null) echo '<button name="ai_decision" value="apply">Voorstel toepassen</button>';
        echo '<button name="ai_decision" value="adjust">'.($kind==='recipe'?'Gecontroleerd recept toepassen':'Aangepaste waarde toepassen').'</button>';
    }
    echo '<button name="ai_decision" value="reject" formnovalidate>Afhandelen zonder wijziging</button></div></form></details>';
}
echo '</section>';
