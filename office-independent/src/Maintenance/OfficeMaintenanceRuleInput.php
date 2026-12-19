<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

require_once __DIR__.'/OfficeMaintenanceAdvice.php';
require_once __DIR__.'/OfficeMaintenanceActions.php';

/** One explicit, source-bound input contract for creating and revising maintenance rules. */
final class OfficeMaintenanceRuleInput
{
    public static function encode(array $fields):array
    {
        $read=static function(string $key,int $max,bool $optional=false)use($fields):string{
            $value=$fields[$key]??null;
            if(!is_string($value)||preg_match('//u',$value)!==1||strlen($value)>$max||(!$optional&&trim($value)==='')||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value))throw new \InvalidArgumentException('Ongeldig of ontbrekend kennisveld: '.$key.'.');
            return trim($value);
        };
        $title=$read('title',255);$reference=$read('source',1000);
        $cycle=$read('cycle_years',3);$price=$read('unit_cost_euros',14,true);$priceYear=$read('price_year',4,true);
        $fallback=$read('building_year_fallback',1);
        $priceKind=array_key_exists('price_kind',$fields)?$read('price_kind',20,true):'';
        if (($priceKind!=='' && ($price==='' || !array_key_exists($priceKind,OfficeMaintenanceAdvice::PRICE_KINDS)))
            || (array_key_exists('price_kind',$fields) && $price!=='' && $priceKind==='')) {
            throw new \InvalidArgumentException('Kies de herkomstsoort bij een bronprijs.');
        }
        if(!preg_match('/^(0|[1-9][0-9]{0,2})$/D',$cycle)||!in_array($fallback,['0','1'],true)
            ||($price==='')!==($priceYear==='')||($priceYear!==''&&!preg_match('/^[0-9]{4}$/D',$priceYear)))throw new \InvalidArgumentException('Ongeldige cyclus, terugval of bronprijs.');
        $defect=$read('defect_code',100,true);
        $rule=['schema'=>'mjop_advice_v1','classification'=>$read('classification',100),'material'=>$read('material',180),
            'description'=>$read('description',2000),'unit'=>$read('unit',30),'kind'=>$read('kind',30),
            'defect_code'=>$defect===''?null:$defect,'cycle_years'=>(int)$cycle,'cycle_basis'=>$read('cycle_basis',20),
            'building_year_fallback'=>$fallback==='1','unit_cost_cents'=>$price===''?null:OfficeMaintenanceActions::hundredths($price),
            'price_year'=>$priceYear===''?null:(int)$priceYear];
        if($priceKind!=='')$rule['price_kind']=$priceKind;
        $content=json_encode($rule,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        OfficeMaintenanceAdvice::rule(['content'=>$content]);
        return ['title'=>$title,'source'=>$reference,'content'=>$content];
    }

    /** Do not silently drop fields of a future or unknown schema when editing. */
    public static function fromRevision(array $row):?array
    {
        if(!in_array($row['domain_code']??null,['inspection','construction'],true))return null;
        try {$rule=OfficeMaintenanceAdvice::rule($row);}
        catch(\DomainException $e){return null;}
        if($rule===null||array_diff(array_keys($rule),['schema','classification','material','description','unit','kind','defect_code','cycle_years','cycle_basis','building_year_fallback','unit_cost_cents','price_year','price_kind']))return null;
        $price=$rule['unit_cost_cents'];
        return ['title'=>(string)$row['title'],'source'=>(string)$row['source_reference'],'classification'=>$rule['classification'],
            'material'=>$rule['material'],'description'=>$rule['description'],'unit'=>$rule['unit'],'kind'=>$rule['kind'],
            'defect_code'=>$rule['defect_code']??'','cycle_years'=>(string)$rule['cycle_years'],'cycle_basis'=>$rule['cycle_basis'],
            'building_year_fallback'=>$rule['building_year_fallback']?'1':'0',
            'unit_cost_euros'=>$price===null?'':intdiv($price,100).','.str_pad((string)($price%100),2,'0',STR_PAD_LEFT),
            'price_year'=>$rule['price_year']===null?'':(string)$rule['price_year'],'price_kind'=>$rule['price_kind']??''];
    }
}
