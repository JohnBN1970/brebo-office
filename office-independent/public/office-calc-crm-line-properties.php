<?php
declare(strict_types=1);
if(!$repo::linePropertiesAvailable())return;
$propertiesInvalid=($_POST['action']??'')==='save_line_properties'&&($_POST['line_id']??'')===(string)$line['line_id']&&($actionError!==''||$conflict!=='');
$propertyInput=$propertiesInvalid?$_POST:$line;
$propertyText=static fn(string $name,string $fallback=''):string=>is_scalar($propertyInput[$name]??null)?(string)$propertyInput[$name]:$fallback;
$ruleType=$propertyText('rule_type','normal');
$distribution=$line['distribution']??[];
if($propertiesInvalid)$distribution=['basis'=>$propertyText('distribution_basis','direct_cost'),'targets'=>is_array($_POST['distribution_targets']??null)?$_POST['distribution_targets']:[],'weights'=>is_array($_POST['distribution_weights']??null)?$_POST['distribution_weights']:[]];
echo '<form id="calc-properties-'.$rowNumber.'" class="calc-line-properties" method="post" action="'.$workbenchUrl.'"'.($propertiesInvalid?' data-properties-error':'').'><input type="hidden" name="action" value="save_line_properties"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><input type="hidden" name="line_id" value="'.$h((string)$line['line_id']).'"><div class="calc-fields"><label>Regeltype <select name="rule_type">';
foreach(\Brebo\Office\Calculation\OfficeCalcLineRules::LABELS as $type=>$label)echo '<option value="'.$type.'"'.($type===$ruleType?' selected':'').'>'.$h($label).'</option>';
echo '</select></label><label>Btw kostenregel (%) <input name="vat_percent" type="number" min="0" max="100" step="0.01" required value="'.$h($propertyText('vat_percent','21')).'"></label><label data-rule-actual'.($ruleType==='adjustable'?'':' hidden').'>Werkelijke hoeveelheid <input name="actual_quantity" type="number" min="0" max="999999.9999" step="0.0001" value="'.$h($propertyText('actual_quantity')).'" placeholder="Leeg: contracthoeveelheid"></label></div>';
echo '<p class="muted">Opties staan buiten de basisprijs. Notities hebben geen bedrag. Verrekenbare regels gebruiken de werkelijk ingevulde hoeveelheid; leeg laten herstelt de contracthoeveelheid. Btw hoort bij deze kostenregel; de offerteketen rekent met bedragen exclusief btw. De controlemarkering vervalt zodra de regel wordt gewijzigd.</p>';
$visibility=$propertyText('print_visibility',(string)($line['print_visibility']??'profile'));
echo '<fieldset><legend>Interne afdruk</legend><label>Regelzichtbaarheid <select name="print_visibility">';
foreach(\Brebo\Office\Calculation\OfficeCalcLineRules::PRINT_VISIBILITY as $mode=>$label)
    echo '<option value="'.$h($mode).'"'.($visibility===$mode?' selected':'').'>'.$h($label).'</option>';
echo '</select></label><p class="muted">De opgeslagen keuze geldt als standaard bij interne afdrukken, ook voor notities. Een dichtgeklapte paragraaf of recept blijft leidend. Het bedrag blijft volledig in de paragraaf en het calculatietotaal. Deze instelling geeft geen toestemming om interne informatie in een klantofferte op te nemen.</p></fieldset>';
if(($line['rule_type']??'')==='option')echo '<p>Optiekosten buiten basis: <strong>€ '.number_format((float)($line['option_total']??'0'),2,',','.').'</strong></p>';
if(($line['actual_quantity']??null)!==null)echo '<p>Contracthoeveelheid '.$h((string)$line['quantity_decimal']).' · werkelijk '.$h((string)$line['actual_quantity']).' '.$h((string)$line['unit']).'.</p>';
echo '<fieldset data-rule-distribution'.($ruleType==='distributed'?'':' hidden').'><legend>Verdiscontering over eindparagrafen</legend><input type="hidden" name="distribution_targets_present" value="1"><label>Grondslag <select name="distribution_basis">';
foreach(['direct_cost'=>'Directe kosten','labour'=>'Arbeidskosten','material'=>'Materiaalkosten','quantity'=>'Hoeveelheid','equal'=>'Gelijk verdelen','manual'=>'Handmatige gewichten'] as $basis=>$label)echo '<option value="'.$basis.'"'.(($distribution['basis']??'direct_cost')===$basis?' selected':'').'>'.$h($label).'</option>';
echo '</select></label><div class="calc-fields">';
foreach($calcHeadings as $heading){
    if(getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled'&&(($heading['depth']??0)===0||!($heading['is_leaf']??false)))continue;
    $id=(int)$heading['id'];$targets=array_map('intval',$distribution['targets']??[]);
    $weight=$distribution['weights'][$id]??'1';if(!is_scalar($weight))$weight='';
    echo '<label class="calc-distribution-target"><span><input type="checkbox" name="distribution_targets[]" value="'.$id.'"'.(in_array($id,$targets,true)?' checked':'').'> '.$h($heading['heading_code'].' · '.$heading['title']).'</span><span>Handmatig gewicht <input name="distribution_weights['.$id.']" type="number" min="0" step="0.0001" value="'.$h((string)$weight).'"></span></label>';
}
echo '</div><p class="muted">De bronregel blijft eenmaal in de directe kosten. De verdeling toont de toerekening per gekozen eindparagraaf.</p></fieldset><button type="submit">Regeleigenschappen opslaan</button></form>';
