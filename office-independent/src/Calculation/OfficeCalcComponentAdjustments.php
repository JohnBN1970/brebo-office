<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
require_once __DIR__.'/OfficeCalcLaborNorm.php';

/** Exact component-only corrections on a manual normal activity row. */
final class OfficeCalcComponentAdjustments
{
    public const KEY='_office_component_adjustment_v1';
    public const COLUMNS=['labor'=>'labour_unit_cost','material'=>'material_unit_cost','equipment'=>'equipment_unit_cost','subcontract'=>'subcontracting_unit_cost','other'=>'other_unit_cost'];

    public static function enabled():bool
    {
        // Independent rollout gate: procurement must use the physical gross
        // source before this mode can be enabled on Office-test.
        foreach(['OFFICE_CALC_COMPONENT_ADJUSTMENTS_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_MATERIALS_ENABLED'] as $flag)
            if(getenv($flag)!=='enabled')return false;
        return true;
    }

    private static function number(mixed $value,int $digits=8,int $scale=4):string
    {
        if(!is_string($value)||!preg_match('/^[0-9]{1,'.$digits.'}(?:\.[0-9]{1,'.$scale.'})?$/D',$value))
            throw new DomainException('Ongeldige componentcorrectie.');
        return bcadd($value,'0',$scale);
    }

    private static function exact(string $value,int $digits=8):string
    {
        $rounded=bcadd($value,'0',4);
        if(!preg_match('/^[0-9]{1,'.$digits.'}\.[0-9]{4}$/D',$rounded)||bccomp($rounded,$value,12)!==0)
            throw new DomainException('Componentcorrectie past niet exact binnen vier decimalen; niets gewijzigd.');
        return $rounded;
    }

    /** Inputs are unadjusted prices and optional authoritative base norm/hours. */
    public static function apply(string $quantity,array $components,?array $labor,string $loss,string $extra):array
    {
        $quantity=self::number($quantity,6);
        if(bccomp($quantity,'0',4)<=0||array_keys($components)!==array_keys(self::COLUMNS))
            throw new DomainException('Alle vijf kosten en een positieve nettohoeveelheid zijn vereist.');
        foreach($components as &$v)$v=self::number($v);
        unset($v);
        $loss=self::number($loss===''?'0':$loss,3,2);
        $extra=self::number($extra===''?'0':$extra,6);
        if(bccomp($loss,'100',2)>0)throw new DomainException('Materiaalverlies boven 100 procent.');
        if(bccomp($loss,'0',2)===0&&bccomp($extra,'0',4)===0)
            return ['components'=>$components,'labor'=>$labor,'metadata'=>null];
        $baseMaterial=$components['material'];
        $gross=$quantity;
        if(bccomp($loss,'0',2)>0){
            if(bccomp($baseMaterial,'0',4)<=0)throw new DomainException('Vul de netto materiaalprijs per eenheid in.');
            $factor=bcadd('1',bcdiv($loss,'100',4),4);
            $gross=self::exact(bcmul($quantity,$factor,8),6);
            $components['material']=self::exact(bcmul($baseMaterial,$factor,8));
            if(bccomp(bcmul($gross,$baseMaterial,8),bcmul($quantity,$components['material'],8),8)!==0)
                throw new DomainException('Materiaalcorrectie sluit niet exact aan.');
        }
        $baseLabor=null;
        if($labor!==null){
            $driver=$labor['driver']??null;
            $input=$labor['input']??null;
            if(!in_array($driver,['norm','hours'],true))throw new DomainException('Basisnorm of basisuren ontbreken.');
            $input=self::number($input);
            $rate=self::number($labor['hourly_rate']??null);
            $base=OfficeCalcLaborNorm::calculate($quantity,$driver,$input,$rate);
            if(bccomp(bcmul($base['norm'],$quantity,8),$base['hours'],8)!==0)
                throw new DomainException('Basisnorm en uren zijn niet exact onderling herleidbaar.');
            $baseLabor=['driver'=>$driver,'input'=>$input,'norm'=>$base['norm'],'hours'=>$base['hours'],'hourly_rate'=>$rate];
            $hours=self::exact(bcadd($base['hours'],$extra,4));
            $nextDriver=bccomp($extra,'0',4)>0?'hours':$driver;
            $nextInput=$nextDriver==='hours'?$hours:$input;
            $next=OfficeCalcLaborNorm::calculate($quantity,$nextDriver,$nextInput,$rate);
            $expected=bcmul($hours,$rate,8);
            if(bccomp(bcmul($next['norm'],$quantity,8),$hours,8)!==0
                ||bccomp(bcmul($next['labor_unit_cost'],$quantity,8),$expected,8)!==0)
                throw new DomainException('Extra uren en arbeidsprijs passen niet exact binnen de bestaande normprecisie.');
            $components['labor']=self::number($next['labor_unit_cost']);
            $next['input']=$nextInput;$next['rate_code']=(string)($labor['rate_code']??'');
            $labor=$next;
        }elseif(bccomp($extra,'0',4)>0){
            throw new DomainException('Extra uren vereisen een basisnorm of basisuren en een uurtarief.');
        }
        return ['components'=>$components,'labor'=>$labor,'metadata'=>[
            'net_quantity'=>$quantity,'material_loss_percent'=>$loss,'material_base_unit_cost'=>$baseMaterial,
            'material_gross_quantity'=>$gross,'extra_labor_hours'=>$extra,'base_labor'=>$baseLabor,
        ]];
    }

    /** Recalculate stored evidence against canonical columns, not display values. */
    public static function read(array $row):?array
    {
        $details=json_decode((string)($row['source_details']??''),true);
        if(!is_array($details)||!array_key_exists(self::KEY,$details))return null;
        $m=$details[self::KEY];
        if(!is_array($m)||($row['price_source_type']??'manual')!=='manual'
            ||trim((string)($row['unit']??''))===''
            ||($row['calc_material_loss_percent']??null)!==null||($row['calc_extra_labor_hours']??null)!==null
            ||($details['_office_rule_v1']['type']??'normal')!=='normal'
            ||($details['_office_rule_v1']['actual_quantity']??null)!==null
            ||array_diff(array_keys($details),[self::KEY,'_office_rule_v1','_office_external_source_v1'])!==[])
            throw new DomainException('Ongeldige vastgelegde componentcorrectie.');
        if(array_key_exists('_office_external_source_v1',$details)){
            $source=$details['_office_external_source_v1'];
            if(!is_array($source)||!is_string($source['source_sha256']??null)
                ||!preg_match('/^[a-f0-9]{64}$/D',$source['source_sha256'])
                ||!is_int($source['source_version_id']??null)||$source['source_version_id']<1
                ||!is_int($source['source_ordinal']??null)||$source['source_ordinal']<1
                ||!is_string($source['source_code']??null)||!is_string($source['memo']??null))
                throw new DomainException('Ongeldige oorspronkelijke .calc-herkomst bij componentcorrectie.');
        }
        $components=[];
        foreach(self::COLUMNS as $kind=>$column)$components[$kind]=self::number((string)($row[$column]??''));
        $base=$components;
        $base['material']=self::number($m['material_base_unit_cost']??null);
        $labor=null;
        if(($m['base_labor']??null)!==null){
            $b=$m['base_labor'];
            if(!is_array($b))throw new DomainException('Ongeldige vastgelegde arbeidsbasis.');
            $labor=['driver'=>$b['driver']??null,'input'=>$b['input']??null,'hourly_rate'=>$b['hourly_rate']??null,
                'rate_code'=>(string)($row['calc_labor_rate_code']??'')];
        }elseif(($row['calc_labor_driver']??null)!==null){
            throw new DomainException('Arbeidsbasis van componentcorrectie ontbreekt.');
        }
        $result=self::apply((string)($row['quantity']??''),$base,$labor,
            self::number($m['material_loss_percent']??null,3,2),self::number($m['extra_labor_hours']??null,6));
        if($result['metadata']!==$m||$result['components']!==$components
            ||bccomp((string)($row['calc_net_quantity']??$row['quantity']),$m['net_quantity'],4)!==0)
            throw new DomainException('Componentcorrectie wijkt af van de canonieke kosten.');
        if($result['labor']!==null){
            foreach(['norm','hours','hourly_rate'] as $field)
                if(!isset($row['calc_labor_'.$field])||bccomp((string)$row['calc_labor_'.$field],$result['labor'][$field],4)!==0)
                    throw new DomainException('Componentcorrectie wijkt af van de opgeslagen uren of het tarief.');
            if(($row['calc_labor_driver']??null)!==$result['labor']['driver'])
                throw new DomainException('Ongeldige opgeslagen arbeidsberekeningsrichting.');
        }
        return $m;
    }
}
