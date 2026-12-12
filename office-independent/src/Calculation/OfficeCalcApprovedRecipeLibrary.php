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


    /** Packages contain every verifiable recipe of one native source building/type in one exact issued/approved version.
     * Standalone and untyped costs are never inferred to belong to a dwelling type.
     */
    public static function housingPackages(array $library): array
    {
        $groups=[];$untyped=0;
        foreach($library['recipes'] as $recipe){
            $building=$recipe['source_building_id'];$type=$recipe['source_housing_type_id'];
            if($building===null||$type===null){$untyped++;continue;}
            $key=$building.':'.$type;
            if(!isset($groups[$key]))$groups[$key]=['source_building_id'=>$building,'source_housing_type_id'=>$type,
                'reference_selector'=>$recipe['reference_selector'],'reference_source_hash'=>$recipe['reference_source_hash'],
                'recipes'=>[],'historical_direct_cost'=>'0.00000000',
                'historical_component_totals'=>array_fill_keys(array_keys(OfficeCalcLineRules::COSTS),'0.00000000'),'line_count'=>0];
            $group=&$groups[$key];$group['recipes'][]=$recipe;
            $group['line_count']+=count($recipe['lines']);
            $group['historical_direct_cost']=bcadd($group['historical_direct_cost'],$recipe['historical_direct_cost'],8);
            foreach($recipe['historical_component_totals'] as $kind=>$cost)
                $group['historical_component_totals'][$kind]=bcadd($group['historical_component_totals'][$kind],$cost,8);
            unset($group);
        }
        foreach($groups as &$group){
            usort($group['recipes'],static fn(array $a,array $b):int=>strcmp($a['instance_id'],$b['instance_id']));
            $identity=['housing-package-v1',$group['reference_selector'],$group['reference_source_hash'],$group['source_building_id'],$group['source_housing_type_id'],
                array_map(static fn(array $r):array=>[$r['instance_id'],$r['recipe_snapshot_hash']],$group['recipes'])];
            $group['package_hash']=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            $blockers=[];
            if($library['unavailable_count']>0)$blockers[]='Niet alle bronrecepten zijn controleerbaar; de woningtypescope kan onvolledig zijn.';
            if(count($group['recipes'])<2)$blockers[]='Gebruik voor één recept de gewone receptovername.';
            if(count($group['recipes'])>12||$group['line_count']>100)$blockers[]='Dit pakket is te groot voor één gecontroleerde formulieropslag.';
            foreach($group['recipes'] as $recipe)foreach(self::applicationBlockers($recipe) as $reason)$blockers[]=$recipe['name'].': '.$reason;
            $group['blockers']=array_values(array_unique($blockers));
        }
        unset($group);
        return ['packages'=>array_values($groups),'untyped_recipe_count'=>$untyped];
    }

    public static function selectHousingPackage(array $point,string $hash): array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new DomainException('Kies een geldige woningtypepakketversie.');
        foreach(self::housingPackages(self::fromVerifiedReference($point))['packages'] as $package){
            if(hash_equals($package['package_hash'],$hash))return $package;
        }
        throw new DomainException('Dit woningtypepakket hoort niet bij de gekozen goedgekeurde offerteversie.');
    }

    /** First application slice: never silently drop mixed components or special rule semantics. */
    public static function applicationBlockers(array $recipe): array
    {
        $reasons=[];
        foreach($recipe['lines'] as $line){
            if($line['historical']['rule_type']!=='normal')$reasons['rule']='Bijzondere regeltypes eerst afzonderlijk beoordelen.';
            foreach($line['historical']['unit_costs'] as $kind=>$cost){
                if($kind!==$line['cost_type']&&bccomp($cost,'0',4)!==0)$reasons['mixed']='Gemengde kosten vereisen een editor voor alle vijf kostencomponenten.';
            }
            if($line['basis']==='line'&&!is_string($line['parent_line_key']))$reasons['parent']='Bronregel ontbreekt.';
        }
        return array_values($reasons);
    }

    /** Lookup only in a server-resolved authorized reference, never from browser-supplied prices. */
    public static function select(array $point,string $instance): array
    {
        foreach(self::fromVerifiedReference($point)['recipes'] as $candidate){
            if($candidate['instance_id']===$instance)return $candidate;
        }
        throw new DomainException('Dit recept is niet beschikbaar binnen de gekozen goedgekeurde offerteversie.');
    }

    /** New editor seed. Prices, quantities, dimensions and dwelling identities must be explicitly chosen anew. */
    public static function editorInput(array $recipe): array
    {
        if(self::applicationBlockers($recipe)!==[])throw new DomainException('Dit recept kan nog niet veilig worden overgenomen.');
        $lines=[];
        foreach($recipe['lines'] as $line){
            $copy=array_intersect_key($line,array_flip(['key','description','cost_type','unit','basis','parent_line_key','factor','norm_source','loss_pct','package_size','price_basis']));
            $copy+=['manual_quantity'=>'','unit_cost'=>'','supplier_article_id'=>'','price_id'=>'','rate_code'=>''];
            $lines[]=$copy;
        }
        return ['recipe_instance_id'=>bin2hex(random_bytes(8)),'recipe_name'=>$recipe['name'],
            'recipe_quantity'=>'','width_m'=>'','height_m'=>'','lines'=>$lines,
            'library_origin'=>['selector'=>$recipe['reference_selector'],'instance_id'=>$recipe['instance_id'],
                'recipe_hash'=>$recipe['recipe_snapshot_hash'],'source_hash'=>$recipe['reference_source_hash']]];
    }

    /** Re-resolve the exact approved source inside the existing target write transaction. */
    public static function verifyApplication(\PDO $db,int $draft,int $actor,callable $rights,array $request,array $source,array $input): array
    {
        if(!$db->inTransaction())throw new DomainException('Receptovername vereist een calculatietransactie.');
        foreach(['selector','instance_id','recipe_hash','source_hash'] as $field){
            if(!is_string($request[$field]??null))throw new DomainException('De bibliotheekbron is onvolledig.');
        }
        if(($request['confirmed']??null)!=='1')throw new DomainException('Bevestig het nieuwe bouwdeel, de normen, hoeveelheden en prijzen.');
        require_once __DIR__.'/OfficeCalcApprovedReferenceReader.php';
        $point=(new OfficeCalcApprovedReferenceReader($db))->read($draft,$actor,$rights,$request['selector']);
        $candidate=self::select($point,$request['instance_id']);
        if(!hash_equals($candidate['recipe_snapshot_hash'],$request['recipe_hash'])
            ||!hash_equals($candidate['reference_source_hash'],$request['source_hash']))
            throw new DomainException('De goedgekeurde receptbron is gewijzigd. Open de bibliotheek opnieuw.');
        if(self::applicationBlockers($candidate)!==[])throw new DomainException('Dit recept kan nog niet veilig worden overgenomen.');
        if(($source['unit']??null)!==$candidate['source_unit'])throw new DomainException('De bronmeeteenheid van het nieuwe bouwdeel moet exact overeenkomen.');
        // Keep all originating work lines and their cost/measurement identity on the initial transfer.
        // Rates, factors, geometry and physical quantities remain user-reviewable, then normal recipe editing applies.
        $expected=array_column($candidate['lines'],null,'key');$seen=[];
        if(!is_array($input['lines']??null))throw new DomainException('Receptregels ontbreken.');
        foreach($input['lines'] as $line){
            $key=is_array($line)?($line['key']??null):null;
            if(!is_string($key)||!isset($expected[$key])||isset($seen[$key])||isset($line['cost_components']))
                throw new DomainException('Behoud bij overname alle bronregels en wijzig gemengde kosten pas in het werkblad.');
            foreach(['cost_type','unit','price_basis'] as $field){
                if(($line[$field]??null)!==$expected[$key][$field])
                    throw new DomainException('De kosten- of prijseenheid wijkt af van de bronregel. Pas deze na overname bewust aan.');
            }
            $seen[$key]=true;
        }
        if(count($seen)!==count($expected))throw new DomainException('Niet alle bronregels zijn opgenomen.');
        // Only immutable source identity, not a second store of historical prices or dwelling addresses.
        return ['selector'=>$candidate['reference_selector'],'instance_id'=>$candidate['instance_id'],
            'recipe_hash'=>$candidate['recipe_snapshot_hash'],'source_hash'=>$candidate['reference_source_hash'],
            'applied_by'=>$actor,'applied_at'=>gmdate('c')];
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
            'source_building_id'=>is_int($source['building_id']??null)&&$source['building_id']>0?$source['building_id']:null,
            'source_housing_type_id'=>is_int($source['housing_type_id']??null)&&$source['housing_type_id']>0?$source['housing_type_id']:null,
            'reference_selector'=>$selector,'reference_source_hash'=>$sourceHash,'recipe_snapshot_hash'=>$snapshot,
            'lines'=>$lines,'historical_component_totals'=>$totals,'historical_direct_cost'=>$direct,
            'review_notes'=>array_values($warnings)
        ];
    }
}
