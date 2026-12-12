<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use JsonException;

require_once __DIR__.'/OfficeCalcLineRules.php';

/** Read-only projection of an exact, independently authorized approved quotation reference.
 * Only call with a server-resolved point from OfficeCalcApprovedReferenceReader.
 * No copied project identity, quantity override, dwelling address or current price is inferred.
 */
final class OfficeCalcApprovedRecipeLibrary
{
    private const KEY = '_office_recipe_v1';
    private const BASES = ['source','item','perimeter_m','area_m2','line'];

    public static function fromVerifiedReference(array $point): array
    {
        $reference=$point['reference']??null;
        $selector=$point['selector']??null;
        if (($point['verified']??false)!==true || !is_array($reference) || !is_string($selector)
            || !preg_match('/^approved:([1-9][0-9]{0,17}):([1-9][0-9]{0,8})$/D',$selector,$match)
            || (string)($reference['quotation_id']??'')!==$match[1]
            || (string)($reference['quotation_version']??'')!==$match[2]
            || !is_string($reference['source_hash']??null)
            || !preg_match('/^[a-f0-9]{64}$/D',$reference['source_hash'])
            || !is_array($point['state']['lines']??null)) {
            throw new DomainException('Kies een exact gecontroleerde goedgekeurde referentie.');
        }
        $groups=[];$invalid=0;
        foreach($point['state']['lines'] as $row){
            if(!is_array($row))throw new DomainException('De gecontroleerde bronregels ontbreken.');
            $raw=$row['source_details']??null;
            $details=is_string($raw)?json_decode($raw,true,64):null;
            $meta=is_array($details)?($details[self::KEY]??null):null;
            if($meta===null){
                if(preg_match('/^[A-Z]:rcp-/',(string)($row['code']??'')))$invalid++;
                continue;
            }
            $id=is_array($meta)?($meta['instance_id']??null):null;
            if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,32}$/D',$id)){$invalid++;continue;}
            if(!isset($groups[$id]))$groups[$id]=['metadata'=>$meta,'rows'=>[],'consistent'=>true];
            if($groups[$id]['metadata']!==$meta)$groups[$id]['consistent']=false;
            $groups[$id]['rows'][]=$row;
        }
        $recipes=[];
        foreach($groups as $id=>$group){
            try{
                if(!$group['consistent'])throw new DomainException('Receptregels gebruiken verschillende bronrevisies.');
                $recipes[]=self::recipe((string)$id,$group['metadata'],$group['rows'],$selector,$reference['source_hash']);
            }catch(DomainException|JsonException){
                // Never offer a partially reconstructed recipe as an exact reference.
                $invalid++;
            }
        }
        return ['recipes'=>$recipes,'unavailable_count'=>$invalid];
    }

    private static function recipe(string $id,array $metadata,array $rows,string $selector,string $sourceHash): array
    {
        $snapshot=$metadata['snapshot_hash']??null;
        unset($metadata['snapshot_hash']);
        if(!is_string($snapshot)||!preg_match('/^[a-f0-9]{64}$/D',$snapshot)
            ||!hash_equals($snapshot,hash('sha256',json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))))
            throw new DomainException('Recepthash is niet controleerbaar.');
        $input=$metadata['input']??null;$source=$metadata['source']??null;
        if(!is_array($input)||!is_array($source)||($input['recipe_instance_id']??null)!==$id
            ||!is_array($input['lines']??null)||count($input['lines'])<1||count($input['lines'])>40
            ||!is_string($input['recipe_name']??null)||trim($input['recipe_name'])===''
            ||!is_string($source['unit']??null)||trim($source['unit'])==='')
            throw new DomainException('Receptgrondslag ontbreekt.');
        $stored=[];$prefix='rcp-'.$id.'-';
        foreach($rows as $row){
            $code=(string)($row['code']??'');
            if(($row['line_type']??null)!=='item'||substr($code,2,strlen($prefix))!==$prefix)
                throw new DomainException('Receptregel heeft een andere identiteit.');
            $key=substr($code,2+strlen($prefix));
            if(isset($stored[$key]))throw new DomainException('Dubbele receptregel.');
            $stored[$key]=$row;
        }
        $lines=[];$seen=[];$warnings=[];
        $totals=array_fill_keys(array_keys(OfficeCalcLineRules::COSTS),'0.00000000');
        $direct='0.00000000';
        if(trim((string)($input['recipe_quantity']??''))!=='')$warnings['quantity']='De historische recepthoeveelheid is een projectafwijking.';
        if(trim((string)($input['width_m']??''))!==''||trim((string)($input['height_m']??''))!=='')$warnings['geometry']='Maatvoering opnieuw controleren in het nieuwe project.';
        if(is_array($input['dwelling_application']??null))$warnings['dwelling']='Woningselecties en adresafwijkingen zijn projectspecifiek en worden niet als herbruikbare grondslag aangeboden.';
        foreach($input['lines'] as $line){
            $key=is_array($line)?($line['key']??null):null;
            if(!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$key)||isset($seen[$key])||!isset($stored[$key])
                ||!in_array($line['cost_type']??null,array_keys(OfficeCalcLineRules::COSTS),true)
                ||!in_array($line['basis']??null,self::BASES,true)
                ||!is_string($line['description']??null)||!is_string($line['unit']??null)
                ||!is_string($line['factor']??null)||!preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D',$line['factor']))
                throw new DomainException('De volledige receptformule kan niet worden herleid.');
            $seen[$key]=true;$row=$stored[$key];$projection=OfficeCalcLineRules::project($row);
            if(trim((string)($line['manual_quantity']??''))!=='')$warnings['manual']='Handmatig vastgezette regelhoeveelheden opnieuw beoordelen.';
            if($projection['rule_type']!=='normal')$warnings['rule']='Bijzondere regeltypes vereisen afzonderlijke beoordeling.';
            foreach($projection['unit_costs'] as $kind=>$cost){
                if($kind!==$line['cost_type']&&bccomp($cost,'0',4)!==0)$warnings['mixed']='Gemengde kostencomponenten moeten bij overname afzonderlijk behouden blijven.';
            }
            foreach($projection['component_totals'] as $kind=>$cost)$totals[$kind]=bcadd($totals[$kind],$cost,8);
            $direct=bcadd($direct,$projection['direct_total'],8);
            $lines[]=[
                'key'=>$key,'description'=>$line['description'],'cost_type'=>$line['cost_type'],'unit'=>$line['unit'],
                'basis'=>$line['basis'],'parent_line_key'=>$line['parent_line_key']??null,'factor'=>$line['factor'],
                'norm_source'=>(string)($line['norm_source']??''),'rate_code'=>(string)($line['rate_code']??''),
                'loss_pct'=>(string)($line['loss_pct']??'0'),'package_size'=>(string)($line['package_size']??'0'),
                'price_basis'=>(string)($line['price_basis']??'consumption_unit'),
                'historical'=>[
                    'quantity'=>$projection['effective_quantity'],'unit'=>(string)($row['unit']??''),
                    'unit_costs'=>$projection['unit_costs'],'direct_cost'=>$projection['direct_total'],
                    'rule_type'=>$projection['rule_type'],'price_reference'=>(string)($row['source_reference']??''),
                    'price_date'=>(string)($row['source_price_date']??''),
                    'article_id'=>(string)($line['supplier_article_id']??''),'price_id'=>(string)($line['price_id']??'')
                ]
            ];
        }
        if(count($seen)!==count($stored))throw new DomainException('Recept bevat niet-herleidbare regels.');
        foreach($lines as $line){
            $parent=$line['parent_line_key'];
            if($line['basis']==='line'&&(!is_string($parent)||!isset($seen[$parent])||$parent===$line['key']))
                throw new DomainException('Receptafhankelijkheid ontbreekt.');
        }
        return [
            'instance_id'=>$id,'name'=>$input['recipe_name'],'source_unit'=>$source['unit'],
            'reference_selector'=>$selector,'reference_source_hash'=>$sourceHash,'recipe_snapshot_hash'=>$snapshot,
            'lines'=>$lines,'historical_component_totals'=>$totals,'historical_direct_cost'=>$direct,
            'review_notes'=>array_values($warnings)
        ];
    }
}
