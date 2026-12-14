<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;
require_once __DIR__.'/OfficeMaintenancePolicy.php';

final class OfficeMaintenancePolicyView
{
    private static function h(mixed $value): string {return htmlspecialchars(is_scalar($value)?(string)$value:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function options(array $values,mixed $selected): string
    {
        $out='';foreach($values as $v=>$label)$out.='<option value="'.self::h($v).'"'.((string)$v===(string)$selected?' selected':'').'>'.self::h($label).'</option>';return $out;
    }
    public static function editor(array $d,bool $manage): string
    {
        $policy=$d['maintenance_policy']??null;
        $profile=$policy===null?OfficeMaintenancePolicy::example():$policy['profiles'][$policy['active']];
        $h='<p class="mjop-note">Stel dit beleid vast vóór de inspectie. Versleep ieder drieluik over dezelfde schaal 1–9. Hoog, gemiddeld en laag blijven aaneengesloten. Dit zijn opdrachtgeverskeuzes, geen voorgeschreven NEN-waarden. De bestaande technische veiligheidsbeoordeling en uiterste termijnen blijven leidend.</p>';
        $h.='<p>'.($policy===null?'Nog geen vastgesteld profiel. Getoonde posities zijn uitsluitend voorbeeldwaarden.':'Actief sjabloon: <strong>'.self::h($profile['name']).'</strong> · versie '.self::h(substr($policy['active'],0,12))).'</p>';
        $h.='<div class="mjop-form-grid"><label class="mjop-field"><span>Naam beleidsprofiel</span><input name="entity[name]" required maxlength="180" value="'.self::h($profile['name']).'"'.(!$manage?' disabled':'').'></label><label class="mjop-field"><span>Plantype</span><select name="entity[plan_type]"'.(!$manage?' disabled':'').'>'.self::options(['mjop'=>'MJOP','dmjop'=>'DMJOP'],$profile['plan_type']).'</select></label></div>';
        $h.='<div class="mjop-policy-scroll"><div class="mjop-policy-matrix"><div class="mjop-policy-row"><strong>Risicoaspect</strong><div class="mjop-policy-scale">';
        for($n=1;$n<=9;$n++)$h.='<span>'.$n.'</span>';
        $h.='</div></div>';
        foreach(OfficeMaintenancePolicy::ASPECTS as $key=>$label){
            $start=$profile['starts'][$key];
            $h.='<div class="mjop-policy-row"><label for="mjop-ri-'.$key.'">'.self::h($label).'</label><div class="mjop-policy-track" data-mjop-policy-track><div class="mjop-policy-scale" aria-hidden="true">';
            for($n=1;$n<=9;$n++){$position=$n-$start;$h.='<span'.($position>=0&&$position<=2?' data-ri-level="'.$position.'"':'').'>'.($position>=0&&$position<=2?['H','G','L'][$position]:'·').'</span>';}
            $h.='</div><input id="mjop-ri-'.$key.'" type="range" min="1" max="7" step="1" value="'.$start.'" name="entity[starts]['.$key.']" data-mjop-policy-range aria-label="'.self::h($label).'" aria-valuetext="'.$start.', '.($start+1).', '.($start+2).'"'.(!$manage?' disabled':'').'></div></div>';
        }
        $h.='<div class="mjop-policy-row"><strong>PRI 1–4</strong><div class="mjop-policy-scale">';
        foreach($profile['pri'] as $i=>$value)$h.='<select aria-label="PRI voor RI '.($i+1).'" name="entity[pri]['.$i.']"'.(!$manage?' disabled':'').'>'.self::options([1=>'1',2=>'2',3=>'3',4=>'4'],$value).'</select>';
        $h.='</div></div></div></div><p class="mjop-note">H = hoog, G = gemiddeld, L = laag. 1 = hoogste RI-prioriteit; 9 = laagste. PRI-indeling is onafhankelijk aanpasbaar. Alle opgeslagen profielen blijven als versies in dit dossier beschikbaar.</p>';
        $rules=$profile['year_rules']??[];
        $h.='<details class="mjop-editor"'.($rules!==[]?' open':'').'><summary>Planjaarregels vooraf vastleggen</summary><p class="mjop-note">Aantal jaren na inspectiedatum; de kortste van conditie-, RI- en PRI-termijn begrenst het advies. Technische uiterste jaren en veiligheid gaan voor. Leeg laten als er nog geen onderbouwde beleidsregel is. Geen voorgeschreven NEN-planjaren.</p><label class="mjop-field"><span>Bron / beleidsbesluit</span><input name="entity[year_rules][source]" maxlength="500" value="'.self::h($rules['source']??'').'"'.(!$manage?' disabled':'').'></label>';
        foreach(['condition'=>[6,'Conditie'],'ri'=>[9,'RI'],'pri'=>[4,'PRI']] as $key=>[$count,$label]){
            $h.='<div class="mjop-form-grid">';
            for($i=0;$i<$count;$i++)$h.='<label class="mjop-field"><span>'.$label.' '.($i+1).' (jaren)</span><input type="number" min="0" max="60" step="1" name="entity[year_rules]['.$key.']['.$i.']" value="'.self::h($rules[$key][$i]??'').'"'.(!$manage?' disabled':'').'></label>';
            $h.='</div>';
        }
        return $h.'</details>';
    }
    public static function assessmentFields(array $d,array $defect): string
    {
        $policy=$d['maintenance_policy']??null;
        if($policy===null)return '<p class="mjop-note">RI/PRI nog niet beschikbaar: stel eerst het onderhoudsbeleid vast.</p>';
        $a=$defect['policy_assessment']??[];$hash=$policy['active'];
        $h='<fieldset class="mjop-inspection-group"><legend>RI 1–9 en PRI 1–4</legend><p class="mjop-note">Profiel '.self::h($policy['profiles'][$hash]['name']).' · '.self::h(substr($hash,0,12)).'. Hoogste prioriteit uit de beoordeelde aspecten is leidend. Dit is opdrachtgeversbeleid, geen NEN-conditiescore.</p>';
        if($a!==[])$h.='<p>'.self::h(self::summary($d,$defect)).'</p>';
        $h.='<label class="mjop-check"><input type="checkbox" name="entity[assessment_apply]" value="1"><span>RI/PRI expliciet vastleggen of herbeoordelen met het actieve profiel</span></label><input type="hidden" name="entity[assessment_profile]" value="'.self::h($hash).'"><div class="mjop-form-grid">';
        foreach(OfficeMaintenancePolicy::ASPECTS as $key=>$label)$h.='<label class="mjop-field"><span>'.self::h($label).'</span><select name="entity[risk_effects]['.$key.']">'.self::options([''=>'Nog niet beoordeeld','high'=>'Hoog','medium'=>'Gemiddeld','low'=>'Laag','none'=>'Niet van toepassing'],$a['effects'][$key]??'').'</select></label>';
        $h.='<label class="mjop-field"><span>Handmatige RI</span><select name="entity[ri_override]">'.self::options([''=>'Automatisch']+array_combine(range(1,9),range(1,9)),$a['ri_override']??'').'</select></label><label class="mjop-field"><span>Handmatige PRI</span><select name="entity[pri_override]">'.self::options([''=>'Automatisch']+array_combine(range(1,4),range(1,4)),$a['pri_override']??'').'</select></label><label class="mjop-field mjop-field-wide"><span>Motivatie handmatige afwijking</span><textarea name="entity[assessment_reason]" maxlength="2000" rows="2">'.self::h($a['reason']??'').'</textarea></label></div><p class="mjop-note">Zonder expliciete bevestiging blijft de eerdere beoordeling ongewijzigd. Een handmatige RI bepaalt de afgeleide PRI, tenzij ook PRI bewust wordt overschreven. Het afzonderlijke veiligheidsrisico wordt niet gewijzigd.</p></fieldset>';
        return $h;
    }
    public static function summary(array $d,array $defect): string
    {
        $a=$defect['policy_assessment']??null;if(!is_array($a))return 'RI/PRI niet beoordeeld';
        return 'RI '.($a['ri']??'—').' · PRI '.($a['pri']??'—').' (berekend '.($a['computed_ri']??'—').'/'.($a['computed_pri']??'—').')'.(($a['profile_hash']??'')!==($d['maintenance_policy']['active']??null)?' · eerdere beleidsversie; herbeoordeling nodig':'');
    }
}
