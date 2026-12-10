<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/** Review candidates only. Numerical validation and financial projection stay in the existing kernel. */
final class OfficeCalcAiProposal
{
    /** Only scalar edits supported by the native save path without losing source evidence. */
    public static function allowedLineFields(array $line): array
    {
        $details=json_decode((string)($line['source_details']??''),true);
        if (str_starts_with((string)($line['line_id']??''),'rcp-')
            || (is_array($details)&&array_key_exists('_office_recipe_v1',$details))
            || !in_array($line['price_source_type']??'manual',['manual','article'],true)) return [];
        $fields=['quantity'];
        if ($line['cost_type']==='labor' && $line['labor_driver']!==null && $line['labor_hourly_rate']!==null) $fields[]='labor_norm';
        elseif ($line['price_source_type']==='manual' && $line['labor_driver']===null) $fields[]='unit_price';
        return $fields;
    }

    public static function number(mixed $value, bool $positive=false): string
    {
        if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,4})?$/D',$value)
            || ($positive && bccomp($value,'0',4)<=0)) throw new DomainException('Vul een geldige decimale voorstelwaarde in.');
        return bcadd($value,'0',4);
    }

    private static function sources(mixed $refs, array $context): array
    {
        if (!is_array($refs) || !array_is_list($refs) || count($refs)>20 || count($refs)!==count(array_unique($refs,SORT_REGULAR)))
            throw new DomainException('Ongeldige voorstelbronnen.');
        foreach ($refs as $ref) if (!is_string($ref) || !in_array($ref,$context['source_refs'],true))
            throw new DomainException('Het voorstel verwijst naar een bron buiten de geselecteerde context.');
        return $refs;
    }

    public static function validate(array $input, array $context): array
    {
        $kind=$input['kind']??null;
        $reason=$input['reason']??null;
        if (!in_array($kind,['line','recipe'],true) || !is_string($reason) || trim($reason)==='' || mb_strlen($reason)>2000)
            throw new DomainException('Ongeldig calculatievoorstel.');
        $refs=self::sources($input['source_refs']??null,$context);
        if ($kind==='line') {
            $id=$input['line_id']??null;$field=$input['field']??null;
            if (!is_string($id) || !isset($context['lines'][$id]) || !in_array($field,['quantity','labor_norm','unit_price'],true))
                throw new DomainException('De voorgestelde regel of eigenschap valt buiten de selectie.');
            $line=$context['lines'][$id];
            if (!in_array($field,self::allowedLineFields($line),true))
                throw new DomainException('Bewerk deze receptregel, norm of prijs via de bestaande bronbediening.');
            if (!array_key_exists('proposed_value',$input)) throw new DomainException('Voorstelwaarde ontbreekt.');
            $value=$input['proposed_value']===null?null:self::number($input['proposed_value'],$field==='quantity');
            if ($field==='quantity' && $value!==null && bccomp($value,'1000000',4)>=0) throw new DomainException('Hoeveelheid buiten bereik.');
            if ($value!==null && $refs===[]) throw new DomainException('Een numeriek AI-voorstel vereist een geselecteerde bron.');
            $column=['quantity'=>'net_quantity_decimal','labor_norm'=>'labor_norm','unit_price'=>'unit_cost_decimal'][$field];
            return ['kind'=>'line','line_id'=>$id,'field'=>$field,'original_value'=>(string)$line[$column],
                'proposed_value'=>$value,'reason'=>trim($reason),'source_refs'=>$refs];
        }
        if (!is_array($context['element']??null)) throw new DomainException('Selecteer eerst één actueel bouwdeel voor een receptvoorstel.');
        $name=$input['name']??null;$lines=$input['lines']??null;
        if (!is_string($name) || trim($name)==='' || mb_strlen($name)>160 || !is_array($lines) || !array_is_list($lines) || count($lines)<1 || count($lines)>20)
            throw new DomainException('Ongeldig receptvoorstel.');
        $checked=[];$keys=[];
        foreach ($lines as $line) {
            if (!is_array($line)) throw new DomainException('Ongeldige receptregel.');
            $key=$line['key']??null;$description=$line['description']??null;$unit=$line['unit']??null;
            $type=$line['cost_type']??null;$basis=$line['basis']??null;$parent=$line['parent_line_key']??null;
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$key) || isset($keys[$key])
                || !is_string($description) || trim($description)==='' || mb_strlen($description)>500
                || !is_string($unit) || trim($unit)==='' || mb_strlen($unit)>32
                || !in_array($type,['labor','material','equipment','subcontract','other'],true)
                || !in_array($basis,['source','item','area_m2','perimeter_m','line'],true)
                || (($basis==='line')!==($parent!==null)) || ($parent!==null && (!is_string($parent)||!preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$parent)))
                || ($type==='labor' && $unit!=='uur')) throw new DomainException('Controleer receptregel, meetbasis en bronregel.');
            if (in_array($basis,['area_m2','perimeter_m'],true) && ($context['selection']['width_m']==='' || $context['selection']['height_m']===''))
                throw new DomainException('Dit voorstel gebruikt maatvoering die niet is opgegeven.');
            foreach (['factor','unit_cost'] as $field) if (!array_key_exists($field,$line)) throw new DomainException('Onbekende norm of prijs moet expliciet null zijn.');
            $factor=$line['factor']===null?null:self::number($line['factor']);
            $price=$line['unit_cost']===null?null:self::number($line['unit_cost']);
            if (($factor!==null||$price!==null) && $refs===[]) throw new DomainException('Een numerieke receptaanname vereist een geselecteerde bron.');
            $norm=$line['norm_source']??null;
            if ($norm!==null && (!is_string($norm)||mb_strlen($norm)>255)) throw new DomainException('Ongeldige normbron.');
            $keys[$key]=true;
            $checked[]=['key'=>$key,'description'=>trim($description),'cost_type'=>$type,'unit'=>trim($unit),
                'basis'=>$basis,'parent_line_key'=>$parent,'factor'=>$factor,'unit_cost'=>$price,'norm_source'=>$norm];
        }
        // Validate graph/units with zero solely as a temporary validation value.
        // The stored candidate keeps unknowns null; application never substitutes zero.
        require_once __DIR__.'/OfficeCalcBuildingRecipe.php';
        $probe=$checked;
        foreach ($probe as &$line) { $line['factor']??='0';$line['unit_cost']??='0';$line['norm_source']??=''; }
        unset($line);
        OfficeCalcBuildingRecipe::calculate(['recipe_instance_id'=>'validation','recipe_name'=>$name,
            'width_m'=>$context['selection']['width_m'],'height_m'=>$context['selection']['height_m'],'lines'=>$probe],$context['element']);
        return ['kind'=>'recipe','name'=>trim($name),'lines'=>$checked,'reason'=>trim($reason),'source_refs'=>$refs];
    }
}
