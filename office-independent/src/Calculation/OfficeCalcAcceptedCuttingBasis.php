<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/**
 * Optional frozen rectangular recipe geometry. This is only an accepted
 * estimating basis, NEVER a measurement verification or approved cut list.
 * Existing issued snapshots without the field are unchanged and supported.
 */
final class OfficeCalcAcceptedCuttingBasis
{
    private const CONTRACT='office-accepted-rectangular-basis-v1';
    private const DOC_REF='/^office-doc:[1-9][0-9]{0,17}:[a-f0-9]{64}:takeoff:[a-f0-9]{32}:row:[0-9]{1,6}$/D';

    public static function freeze(array $row,array $metadata,?string $actual):?array
    {
        $recipe=$row['recipe']??null;$source=$metadata['source']??null;$input=$metadata['input']??null;
        if(!is_array($recipe)||!is_array($source)||!is_array($input)||$actual!==null||!self::eligible($row)
            ||!array_key_exists('housing_type_id',$source)||$source['housing_type_id']!==null
            ||($source['unit']??null)!=='st'||!array_key_exists('recipe_quantity',$input)||$input['recipe_quantity']!==''
            ||($input['dwelling_application']??null)!==null)return null;
        $building=self::id($source['building_id']??null);
        $element=self::id($source['id']??null);
        $revision=self::id($source['revision']??null);
        $reference=$source['source_reference']??null;
        $width=self::mm($input['width_m']??null);$height=self::mm($input['height_m']??null);
        $quantity=$source['quantity']??null;
        if($building===null||$element===null||$revision===null||!is_string($reference)||!preg_match(self::DOC_REF,$reference)
            ||$width===null||$height===null||!is_string($quantity)||preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,4})?$/D',$quantity)!==1
            ||bccomp($quantity,bcadd($quantity,'0',0),4)!==0||bccomp($quantity,'1',4)<0||bccomp($quantity,'250',4)>0)return null;
        $count=(int)$quantity;$net=2*($width+$height)*$count;
        if(bccomp(bcdiv((string)$net,'1000',4),$recipe['base_quantity'],4)!==0)return null;
        return ['contract'=>self::CONTRACT,'status'=>'technical_review_required','building_id'=>$building,'element_id'=>$element,
            'element_revision'=>$revision,'source_reference'=>$reference,'recipe_sha256'=>$recipe['source_hash'],
            'element_count'=>$count,'width_mm'=>$width,'height_mm'=>$height,'net_perimeter_mm'=>$net,
            'measurement_verified_for_cutting'=>false,'approved_for_execution'=>false];
    }

    /** Reconcile the optional technical projection with the immutable row. */
    public static function validate(array $row):void
    {
        if(!array_key_exists('cutting_basis',$row))return;
        $b=$row['cutting_basis'];
        $keys=['contract','status','building_id','element_id','element_revision','source_reference','recipe_sha256',
            'element_count','width_mm','height_mm','net_perimeter_mm','measurement_verified_for_cutting','approved_for_execution'];
        if(!is_array($b)||count($b)!==count($keys)||array_diff($keys,array_keys($b))!==[]
            ||!self::eligible($row)||($b['contract']??null)!==self::CONTRACT||($b['status']??null)!=='technical_review_required'
            ||($b['measurement_verified_for_cutting']??null)!==false||($b['approved_for_execution']??null)!==false
            ||!is_string($b['source_reference'])||preg_match(self::DOC_REF,$b['source_reference'])!==1
            ||$b['recipe_sha256']!==$row['recipe']['source_hash'])
            throw new DomainException('Ongeldige vastgelegde zaagvoorbereidingsgrondslag.');
        foreach(['building_id','element_id','element_revision'] as $field)
            if(!is_string($b[$field])||self::id($b[$field])!==$b[$field])throw new DomainException('Zaagvoorbereidingsbron mist identiteit.');
        foreach(['element_count'=>250,'width_mm'=>100000,'height_mm'=>100000] as $field=>$maximum)
            if(!is_int($b[$field])||$b[$field]<1||$b[$field]>$maximum)throw new DomainException('Ongeldige vastgelegde zaagmaat.');
        $net=2*($b['width_mm']+$b['height_mm'])*$b['element_count'];
        if($b['net_perimeter_mm']!==$net||bccomp(bcdiv((string)$net,'1000',4),$row['recipe']['base_quantity'],4)!==0)
            throw new DomainException('Vastgelegde zaaggrondslag sluit niet aan op de netto recepthoeveelheid.');
    }

    private static function eligible(array $row):bool
    {
        $r=$row['recipe']??null;$price=$row['price_source']??null;
        return ($row['included']??null)===true&&($row['rule_type']??null)==='normal'
            &&($row['primary_cost_type']??null)==='material'&&($row['cost_types']??null)===['material']
            &&in_array($row['unit']??null,['m','m1','m¹'],true)
            &&is_array($r)&&($r['formula_matches']??null)===true&&($r['basis']??null)==='perimeter_m'
            &&($r['factor']??null)==='1.0000'&&array_key_exists('manual_quantity',$r)&&$r['manual_quantity']===null
            &&is_string($r['base_quantity']??null)&&preg_match('/^[0-9]{1,18}\.[0-9]{4}$/D',$r['base_quantity'])===1
            &&is_string($r['source_hash']??null)&&preg_match('/^[a-f0-9]{64}$/D',$r['source_hash'])===1
            &&is_array($price)&&($price['type']??null)==='article'&&self::id($price['supplier_article_id']??null)!==null
            &&self::id($price['price_id']??null)!==null;
    }

    private static function id(mixed $value):?string
    {
        return (is_string($value)||is_int($value))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$value)===1?(string)$value:null;
    }

    private static function mm(mixed $value):?int
    {
        if(!is_string($value)||preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,8})?$/D',$value)!==1)return null;
        $mm=bcmul($value,'1000',8);
        if(bccomp($mm,bcadd($mm,'0',0),8)!==0||bccomp($mm,'1',8)<0||bccomp($mm,'100000',8)>0)return null;
        return (int)$mm;
    }
}
