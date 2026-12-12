<?php
declare(strict_types=1);
// Only included by the authorized calculation workbench, after canonical read.
if(!isset($deny,$writeAuthorized,$method,$lines,$canonicalTotal)||$writeAuthorized!==true||$method!=='GET'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcPrintProjection.php';
$profiles=\Brebo\Office\Calculation\OfficeCalcPrintProjection::PROFILES+$printCompanyProfiles;
$profileId=$_GET['print_profile']??'';
if(!$collaborationEnabled||!is_string($profileId))$deny(400,'PRINT_PROFILE');
$profile=$profiles[$profileId]??null;
if($profile===null&&str_starts_with($profileId,'company-')){
    try{$profile=$printProfileRepository->find($profileId);}catch(Throwable){$deny(503,'PRINT_PROFILE_SOURCE');}
    if($profile!==null)$profiles[$profileId]=$profile;
}
if($profile===null)$deny(400,'PRINT_PROFILE');
if($calcHeadingWarning!=='')$deny(503,'PRINT_HEADING_SOURCE');
try{
    $printModel=\Brebo\Office\Calculation\OfficeCalcPrintProjection::project($lines,$calcHeadings,$recipeGroups,$canonicalTotal);
}catch(Throwable){$deny(409,'PRINT_TOTAL_MISMATCH');}
$currency=static fn(string $amount):string=>'€ '.number_format((float)$amount,2,',','.');
$printColumns=['description'=>'Omschrijving','quantities'=>'Hoeveelheid / eenheid','hours'=>'Uren','labor'=>'Arbeid','material'=>'Materiaal','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overig','direct'=>'Directe kosten','options'=>'Opties'];
$enabledColumns=['description'=>true,'quantities'=>$profile['quantities'],'hours'=>$profile['hours'],'direct'=>true,'options'=>true];
foreach(['labor','material','equipment','subcontract','other'] as $component)$enabledColumns[$component]=$profile['components'];
foreach($profile['columns']??[] as $column=>$visible)$enabledColumns[$column]=$visible;
$calcLabel=$h((string)($calculationNumber??('concept #'.$draft)));
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Afdrukvoorbeeld '.$calcLabel.' · Calc</title><link rel="stylesheet" href="/office-test/assets/office-calculation.css"></head><body class="calc-print-page" data-calc-print-page="1"><main>';
echo '<nav class="calc-print-controls" aria-label="Afdrukbeheer"><a href="'.$workbenchUrl.'?draft_id='.$draft.'#calc-print">← Terug naar Calc</a><form method="get" action="'.$workbenchUrl.'"><input type="hidden" name="draft_id" value="'.$draft.'"><label>Afdrukprofiel <select name="print_profile">';
foreach($profiles as $key=>$preset)echo '<option value="'.$h($key).'"'.($key===$profileId?' selected':'').'>'.$h($preset['label']).' · v'.$preset['version'].'</option>';
echo '</select></label><button type="submit">Profiel toepassen</button></form><button type="button" data-calc-print-now>Afdrukken / PDF</button></nav>';
echo '<p class="calc-print-controls">De opgeslagen regelkeuzes bepalen de standaard. Wijzigingen in dit voorbeeld gelden alleen voor deze afdruk. Verbergen verandert de opgeslagen calculatie niet; alle directe kosten blijven in de zichtbare paragraaftotalen. Opties blijven buiten de basis.</p>';
echo '<details class="calc-print-controls"><summary>Kolommen instellen</summary><fieldset><legend>Toon kolommen</legend>';
foreach($printColumns as $key=>$label){
    if(in_array($key,['description','direct','options'],true))continue;
    echo '<label><input type="checkbox" data-print-column-control="'.$key.'"'.($enabledColumns[$key]?' checked':'').'> '.$h($label).'</label> ';
}
echo '</fieldset></details><noscript>JavaScript is vereist om details of kolommen tijdelijk te wijzigen. Het standaardprofiel blijft afdrukbaar via het browsermenu.</noscript>';
echo '<article class="calc-print-document"><header class="calc-print-title"><div><small>CompanyControl / Calc</small><h1>'.$h($profile['label']).' · '.$calcLabel.'</h1><p>INTERN CONCEPT · Geen offerte, opdracht of vrijgegeven werkbegroting</p></div><div>Profiel v'.$profile['version'].'</div></header>';
echo '<p>Directe kosten exclusief btw. Verdisconteerde kosten staan op hun bronparagraaf; de interne verdeling wordt niet nogmaals geteld.</p>';
$sectionNumber=0;$rowNumber=0;
foreach($printModel['sections'] as $section){
    $sectionKey='s'.(++$sectionNumber);
    echo '<section class="calc-print-section"><h2>'.$h($section['label']).'</h2><p class="calc-print-subtotal">Paragraaftotaal: <strong>'.$currency($section['direct']).'</strong> · Opties: '.$currency($section['options']).'</p>';
    echo '<details class="calc-print-controls"><summary>Details van deze paragraaf instellen</summary><label><input type="checkbox" data-print-section-control="'.$sectionKey.'"'.($profile['details']?' checked':'').'> Toon alle geselecteerde details in deze paragraaf</label><div class="calc-print-selection">';
    // The form controls and printed cells share opaque local keys, not storage IDs.
    $rowKeys=[];
    foreach($section['entries'] as $index=>$entry){
        if(isset($entry['recipe'])){
            $recipe=$entry['recipe'];$recipeKey=$sectionKey.'-'.$recipe['token'];
            echo '<label><input type="checkbox" data-print-recipe-control="'.$h($recipeKey).'" checked> Receptdetails · '.$h($recipe['name']).'</label>';
        }else{
            $line=$entry['line'];$rowKey='l'.(++$rowNumber);$rowKeys[$index]=$rowKey;
            $default=\Brebo\Office\Calculation\OfficeCalcPrintProjection::defaultLineVisible($line,$profile);
            echo '<label><input type="checkbox" data-print-line-control="'.$rowKey.'"'.($default?' checked':'').'> '.$h((string)$line['description']).'</label>';
        }
    }
    echo '</div></details><div class="calc-print-table-wrap"><table class="calc-print-table"><thead><tr>';
    foreach($printColumns as $key=>$label)echo '<th scope="col" data-print-column="'.$key.'"'.($enabledColumns[$key]?'':' hidden').'>'.$h($label).'</th>';
    echo '</tr></thead><tbody>';
    foreach($section['entries'] as $index=>$entry){
        if(isset($entry['recipe'])){
            $recipe=$entry['recipe'];
            echo '<tr class="calc-print-recipe" data-print-section="'.$sectionKey.'"'.($profile['details']?'':' hidden').'>';
            foreach($printColumns as $key=>$label){
                $value=$key==='description'?'Recept · '.$recipe['name'].($recipe['partial']?' (deel)':''):($key==='direct'?$currency($recipe['direct_total']):'');
                echo '<td data-print-column="'.$key.'"'.($enabledColumns[$key]?'':' hidden').'>'.$h($value).'</td>';
            }
            echo '</tr>';
            continue;
        }
        $line=$entry['line'];
        $recipeKey=isset($entry['recipe_token'])?$sectionKey.'-'.$entry['recipe_token']:'';
        $visible=$profile['details']&&\Brebo\Office\Calculation\OfficeCalcPrintProjection::defaultLineVisible($line,$profile);
        $values=[
            'description'=>(string)$line['description'].(($line['rule_type']??'normal')==='normal'?'':' · '.($line['rule_label']??$line['rule_type'])),
            'quantities'=>(string)($line['effective_quantity']??'').' '.(string)($line['unit']??''),
            'hours'=>isset($line['labor_hours'])?(string)$line['labor_hours']:'—',
            'direct'=>$currency((string)$line['direct_total']),
            'options'=>$currency((string)$line['option_total']),
        ];
        foreach(['labor','material','equipment','subcontract','other'] as $component)$values[$component]=$currency((string)($line['effective_component_totals'][$component]??'0'));
        echo '<tr data-print-section="'.$sectionKey.'" data-print-line="'.$rowKeys[$index].'"'.($recipeKey!==''?' data-print-recipe="'.$h($recipeKey).'"':'').($visible?'':' hidden').'>';
        foreach($printColumns as $key=>$label)echo '<td data-print-column="'.$key.'"'.($enabledColumns[$key]?'':' hidden').'>'.$h($values[$key]).'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div></section>';
}
echo '<section class="calc-print-total"><h2>Totaal directe kosten excl. btw: '.$currency($printModel['direct_total']).'</h2><p>Opties buiten de basis: '.$currency($printModel['options_total']).'</p></section></article>';
echo '<script nonce="'.$scriptNonce.'" src="/office-test/assets/office-calc-workbench.js" defer></script></main></body></html>';
