<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use InvalidArgumentException;

/** Read-only presentation of the exact accepted quotation evidence, after project authorization. */
final class ProjectBudgetExecutionPanel
{
    public static function render(?array $snapshot): string
    {
        $html='<section class="office-budget-execution"><h3>Vastgestelde hoeveelheden en uren</h3>';
        if ($snapshot===null) return $html.'<p>Deze uitgifte bevat geen afzonderlijk vastgelegde uitvoeringsgegevens. Aantallen, eenheden, artikelbronnen en normuren worden niet uit de huidige calculatie aangevuld.</p></section>';
        if (($snapshot['schema']??null)!==1 || !is_array($snapshot['rows']??null) || !is_array($snapshot['labor_summary']??null))
            throw new InvalidArgumentException('Invalid accepted execution view.');
        $summary=$snapshot['labor_summary'];
        if (!is_bool($summary['complete']??null) || !is_int($summary['unknown_lines']??null) || $summary['unknown_lines']<0)
            throw new InvalidArgumentException('Invalid accepted labor summary.');
        $hours=self::number($summary['hours']??null);
        if ($summary['complete']) $html.='<p><strong>'.$hours.' begrote arbeidsuren</strong> in de geaccepteerde calculatie.</p>';
        else $html.='<p><strong>'.$hours.' vastgelegde arbeidsuren</strong>; bij '.(int)$summary['unknown_lines'].' arbeidsregel(s) ontbreken uren. Het volledige urenbudget is daarom nog onbekend.</p>';
        $html.='<p>Deze gegevens horen bij de vergrendelde uitgifte. Latere wijzigingen in calculatie of prijslijst veranderen dit overzicht niet. Opties en notities tellen niet mee in de basistotalen.</p>';
        $groups=[];$unmatched=0;$seen=[];
        $html.='<div class="office-budget-execution__scroll"><table><thead><tr><th>Werkzaamheid</th><th>Aantal en eenheid</th><th>Arbeid</th><th>Materiaal en prijsbron</th><th>Berekening en herkomst</th></tr></thead><tbody>';
        foreach ($snapshot['rows'] as $row) {
            if (!is_array($row) || !is_string($row['source_row_id']??null) || isset($seen[$row['source_row_id']])
                || !is_bool($row['included']??null) || !is_string($row['description']??null)
                || !is_array($row['labor']??null) || !is_array($row['price_source']??null))
                throw new InvalidArgumentException('Invalid or duplicate physical execution row.');
            $seen[$row['source_row_id']]=true;$labor=$row['labor'];$price=$row['price_source'];$recipe=$row['recipe']??null;
            $rule=['normal'=>'Basis','allowance'=>'Stelpost','option'=>'Optie · buiten basis','note'=>'Notitie · buiten basis','distributed'=>'Verdisconteerd','adjustable'=>'Verrekenbaar'][$row['rule_type']??'']??'Vastgelegde regel';
            $quantity=self::quantity($row['physical_quantity']??null,$row['unit']??null);
            $html.='<tr><td>'.self::e($row['description']).'<small>'.self::e($rule).'</small></td><td>'.$quantity;
            if (($row['physical_quantity_reason']??null)==='package_quantity_precision') $html.='<small>De omzetting van verpakkingen past niet exact in vier decimalen. Hoeveelheid controleren; er is niet afgerond.</small>';
            if (is_string($row['contract_quantity']??null)&&is_string($row['effective_quantity']??null)&&bccomp($row['contract_quantity'],$row['effective_quantity'],4)!==0)
                $html.='<small>Contracthoeveelheid: '.self::quantity($row['contract_quantity'],$row['canonical_unit']??null).'</small>';
            if (($row['canonical_unit']??null)!==($row['unit']??null)&&is_string($row['effective_quantity']??null))
                $html.='<small>Vastgelegde prijsbasis: '.self::quantity($row['effective_quantity'],$row['canonical_unit']??null).'</small>';
            if (($row['net_quantity']??null)!==null) $html.='<small>Netto volgens oorspronkelijke invoer: '.self::number($row['net_quantity']).' '.self::e((string)($row['canonical_unit']??'')).'</small>';
            $html.='</td><td>';
            if (($labor['applicable']??false)===true) {
                $shownHours=$row['included']?($labor['hours']??null):($labor['hours_contract']??null);
                $html.=$shownHours===null?'Uren niet vastgelegd':self::number($shownHours).' uur';
                if(!$row['included'])$html.='<small>Buiten het basisurenbudget</small>';
                if(($row['primary_cost_type']??null)==='labor'&&is_array($recipe)&&($recipe['factor']??null)!==null){
                    $basis=['source'=>'bouwdeeleenheid','item'=>'bouwdeel','perimeter_m'=>'m omtrek','area_m2'=>'m² oppervlakte','line'=>'eenheid van bronregel'][$recipe['basis']??'']??'meetbasis';
                    $html.='<small>Receptnorm: '.self::number($recipe['factor']).' uur/'.self::e($basis).'</small>';
                    if(($recipe['parent_line_key']??null)!==null)$html.='<small>Bronregel: '.self::e((string)$recipe['parent_line_key']).'</small>';
                }elseif(($labor['norm']??null)!==null)$html.='<small>Norm: '.self::number($labor['norm']).' uur/'.self::e((string)($row['canonical_unit']??'eenheid')).'</small>';
                if (($labor['rate_code']??null)!==null) $html.='<small>Tarief: '.self::e((string)$labor['rate_code']).'</small>';
                if (($labor['hourly_rate']??null)!==null) $html.='<small>€ '.self::number($labor['hourly_rate']).'/uur</small>';
            } else $html.='—';
            $html.='</td><td>';
            if (($price['article_code']??null)!==null) $html.=self::e((string)$price['article_code']);
            else $html.='Geen vastgelegd catalogusartikel';
            if (($price['supplier']??null)!==null) $html.='<small>'.self::e((string)$price['supplier']).'</small>';
            if (($price['price_date']??null)!==null) $html.='<small>Prijsdatum: '.self::e((string)$price['price_date']).'</small>';
            $html.='</td><td><details><summary>Brongegevens</summary>';
            if (is_array($recipe)) {
                if (($recipe['required_quantity']??null)!==null) $html.='<p>Benodigd: '.self::quantity($recipe['required_quantity'],$recipe['unit']??null).'</p>';
                if (($recipe['purchase_quantity']??null)!==null) $html.='<p>Inkoophoeveelheid: '.self::quantity($recipe['purchase_quantity'],$recipe['unit']??null).'</p>';
                if (($recipe['package_count']??null)!==null) $html.='<p>Verpakkingen: '.self::number($recipe['package_count']).'</p>';
                if (($recipe['package_size']??null)!==null) $html.='<p>Per verpakking: '.self::quantity($recipe['package_size'],$recipe['unit']??null).'</p>';
                if (($recipe['manual_quantity']??null)!==null) $html.='<p>Vastgezette hoeveelheid: '.self::quantity($recipe['manual_quantity'],$recipe['unit']??null).'</p>';
                if (($recipe['formula_matches']??false)!==true) $html.='<p>De vastgelegde hoeveelheid wijkt af van de receptformule. Alleen de aantoonbare hoeveelheid is weergegeven.</p>';
            }
            if (($labor['norm_source']??null)!==null) $html.='<p>Normbron: '.self::e((string)$labor['norm_source']).'</p>';
            if (($price['reference']??null)!==null) $html.='<p>Prijsbron: '.self::e((string)$price['reference']).'</p>';
            if (($price['price_id']??null)!==null) $html.='<p>Vastgelegd prijsmoment #'.self::e((string)$price['price_id']).'</p>';
            $html.='</details></td></tr>';
            $material=($row['primary_cost_type']??null)==='material'||in_array('material',$row['cost_types']??[],true);
            if (!$material||!$row['included']) continue;
            $identity=$price['identity_key']??null;$unit=$row['unit']??null;$physical=$row['physical_quantity']??null;
            if (!is_string($identity)||$identity===''||!is_string($unit)||$unit===''||$physical===null) {$unmatched++;continue;}
            self::number($physical);$key=$identity."\0".$unit;
            if (!isset($groups[$key])) $groups[$key]=['article_code'=>$price['article_code']??'Artikelbron '.$identity,'supplier'=>$price['supplier']??'Niet vastgelegd','unit'=>$unit,'quantity'=>'0.0000','rows'=>0];
            $groups[$key]['quantity']=bcadd($groups[$key]['quantity'],$physical,4);$groups[$key]['rows']++;
        }
        if ($snapshot['rows']===[]) $html.='<tr><td colspan="5">Geen uitvoeringsregels vastgelegd.</td></tr>';
        $html.='</tbody></table></div>';
        if ($groups!==[]) {
            $html.='<h4>Materialen totaal per vastgelegd artikel en eenheid</h4><div class="office-budget-execution__scroll"><table><thead><tr><th>Artikel</th><th>Leverancier</th><th>Hoeveelheid</th><th>Bronregels</th></tr></thead><tbody>';
            foreach ($groups as $group) $html.='<tr><td>'.self::e((string)$group['article_code']).'</td><td>'.self::e((string)$group['supplier']).'</td><td>'.self::quantity($group['quantity'],$group['unit']).'</td><td>'.$group['rows'].'</td></tr>';
            $html.='</tbody></table></div><p>Iedere fysieke bronregel telt eenmaal. Dit overzicht toont de vastgestelde behoefte; bestellingen en ontvangsten hebben hun eigen registratie.</p>';
        }
        if ($unmatched>0) $html.='<p>'.$unmatched.' materiaalregel(s) hebben geen volledig vastgelegde artikelidentiteit, hoeveelheid of eenheid en zijn daarom afzonderlijk weergegeven.</p>';
        return $html.'</section>';
    }

    private static function quantity(mixed $value,mixed $unit): string
    {
        if ($value===null||$unit===null) return 'Niet vastgelegd';
        if (!is_string($unit)||$unit==='') throw new InvalidArgumentException('Invalid execution unit.');
        return self::number($value).' '.self::e($unit);
    }

    private static function number(mixed $value): string
    {
        if (!is_string($value)||!preg_match('/^(?:0|[1-9][0-9]{0,20})\.[0-9]{4}$/D',$value)) throw new InvalidArgumentException('Invalid exact execution number.');
        return str_replace('.',',',rtrim(rtrim($value,'0'),'.'));
    }

    private static function e(string $value): string {return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
