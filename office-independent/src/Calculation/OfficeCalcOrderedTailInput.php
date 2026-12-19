<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/** Convert worksheet fields to the existing ordered tail calculation contract.
 * No price or cost basis is accepted from the browser. */
final class OfficeCalcOrderedTailInput
{
    private static function hundredths(mixed $raw, int $maxWholeDigits): int
    {
        if(!is_string($raw))throw new DomainException('Vul een geldig bedrag of percentage in.');
        $value=str_replace(',','.',trim($raw));
        if(!preg_match('/^-?(?:0|[1-9][0-9]{0,'.($maxWholeDigits-1).'})(?:\.[0-9]{1,2})?$/D',$value))
            throw new DomainException('Gebruik maximaal twee decimalen, zonder duizendtalscheiding.');
        return (int)bcmul($value,'100',0);
    }

    /** Display exact stored basis points / cents in the same Dutch editor. */
    public static function formRows(array $rules):array
    {
        $rows=[];
        foreach($rules as $rule){
            if(!is_array($rule))throw new DomainException('Ongeldig opgeslagen staartblad.');
            $row=$rule;
            foreach(['basis_points'=>'percentage','amount_cents'=>'amount'] as $source=>$target){
                if(array_key_exists($source,$rule)){
                    if(!is_int($rule[$source]))throw new DomainException('Ongeldig opgeslagen bedrag.');
                    $row[$target]=str_replace('.',',',bcdiv((string)$rule[$source],'100',2));
                    unset($row[$source]);
                }
            }
            $rows[]=$row;
        }
        // Reject malformed or non-roundtrippable data before rendering.
        if(self::rules($rows)!==$rules)throw new DomainException('Ongeldig opgeslagen staartblad.');
        return $rows;
    }

    public static function rules(array $rows): array
    {
        if(!array_is_list($rows)||count($rows)>50)throw new DomainException('Maximaal 50 staartregels per voorvertoning.');
        $rules=[];
        foreach($rows as $row){
            if(!is_array($row))throw new DomainException('Ongeldige staartregel.');
            $id=$row['id']??null;$type=$row['type']??null;$label=$row['label']??null;
            if(!is_string($id)||!preg_match('/^s[1-9][0-9]{0,5}$/D',$id)||!is_string($type)
                ||!in_array($type,['percentage','fixed','subtotal','note'],true)||!is_string($label)
                ||trim($label)===''||strlen($label)>400)throw new DomainException('Vul de omschrijving en het type van iedere staartregel in.');
            $rule=['id'=>$id,'type'=>$type,'label'=>trim($label)];
            if($type==='percentage'){
                $basis=$row['basis']??null;
                if(!is_string($basis)||!in_array($basis,['direct','running','components','subtotal'],true))
                    throw new DomainException('Kies een geldige grondslag.');
                $rule['basis']=$basis;
                $rule['basis_points']=self::hundredths($row['percentage']??null,3);
                if($basis==='components')$rule['components']=$row['components']??[];
                if($basis==='subtotal')$rule['subtotal_id']=$row['subtotal_id']??'';
            }elseif($type==='fixed'){
                $rule['amount_cents']=self::hundredths($row['amount']??null,10);
            }
            $rules[]=$rule;
        }
        return $rules;
    }
}
