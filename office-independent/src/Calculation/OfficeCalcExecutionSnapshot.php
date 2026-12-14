<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

require_once __DIR__.'/OfficeCalcLineRules.php';
require_once __DIR__.'/OfficeCalcProjectLaborTotal.php';
require_once __DIR__.'/OfficeCalcBuildingRecipe.php';
require_once __DIR__.'/OfficeCalcAcceptedCuttingBasis.php';

/** Immutable execution evidence beside, never in place of, the financial cost lines. */
final class OfficeCalcExecutionSnapshot
{
    private const COSTS = ['labor'=>'labour_unit_cost','material'=>'material_unit_cost','equipment'=>'equipment_unit_cost',
        'subcontract'=>'subcontracting_unit_cost','other'=>'other_unit_cost'];
    private const PREFIXES = ['L'=>'labor','M'=>'material','E'=>'equipment','S'=>'subcontract','O'=>'other'];

    public static function build(array $canonicalRows,string $sourceHash): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D',$sourceHash)) throw new DomainException('Uitvoeringsbron mist een geldige calculatiehash.');
        $rows=[];$seen=[];$links=[];$laborLines=[];$recipes=[];
        foreach ($canonicalRows as $raw) {
            if (!is_array($raw)) throw new DomainException('Ongeldige uitvoeringsbronregel.');
            $id=self::id($raw['id']??null);
            if ($id===null || isset($seen[$id])) throw new DomainException('Ontbrekende of dubbele uitvoeringsbronregel.');
            $seen[$id]=true;$projection=OfficeCalcLineRules::project($raw);
            $contract=self::decimal($raw['quantity']??null);$effective=self::decimal($projection['effective_quantity']);
            if ($contract===null || $effective===null) throw new DomainException('Uitvoeringshoeveelheid ontbreekt.');
            $code=(string)($raw['code']??'');$prefix=substr($code,0,1);
            $primary=strlen($code)>2 && $code[1]===':'?(self::PREFIXES[$prefix]??null):null;
            $types=[];
            // A known material/labor row remains physical evidence at a zero price.
            foreach (self::COSTS as $type=>$column) if ($type===$primary||bccomp((string)($raw[$column]??'0'),'0',4)>0) $types[]=$type;
            $unit=self::text($raw['unit']??null,32);$details=self::details($raw['source_details']??null);
            $recipe=self::recipe($raw,$details,$contract,$effective,$projection['actual_quantity'],$recipes);
            $physical=$unit===null?null:$effective;$physicalUnit=$unit;$physicalReason=$unit===null?'unit_missing':null;
            if ($recipe!==null && $recipe['price_basis']==='package' && $unit==='verpakking'
                && $recipe['unit']!==null && $recipe['package_size']!==null && bccomp($recipe['package_size'],'0',4)>0) {
                $physical=self::exactFour(bcmul($effective,$recipe['package_size'],8));$physicalUnit=$recipe['unit'];
                if ($physical===null) $physicalReason='package_quantity_precision';
            }
            $componentAdjustment=OfficeCalcComponentAdjustments::read($raw);
            if($componentAdjustment!==null){
                $physical=$componentAdjustment['material_gross_quantity'];
                $physicalReason=null;
            }
            $hours=self::decimal($raw['calc_labor_hours']??null);
            $laborApplicable=OfficeCalcProjectLaborTotal::isApplicable([
                'cost_type'=>$primary,'cost_components'=>$projection['unit_costs'],'component_adjustment'=>$componentAdjustment,
                'labor_hours'=>$raw['calc_labor_hours']??null,'labor_norm'=>$raw['calc_labor_norm']??null,
                'labor_hourly_rate'=>$raw['calc_labor_hourly_rate']??null,'labor_driver'=>$raw['calc_labor_driver']??null,
            ]);
            if($laborApplicable&&!in_array('labor',$types,true))array_unshift($types,'labor');
            $laborInput=['cost_type'=>$laborApplicable?'labor':'other','included'=>$projection['included'],
                'rule_type'=>$projection['rule_type'],'quantity_decimal'=>$contract,'effective_quantity'=>$effective,'labor_hours'=>$hours];
            $laborTotal=OfficeCalcProjectLaborTotal::summarize([$laborInput]);$laborLines[]=$laborInput;
            $row=[
                'source_row_id'=>$id,'public_line_id'=>$primary===null?null:substr($code,2),
                'description'=>(string)($raw['description']??''),'primary_cost_type'=>$primary,'cost_types'=>$types,
                'rule_type'=>$projection['rule_type'],'included'=>$projection['included'],
                'contract_quantity'=>$contract,'effective_quantity'=>$effective,'canonical_unit'=>$unit,
                'physical_quantity'=>$physical,'physical_quantity_reason'=>$physicalReason,'unit'=>$physicalUnit,'net_quantity'=>self::decimal($raw['calc_net_quantity']??null),
                'labor'=>['applicable'=>$laborApplicable,'norm'=>self::decimal($raw['calc_labor_norm']??null),
                    'hours_contract'=>$hours,'hours'=>$laborApplicable?($laborTotal['complete']?$laborTotal['hours']:null):null,
                    'hourly_rate'=>self::decimal($raw['calc_labor_hourly_rate']??null),
                    'driver'=>in_array($raw['calc_labor_driver']??null,['norm','hours'],true)?$raw['calc_labor_driver']:null,
                    'rate_code'=>self::text($raw['calc_labor_rate_code']??null,32),'norm_source'=>$recipe['norm_source']??null],
                'price_source'=>self::price($raw,$details),'recipe'=>$recipe,
            ];
            if($componentAdjustment!==null){
                $row['component_adjustment']=$componentAdjustment;
                $row['net_quantity']=$componentAdjustment['net_quantity'];
            }
            $metadata=$details[OfficeCalcBuildingRecipe::METADATA_KEY]??null;
            if(is_array($metadata)){
                $cuttingBasis=OfficeCalcAcceptedCuttingBasis::freeze($row,$metadata,$projection['actual_quantity']);
                if($cuttingBasis!==null)$row['cutting_basis']=$cuttingBasis;
            }
            $rows[]=$row;
            if (!$projection['included'] || bccomp($effective,'0',4)===0) continue;
            foreach ($projection['unit_costs'] as $type=>$cost) if (bccomp($cost,'0',4)!==0) $links[$id.'-'.$type]=$id;
        }
        return ['schema'=>1,'source_hash'=>$sourceHash,'rows'=>$rows,'financial_line_sources'=>$links,
            'labor_summary'=>OfficeCalcProjectLaborTotal::summarize($laborLines)];
    }

    /** Validate the immutable evidence and its exact financial references, without current-source reads. */
    public static function validate(array $snapshot,array $financialLines,string $sourceHash): array
    {
        if (($snapshot['schema']??null)!==1 || !preg_match('/^[a-f0-9]{64}$/D',$sourceHash)
            || !is_string($snapshot['source_hash']??null) || !hash_equals($sourceHash,$snapshot['source_hash'])
            || !is_array($snapshot['rows']??null) || !array_is_list($snapshot['rows'])
            || !is_array($snapshot['financial_line_sources']??null)) throw new DomainException('Ongeldige vastgelegde uitvoeringsbron.');
        $byId=[];$labor=[];
        foreach ($snapshot['rows'] as $row) {
            if (!is_array($row) || !is_string($row['source_row_id']??null) || self::id($row['source_row_id'])!==$row['source_row_id']
                || isset($byId[$row['source_row_id']]) || !is_bool($row['included']??null)
                || !is_string($row['description']??null) || !is_string($row['rule_type']??null)
                || !is_array($row['cost_types']??null) || !is_array($row['labor']??null) || !is_array($row['price_source']??null))
                throw new DomainException('Ongeldige vastgelegde uitvoeringsregel.');
            foreach (['contract_quantity','effective_quantity'] as $field)
                if (!is_string($row[$field]??null) || self::decimal($row[$field])!==$row[$field]) throw new DomainException('Uitvoeringshoeveelheid is niet exact vastgelegd.');
            foreach (['physical_quantity','net_quantity'] as $field)
                if (!array_key_exists($field,$row) || ($row[$field]!==null && (!is_string($row[$field]) || self::decimal($row[$field])!==$row[$field]))) throw new DomainException('Ongeldige fysieke hoeveelheid.');
            foreach (['canonical_unit','unit'] as $field)
                if (!array_key_exists($field,$row) || ($row[$field]!==null && self::text($row[$field],32)!==$row[$field])) throw new DomainException('Ongeldige vastgelegde eenheid.');
            if ($row['physical_quantity']!==null&&$row['unit']===null) throw new DomainException('Fysieke hoeveelheid mist een gecontroleerde eenheid.');
            if (!array_key_exists('physical_quantity_reason',$row)||($row['physical_quantity']===null
                ?$row['physical_quantity_reason']!==($row['unit']===null?'unit_missing':'package_quantity_precision'):$row['physical_quantity_reason']!==null))
                throw new DomainException('Onbekende fysieke hoeveelheid mist een verklaring.');
            foreach ($row['cost_types'] as $type) if (!array_key_exists($type,self::COSTS)) throw new DomainException('Onbekende uitvoeringskostensoort.');
            OfficeCalcAcceptedCuttingBasis::validate($row);
            if (!is_bool($row['labor']['applicable']??null)) throw new DomainException('Arbeidsgrondslag ontbreekt.');
            foreach (['norm','hours_contract','hours','hourly_rate'] as $field)
                if (!array_key_exists($field,$row['labor']) || ($row['labor'][$field]!==null
                    && (!is_string($row['labor'][$field]) || self::decimal($row['labor'][$field])!==$row['labor'][$field]))) throw new DomainException('Ongeldige vastgelegde arbeidsgrondslag.');
            // Accepted snapshots retain their historical applicability decision.
            // New builds use the stored labor evidence, but verification must not
            // silently recalculate an old immutable quotation under the new rule.
            $input=['cost_type'=>$row['labor']['applicable']?'labor':'other','included'=>$row['included'],'rule_type'=>$row['rule_type'],
                'quantity_decimal'=>$row['contract_quantity'],'effective_quantity'=>$row['effective_quantity'],
                'labor_hours'=>$row['labor']['applicable']?$row['labor']['hours_contract']:null];
            $expected=OfficeCalcProjectLaborTotal::summarize([$input]);
            if ($row['labor']['hours']!==($row['labor']['applicable']?($expected['complete']?$expected['hours']:null):null)) throw new DomainException('Vastgelegde arbeidsuren komen niet overeen.');
            $labor[]=$input;$byId[$row['source_row_id']]=$row;
        }
        if (($snapshot['labor_summary']??null)!==OfficeCalcProjectLaborTotal::summarize($labor)) throw new DomainException('Vastgelegd urentotaal komt niet overeen.');
        $expectedLinks=[];$adjustedCosts=[];
        foreach ($financialLines as $line) {
            $id=$line['line_id']??null;$type=$line['cost_type']??null;
            if (!is_string($id) || !is_string($type) || !array_key_exists($type,self::COSTS)
                || !preg_match('/^([1-9][0-9]{0,18})-'.preg_quote($type,'/').'$/D',$id,$match)
                || isset($expectedLinks[$id])) throw new DomainException('Ongeldige financiële uitvoeringskoppeling.');
            $source=$byId[$match[1]]??null;
            if ($source===null || !$source['included'] || bccomp($source['effective_quantity'],'0',4)===0
                || self::decimal($line['quantity_decimal']??null)!==$source['effective_quantity']
                || ($line['description']??null)!==$source['description']) throw new DomainException('Uitvoeringsbron verschilt van de vastgelegde kostenregel.');
            $expectedLinks[$id]=$match[1];
            if(array_key_exists('component_adjustment',$source))
                $adjustedCosts[$match[1]][$type]=(string)($line['unit_cost_decimal']??'');
        }
        // Optional evidence on newer snapshots: verify material gross quantity
        // and adjusted labor against exactly the bound financial components.
        require_once __DIR__.'/OfficeCalcComponentAdjustments.php';
        foreach($byId as $id=>$row){
            if(!array_key_exists('component_adjustment',$row))continue;
            $m=$row['component_adjustment'];
            if(!is_array($m)||$row['rule_type']!=='normal'||!$row['included']
                ||$row['price_source']['type']!=='manual'||$row['recipe']!==null
                ||$row['canonical_unit']!==$row['unit']||$row['contract_quantity']!==$row['effective_quantity']
                ||$row['physical_quantity']!==($m['material_gross_quantity']??null)||$row['net_quantity']!==($m['net_quantity']??null))
                throw new DomainException('Vastgelegde componentgrondslag wijkt af van de uitvoering.');
            $raw=['quantity'=>$row['contract_quantity'],'unit'=>$row['unit'],'price_source_type'=>'manual',
                'calc_net_quantity'=>$row['net_quantity'],'source_details'=>json_encode([OfficeCalcComponentAdjustments::KEY=>$m],JSON_THROW_ON_ERROR),
                'calc_labor_norm'=>$row['labor']['norm'],'calc_labor_hours'=>$row['labor']['hours_contract'],
                'calc_labor_hourly_rate'=>$row['labor']['hourly_rate'],'calc_labor_driver'=>$row['labor']['driver'],
                'calc_labor_rate_code'=>$row['labor']['rate_code']];
            foreach(self::COSTS as $type=>$column)$raw[$column]=$adjustedCosts[$id][$type]??'0';
            OfficeCalcComponentAdjustments::read($raw);
        }
        if ($snapshot['financial_line_sources']!==$expectedLinks) throw new DomainException('De uitvoeringsbron is niet exact aan de financiële regels gekoppeld.');
        return $snapshot;
    }

    public static function rowsById(array $snapshot): array
    {
        $rows=[];foreach ($snapshot['rows'] as $row) $rows[$row['source_row_id']]=$row;return $rows;
    }

    private static function details(mixed $raw): array
    {
        if (!is_string($raw)||$raw==='') return [];
        try { $value=json_decode($raw,true,64,JSON_THROW_ON_ERROR); } catch (\JsonException) { return []; }
        return is_array($value)?$value:[];
    }

    private static function price(array $row,array $details): array
    {
        $catalog=($details['contract']??null)==='office-material-price-v1';
        $article=$catalog?self::id($details['supplier_article_id']??null):null;
        $price=$catalog?self::id($details['price_id']??null):null;
        return ['type'=>self::text($row['price_source_type']??null,32),
            'supplier_article_id'=>$article,'price_id'=>$price,'import_id'=>$catalog?self::id($details['import_id']??null):null,
            'identity_key'=>$article===null?null:'sales:supplier-article:'.$article,
            'article_code'=>$catalog?self::text($details['article_code']??null,191):null,
            'supplier'=>self::text($row['source_supplier']??($details['supplier']??null),255),
            'unit'=>$catalog?self::text($details['unit']??null,32):null,
            'unit_price'=>self::decimal($row['source_unit_price']??($catalog?($details['net_price']??null):null)),
            'price_date'=>self::text($row['source_price_date']??null,32),'currency'=>$catalog?self::text($details['currency']??null,3):null,
            'reference'=>self::text($row['source_reference']??null,1000),'document_id'=>self::id($row['source_document_id']??null)];
    }

    /** Reuses the existing recipe kernel; stale formula evidence never replaces canonical quantities. */
    private static function recipe(array $raw,array $details,string $contract,string $effective,?string $actual,array &$cache): ?array
    {
        $metadata=$details[OfficeCalcBuildingRecipe::METADATA_KEY]??null;
        if (!is_array($metadata)||!is_string($metadata['instance_id']??null)) return null;
        $instance=$metadata['instance_id'];$prefix='rcp-'.$instance.'-';$public=substr((string)($raw['code']??''),2);
        if (!str_starts_with($public,$prefix)) return null;
        $key=substr($public,strlen($prefix));$inputLine=null;
        foreach ($metadata['input']['lines']??[] as $candidate) if (is_array($candidate)&&($candidate['key']??null)===$key) {$inputLine=$candidate;break;}
        if ($inputLine===null) return null;
        $formula=null;$hash=$metadata['snapshot_hash']??null;
        if (is_string($hash)&&preg_match('/^[a-f0-9]{64}$/D',$hash)) {
            $original=$metadata;unset($original['snapshot_hash']);
            if (!hash_equals($hash,hash('sha256',json_encode($original,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)))) throw new DomainException('Receptbronhash klopt niet voor de uitvoeringsgrondslag.');
            if (!array_key_exists($hash,$cache)) {
                $prices=[];foreach ($metadata['price_snapshots']??[] as $lineKey=>$value) $prices[$lineKey]=$value['source'];
                $projection=OfficeCalcBuildingRecipe::calculate($metadata['input'],$metadata['source'],$prices);
                $cache[$hash]=array_column($projection['lines'],null,'key');
            }
            $formula=$cache[$hash][$key]??null;
        }
        $matches=$formula!==null&&bccomp($formula['canonical_quantity'],$contract,4)===0
            &&($formula['canonical_unit']??null)===($raw['unit']??null);
        $unit=self::text($inputLine['unit']??null,32);$package=self::decimal($inputLine['package_size']??null);
        $basis=in_array($inputLine['price_basis']??null,['package','consumption_unit'],true)?$inputLine['price_basis']:null;
        $purchase=null;$packs=null;
        if ($formula!==null && $unit!==null) {
            if ($basis==='package' && ($raw['unit']??null)==='verpakking' && $package!==null && bccomp($package,'0',4)>0) {
                $purchase=self::exactFour(bcmul($effective,$package,8));$packs=$effective;
            } elseif (($raw['unit']??null)===$unit && $basis==='consumption_unit') {
                $purchase=$effective;
                if ($package!==null&&bccomp($package,'0',4)>0) {
                    $candidate=bcdiv($effective,$package,4);
                    $packs=bccomp(bcmul($candidate,$package,8),$effective,8)===0?$candidate:null;
                }
            }
        }
        return ['instance_id'=>$instance,'line_key'=>$key,'name'=>self::text($metadata['name']??null,255),
            'basis'=>self::text($inputLine['basis']??null,32),'parent_line_key'=>self::text($inputLine['parent_line_key']??null,24),
            'factor'=>self::decimal($inputLine['factor']??null),'norm_source'=>self::text($inputLine['norm_source']??null,255),
            'manual_quantity'=>self::decimal(($inputLine['manual_quantity']??'')===''?null:$inputLine['manual_quantity']),
            'loss_pct'=>self::decimal($inputLine['loss_pct']??null),'price_basis'=>$basis,'package_size'=>$formula===null?null:$package,
            'unit'=>$formula===null?null:$unit,'formula_matches'=>$matches,
            'base_quantity'=>$matches&&$actual===null?$formula['base_quantity']:null,
            'required_quantity'=>$matches&&$actual===null?$formula['required_quantity']:null,
            'purchase_quantity'=>$purchase,'package_count'=>$packs,
            'source_hash'=>$formula===null?null:$hash];
    }

    private static function id(mixed $value): ?string
    {
        if ($value===null||$value==='') return null;
        return (is_string($value)||is_int($value))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$value)?(string)$value:null;
    }

    private static function exactFour(string $value): ?string
    {
        $four=bcadd($value,'0',4);return bccomp($four,$value,8)===0?$four:null;
    }

    private static function decimal(mixed $value): ?string
    {
        if ($value===null||$value==='') return null;
        if ((!is_string($value)&&!is_int($value))||!preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,4})?$/D',(string)$value)) throw new DomainException('Ongeldige exacte uitvoeringswaarde.');
        return bcadd((string)$value,'0',4);
    }

    private static function text(mixed $value,int $limit): ?string
    {
        if ($value===null||$value==='') return null;
        if (!is_string($value)||mb_strlen($value)>$limit) throw new DomainException('Ongeldige uitvoeringsbrontekst.');
        return trim($value)===''?null:$value;
    }
}
