<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
require_once __DIR__.'/OfficeCalcWindowMaterialTakeoff.php';

/** Quantity allocation inside the existing recipe kernel; never a financial engine or dwelling store. */
final class OfficeCalcDwellingApplication
{
    public static function prepare(array $snapshot, array $source, array $input): array
    {
        if (($snapshot['schema']??null)!==1 || ($snapshot['mode']??null)!=='selection'
            || !is_int($snapshot['building_id']??null) || $snapshot['building_id']!==(int)($source['building_id']??0)
            || !is_int($snapshot['housing_type_id']??null) || $snapshot['housing_type_id']<1 || $snapshot['housing_type_id']!==(int)($source['housing_type_id']??0)
            || ($snapshot['element_id']??null)!==(int)($source['id']??0) || ($snapshot['element_revision']??null)!==(int)($source['revision']??0)
            || !is_string($snapshot['source_hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$snapshot['source_hash']))
            throw new DomainException('Woningtoepassing heeft geen gecontroleerde native bronidentiteit.');
        if (trim((string)($input['recipe_quantity']??''))!=='') throw new DomainException('Gebruik bij woningselectie de aantallen per woning; wis de losse recepthoeveelheid.');
        $base=OfficeCalcBuildingRecipe::number($snapshot['quantity_per_dwelling']??null,'hoeveelheid per woning');
        $objects=$snapshot['objects']??null;
        if (!is_array($objects)||count($objects)>500) throw new DomainException('Ongeldige woningselectie.');
        $lineKeys=[];
        foreach (($input['lines']??[]) as $line) if (is_array($line)&&is_string($line['key']??null)) $lineKeys[$line['key']]=true;
        $quantity='0.0000'; $bases=[]; $normalized=[];
        $unit=mb_strtolower(trim((string)($source['unit']??'')));
        $width=trim((string)($input['width_m']??'')); $height=trim((string)($input['height_m']??''));
        foreach ($objects as $key=>$object) {
            if (!is_array($object)||!is_int($object['dwelling_id']??null)||$object['dwelling_id']<1
                || (string)$object['dwelling_id']!==(string)$key || !is_string($object['dwelling_revision']??null)
                || !preg_match('/^[a-f0-9]{64}$/D',$object['dwelling_revision'])) throw new DomainException('Ongeldige woningidentiteit in het recept.');
            $id=$object['dwelling_id'];
            $override=$object['quantity']??null;
            $override=$override===null||$override===''?null:OfficeCalcBuildingRecipe::number($override,'afwijkend woningaantal');
            $q=$override??$base; $quantity=bcadd($quantity,$q,4);
            $basis=['source'=>$q];
            if (in_array($unit,['st','stuk','stuks','pcs'],true)) $basis['item']=$q;
            if ($width!==''||$height!=='') {
                if (!isset($basis['item'])||bccomp($q,bcadd($q,'0',0),4)!==0) throw new DomainException('Maatvoering vereist per woning een geheel aantal bouwdelen.');
                $geometry=OfficeCalcWindowMaterialTakeoff::preview(['code'=>'woning','discipline'=>'kozijnen',
                    'width_m'=>OfficeCalcBuildingRecipe::number($width,'breedte',true),'height_m'=>OfficeCalcBuildingRecipe::number($height,'hoogte',true)],
                    [['housing_type_id'=>$snapshot['housing_type_id'],'homes'=>1,'items_per_home'=>(int)$q]],[])['geometry'];
                $basis['perimeter_m']=$geometry['perimeter_total_m'];
                // Preserve the same eight-decimal area as the native type kernel
                // until the complete selected scope is known.
                $basis['area_m2']=bcmul($geometry['area_per_item_m2'],$q,8);
            }
            $lineQuantities=$object['line_quantities']??[];
            if (!is_array($lineQuantities)) throw new DomainException('Ongeldige woningregelafwijkingen.');
            $checked=[];
            foreach ($lineQuantities as $line=>$value) {
                if (!isset($lineKeys[$line])) throw new DomainException('Een woningafwijking verwijst naar een ontbrekende receptregel.');
                if ($value!==null&&$value!=='') $checked[$line]=OfficeCalcBuildingRecipe::number($value,'netto woningregelhoeveelheid');
            }
            $object['quantity']=$override; $object['line_quantities']=$checked;
            $normalized[$id]=$object; $bases[$id]=$basis;
        }
        if (bccomp($quantity,'1000000',4)>=0) throw new DomainException('Woninghoeveelheid buiten bereik.');
        foreach (['perimeter_m','area_m2'] as $basisKey) {
            $values=[]; $total='0.00000000';
            foreach ($bases as $id=>$row) if (isset($row[$basisKey])) {
                $values[$id]=$row[$basisKey]; $total=bcadd($total,$row[$basisKey],8);
            }
            if ($values!==[]) {
                $allocation=['line_bases'=>[$basisKey=>$values],'line_required'=>[]];
                self::allocateRequired($allocation,$basisKey,bcadd($total,'0',4));
                foreach($allocation['line_required'][$basisKey] as $id=>$value) $bases[$id][$basisKey]=$value;
            }
        }
        $snapshot['quantity_per_dwelling']=$base; $snapshot['objects']=$normalized;
        return ['snapshot'=>$snapshot,'quantity'=>$quantity,'basis'=>$bases,'line_bases'=>[],'line_required'=>[]];
    }

    /** Only net quantities are summed here; the recipe kernel applies loss and purchase rounding once. */
    public static function lineBase(array &$application, string $key, string $basis, ?string $parent, string $factor): string
    {
        $values=[]; $total='0.00000000';
        foreach ($application['snapshot']['objects'] as $id=>$object) {
            $source=$basis==='line'?($application['line_required'][$parent][$id]??null):($application['basis'][$id][$basis]??null);
            if ($source===null) throw new DomainException('Woningbasis of afhankelijke bronregel ontbreekt.');
            $value=$object['line_quantities'][$key]??bcmul($source,$factor,8);
            $values[$id]=$value; $total=bcadd($total,$value,8);
        }
        $application['line_bases'][$key]=$values;
        return bcadd($total,'0',4);
    }

    /** Deterministic four-decimal allocation makes dependent lines add up to the exact shared loss total. */
    public static function allocateRequired(array &$application, string $key, string $required): void
    {
        $bases=$application['line_bases'][$key]; $sum='0.00000000';
        foreach ($bases as $base) $sum=bcadd($sum,$base,8);
        if (bccomp($sum,'0',8)===0) {
            if (bccomp($required,'0',4)!==0) throw new DomainException('Woningverdeling zonder hoeveelheden kan geen verbruik bevatten.');
            $application['line_required'][$key]=array_fill_keys(array_keys($bases),'0.0000'); return;
        }
        $values=[]; $remainders=[]; $allocated='0.0000';
        foreach ($bases as $id=>$base) {
            $exact=bcdiv(bcmul($required,$base,16),$sum,12);
            $values[$id]=bcadd($exact,'0',4); $remainders[$id]=bcsub($exact,$values[$id],12);
            $allocated=bcadd($allocated,$values[$id],4);
        }
        $ids=array_keys($values);
        usort($ids,static fn(int $a,int $b):int=>bccomp($remainders[$b],$remainders[$a],12)?:$a<=>$b);
        $left=(int)bcmul(bcsub($required,$allocated,4),'10000',0);
        if ($left<0||$left>count($ids)) throw new DomainException('Woningverdeling kan niet exact worden afgerond.');
        for($i=0;$i<$left;$i++) $values[$ids[$i]]=bcadd($values[$ids[$i]],'0.0001',4);
        $application['line_required'][$key]=$values;
    }
}
