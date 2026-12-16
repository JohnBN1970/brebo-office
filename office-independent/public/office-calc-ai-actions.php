<?php
declare(strict_types=1);
// Main workbench has already authenticated the operator and checked its CSRF cookie.
if (!isset($action) || !in_array($action,['ai_suggest','ai_review'],true)) return;
if (!isset($calcAi,$actor,$draft,$csrf,$workbenchUrl) || !$calcAi instanceof \Brebo\Office\Calculation\OfficeCalcAiAssistant)
    throw new DomainException('De calculatiespecialist is nog niet beschikbaar.');
if (!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])) throw new DomainException('Het formulier is verlopen. Open de calculatie opnieuw.');
$calcAiText=static function(string $key,string $default=''):string {
    $value=$_POST[$key]??$default;if(!is_string($value))throw new DomainException('Ongeldige formulierinvoer.');return trim($value);
};
$calcAiExpected=$calcAiText('expected_revision');
if ($action==='ai_suggest') {
    $ids=$_POST['ai_line_ids']??[];
    if (!is_array($ids)||!array_is_list($ids)) throw new DomainException('Kies geldige calculatieregels.');
    $element=$calcAiText('ai_element');$elementId=0;$elementRevision=0;
    if ($element!=='') {
        if (!preg_match('/^([1-9][0-9]{0,17})@([1-9][0-9]{0,8})$/D',$element,$match)) throw new DomainException('Kies een actueel bouwdeel.');
        $elementId=(int)$match[1];$elementRevision=(int)$match[2];
    }
    $knowledge=[];$knowledgeIds=$_POST['ai_knowledge_ids']??[];
    if (!is_array($knowledgeIds)||!array_is_list($knowledgeIds)) throw new DomainException('Kies geldige kennisbronnen.');
    if ($knowledgeIds!==[]) $knowledge=['project_id'=>$calcAiText('ai_knowledge_project'),'domain'=>$calcAiText('ai_knowledge_domain','calculation'),'ids'=>$knowledgeIds];
    $calcAi->suggest($actor,$draft,$calcAiText('ai_mode','review'),$calcAiText('ai_question'),
        ['line_ids'=>$ids,'element_id'=>$elementId,'element_revision'=>$elementRevision,'width_m'=>$calcAiText('ai_width_m'),'height_m'=>$calcAiText('ai_height_m')],$calcAiExpected,$knowledge);
} else {
    $id=$calcAiText('ai_proposal_id');$decision=$calcAiText('ai_decision');$reason=$calcAiText('ai_reason');
    if ($calcAiText('ai_confirm')!=='1') throw new DomainException('Bevestig dat je het voorstel en de bronnen hebt gecontroleerd.');
    $adjustment=[];
    if ($decision==='adjust') {
        $row=$calcAi->get($actor,$draft,$id);
        if ($row['payload']['kind']==='recipe') {
            $input=$calcAi->recipeInput($row,[],false);
            $posted=$_POST['ai_recipe_lines']??null;
            if (!is_array($posted)||count($posted)!==count($input['lines'])) throw new DomainException('Controleer alle voorgestelde receptregels.');
            foreach ($input['lines'] as &$line) {
                $values=$posted[$line['key']]??null;
                if (!is_array($values)||array_diff(array_keys($values),['factor','unit_cost','norm_source','description'])!==[])
                    throw new DomainException('Alleen omschrijving, norm, prijs en normbron kunnen hier worden aangepast.');
                foreach (['factor','unit_cost','norm_source','description'] as $field) {
                    if (!array_key_exists($field,$values)||!is_string($values[$field])) throw new DomainException('Onvolledige receptbeoordeling.');
                    $value=trim($values[$field]);
                    $line[$field]=in_array($field,['factor','unit_cost'],true)?str_replace(',','.',$value):$value;
                }
            }
            unset($line);
            $adjustment=['input'=>$input];
        } elseif ($row['payload']['kind']==='line') {
            $adjustment=['value'=>str_replace(',','.',$calcAiText('ai_value'))];
        } else throw new DomainException('Dit advies bevat geen wijziging om aan te passen.');
    }
    $calcAi->review($actor,$draft,$id,$decision,$reason,$calcAiExpected,$adjustment,$materialSource??null);
}
$calcAiQuery=['draft_id'=>$draft];
if (($calcAiProject??null)!==null) {$calcAiQuery['ai_project']=$calcAiProject;$calcAiQuery['ai_domain']=$calcAiDomain;}
header('Location: '.$workbenchUrl.'?'.http_build_query($calcAiQuery,'','&',PHP_QUERY_RFC3986).'#calc-ai',true,303);
exit;
