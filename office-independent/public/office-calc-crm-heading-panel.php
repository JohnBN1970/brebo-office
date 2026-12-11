<?php
declare(strict_types=1);
// Rendered only inside the authorized workbench; writes use its CSRF/revision gate.
if(getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')!=='enabled')return;
$headingTotals=[];$headingCounts=[];$unassigned=0;
$headingMap=array_column($calcHeadings,null,'id');
foreach($lines as $headingLine){
    $headingKey=(int)($headingLine['heading_id']??0);
    if($headingKey===0){++$unassigned;continue;}
    $unitTotal='0.0000';
    foreach(['labor','material','equipment','subcontract','other'] as $component)$unitTotal=bcadd($unitTotal,(string)($headingLine['cost_components'][$component]??'0'),4);
    $headingAmount=($headingLine['rule_type']??'normal')==='distributed'?'0.00000000':(string)($headingLine['direct_total']??bcmul((string)$headingLine['quantity_decimal'],$unitTotal,8));
    foreach(array_merge([$headingKey],$headingMap[$headingKey]['ancestor_ids']??[]) as $rollupId){
        $headingTotals[$rollupId]=bcadd($headingTotals[$rollupId]??'0',$headingAmount,8);
        $headingCounts[$rollupId]=($headingCounts[$rollupId]??0)+1;
    }
}
foreach($ruleSummary['distributions']??[] as $allocation){
    $target=(int)$allocation['heading_id'];
    foreach(array_merge([$target],$headingMap[$target]['ancestor_ids']??[]) as $rollupId)$headingTotals[$rollupId]=bcadd($headingTotals[$rollupId]??'0',(string)$allocation['amount'],8);
}
echo '<details id="calc-headings" class="calc-support-panel" open><summary>Hoofdgroepen · '.count($calcHeadings).' groepen · '.$unassigned.' regels nog niet ingedeeld</summary><section class="panel" aria-label="Calculatiehoofdgroepen"><h3>Indeling en subtotalen</h3>';
if($calcHeadingWarning!=='')echo '<p role="status">'.$h($calcHeadingWarning).'</p>';
else{
    if($calcHeadings!==[]&&getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')!=='enabled'){
        $systemLabels=['nlsfb'=>'NL-SfB','stabu'=>'STABU','free'=>'Vrije code'];
        echo '<div class="table-scroll"><table><thead><tr><th>Stelsel</th><th>Code</th><th>Hoofdgroep</th><th>Regels</th><th>Directe kosten</th></tr></thead><tbody>';
        foreach($calcHeadings as $heading){
            $headingKey=(int)$heading['id'];
            echo '<tr><td>'.$h($systemLabels[$heading['code_system']]??$heading['code_system']).'</td><td>'.$h($heading['heading_code']).'</td><td>'.$h(str_repeat('› ',(int)($heading['depth']??0)).$heading['title']).'</td><td>'.($headingCounts[$headingKey]??0).'</td><td class="numeric">€ '.number_format((float)($headingTotals[$headingKey]??'0'),2,',','.').'</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p class="muted">Maak hieronder een hoofdgroep en daaronder een eindparagraaf. Gebruik Instellingen bij de calculatieregel om deze aan een paragraaf te koppelen. De indeling wijzigt geen hoeveelheden, prijzen of gebouwbronnen.</p>';
    if($collaborationEnabled){
        $headingPost=($_POST['action']??'')==='add_heading'?$_POST:[];
        $headingValue=static fn(string $name):string=>is_string($headingPost[$name]??null)?$headingPost[$name]:'';
        echo '<form method="post" action="'.$workbenchUrl.'" class="calc-heading-create"><input type="hidden" name="action" value="add_heading"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><div class="calc-fields">';
        if(getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled'){
            echo '<label>Plaats in calculatie <select name="parent_heading_id"><option value="">Nieuwe hoofdgroep</option>';
            foreach($calcHeadings as $heading)if(($heading['depth']??0)<3)echo '<option value="'.(int)$heading['id'].'"'.($headingValue('parent_heading_id')===(string)$heading['id']?' selected':'').'>'.$h(str_repeat('› ',(int)($heading['depth']??0)).$heading['heading_code'].' · '.$heading['title']).'</option>';
            echo '</select></label>';
        }
        echo '<label>Classificatie <select name="code_system">';
        foreach(['nlsfb'=>'NL-SfB','stabu'=>'STABU','free'=>'Vrije code'] as $system=>$label)echo '<option value="'.$system.'"'.($headingValue('code_system')===$system?' selected':'').'>'.$label.'</option>';
        echo '</select></label><label>Code <input name="heading_code" maxlength="40" value="'.$h($headingValue('heading_code')).'" placeholder="31" required></label><label>Omschrijving <input name="heading_title" maxlength="200" value="'.$h($headingValue('heading_title')).'" placeholder="Buitenwandopeningen" required></label></div>';
        if(getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled')echo '<p class="muted">Maximaal drie paragraafniveaus per hoofdgroep. Bestaande regels van een groep die wordt onderverdeeld, gaan mee naar de nieuwe eindparagraaf. Parenttotalen bevatten hun onderliggende regels eenmaal.</p>';
        echo '<button type="submit">Groep of paragraaf toevoegen</button></form>';
    }
}
echo '</section></details>';
