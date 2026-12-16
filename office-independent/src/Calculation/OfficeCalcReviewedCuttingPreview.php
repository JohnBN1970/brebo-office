<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use Brebo\Office\Documents\OfficeBuildingDocumentTakeoff;
use DomainException;

require_once __DIR__.'/OfficeCalcWindowMaterialTakeoff.php';

/**
 * Read-only proposal from the authorized recipe projection, reviewed document
 * geometry and current reviewed article receipts. No writes or price updates.
 * The initial scope is one complete rectangular, building-level perimeter
 * recipe, with two straight cuts at each of the explicitly confirmed dimensions.
 */
final class OfficeCalcReviewedCuttingPreview
{
    /** $groups MUST come from the server-side, authorized recipeGroups reader. */
    public static function select(array $groups,string $selection):array
    {
        if(preg_match('/^[A-Za-z0-9_-]{1,32}:[A-Za-z0-9_-]{1,24}$/D',$selection)!==1)
            throw new DomainException('Kies een opgeslagen materiaalregel van een recept.');
        [$instance,$key]=explode(':',$selection,2);
        $matches=[];
        foreach($groups as $group)if(($group['instance_id']??null)===$instance){
            foreach($group['lines']??[] as $line)if(($line['key']??null)===$key)$matches[]=[$group,$line];
        }
        if(count($matches)!==1)throw new DomainException('De gekozen receptregel is niet beschikbaar.');
        [$group,$line]=$matches[0];
        $source=$group['source']??[];
        if(($group['requires_recalculation']??true)!==false
            ||($group['dwelling_application']??null)!==null||($group['quantity_override']??null)!==null
            ||($source['housing_type_id']??null)!==null||($source['unit']??null)!=='st'
            ||($line['cost_type']??null)!=='material'||($line['basis']??null)!=='perimeter_m'
            ||!in_array($line['unit']??null,['m','m1','m¹'],true)||bccomp((string)($line['factor']??'0'),'1',4)!==0
            ||($line['manual_quantity']??null)!==null||($line['actual_quantity']??null)!==null
            ||($line['included']??false)!==true||($line['rule_type']??null)!=='normal'
            ||($line['requires_recalculation']??true)!==false)
            throw new DomainException('Zaagvoorstel is alleen beschikbaar voor een actuele normale materiaalregel met de volledige gebouwomtrek (factor 1), zonder afwijkende hoeveelheden.');
        $canonical=array_values(array_filter($group['canonical_lines']??[],
            static fn(array $row):bool=>($row['line_id']??null)==='rcp-'.$instance.'-'.$key));
        if(count($canonical)!==1)throw new DomainException('De canonieke materiaalregel ontbreekt.');
        $row=$canonical[0];
        if(($row['source_building_id']??null)!==($source['building_id']??null)
            ||($row['building_element_id']??null)!==($source['id']??null)
            ||($row['building_element_revision']??null)!==($source['revision']??null))
            throw new DomainException('De bouwdeelrevisie op de calculatieregel sluit niet aan.');
        foreach(['labor','equipment','subcontract','other'] as $type)
            if(bccomp((string)($row['cost_components'][$type]??'-1'),'0',4)!==0)
                throw new DomainException('De zaagprijs is alleen vergelijkbaar met een afzonderlijke materiaalprijs.');
        $details=json_decode((string)($line['price_source']['source_details']??''),true);
        if(!is_array($details)||($details['contract']??null)!=='office-material-price-v1'
            ||!is_int($details['supplier_article_id']??null)||$details['supplier_article_id']<1
            ||!is_int($details['price_id']??null)||$details['price_id']<1
            ||($row['price_source_type']??null)!=='article'
            ||($row['source_reference']??null)!=='sales:price:'.$details['price_id'])
            throw new DomainException('Koppel eerst een beoordeelde materiaalprijs aan deze receptregel.');
        return ['group'=>$group,'line'=>$line,'row'=>$row,'source'=>$source,'selection'=>$selection,
            'anchor_article'=>$details['supplier_article_id'],'anchor_price'=>$details['price_id']];
    }

    public static function resolve(OfficeBuildingDocumentTakeoff $documents,OfficeCalcDraftMaterialSource $materials,
        int $actor,int $draft,array $groups,string $selection,string $date):array
    {
        $resolved=self::select($groups,$selection);
        $source=$resolved['source'];$group=$resolved['group'];$line=$resolved['line'];
        $geometry=$documents->reviewedGeometry($actor,$draft,(int)$source['building_id'],(int)$source['id']);
        if($geometry===null||$geometry['element_revision']!==$source['revision']
            ||$geometry['source_reference']!==$source['source_reference']
            ||bccomp($geometry['quantity'],$source['quantity'],4)!==0)
            throw new DomainException('De beoordeelde maatvoering of bronrevisie is gewijzigd. Controleer het bouwdeel en herbereken het recept.');
        // The metadata-only geometry reader is not evidence that the private
        // original still exists and matches the reviewed bytes. Reuse its
        // authorized download path; no duplicate storage or document reader.
        $original=$documents->download($actor,$draft,(int)$source['building_id'],(int)$geometry['document_id']);
        if(!str_contains($geometry['source_reference'],':'.$original['sha256'].':takeoff:')
            ||(isset($geometry['document_context_hash'])&&$geometry['document_context_hash']!==$original['context_hash'])
            ||$documents->reviewedGeometry($actor,$draft,(int)$source['building_id'],(int)$source['id'])!==$geometry)
            throw new DomainException('De oorspronkelijke documentbron of maatvoering is gewijzigd. Start een nieuwe beoordeling.');
        // Keep only the verified context hash, not the original bytes, in the
        // read-only proposal and its confirmation token.
        $geometry['document_context_hash']=$original['context_hash'];
        unset($original);
        $width=self::mm($geometry['width_m']??null);$height=self::mm($geometry['height_m']??null);
        $count=$geometry['quantity'];
        if(!is_string($count)||preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,4})?$/D',$count)!==1
            ||bccomp($count,bcadd($count,'0',0),4)!==0||bccomp($count,'1',4)<0||bccomp($count,'250',4)>0)
            throw new DomainException('Voor dit zaagvoorstel zijn 1 tot 250 volledige elementen vereist.');
        if(self::mm($group['input']['width_m']??null)!==$width||self::mm($group['input']['height_m']??null)!==$height
            ||bccomp($group['quantity'],$count,4)!==0
            ||bccomp(bcmul((string)(2*($width+$height)*(int)$count),'0.001',4),$line['base_quantity'],4)!==0)
            throw new DomainException('Receptmaatvoering en netto materiaalhoeveelheid sluiten niet exact aan op de beoordeelde documentbron.');
        $anchor=$materials->chooseLinearStock((string)$actor,$resolved['anchor_article'],$resolved['anchor_price'],$date);
        $resolved['geometry']=$geometry;$resolved['anchor']=$anchor;
        $resolved['pieces']=[];
        foreach(['breedte'=>$width,'hoogte'=>$height] as $id=>$length)$resolved['pieces'][]=[
            'id'=>$id,'profile_key'=>$anchor['profile_key'],
            'scope_key'=>'building:'.$source['building_id'].':element:'.$source['id'].':recipe:'.$group['instance_id'],
            'source_ref'=>$geometry['source_reference'],'source_revision'=>$geometry['element_revision'],
            'length_mm'=>$length,'count'=>2*(int)$count,'angle_deg'=>90,'other_processing'=>false,'approved'=>true,
        ];
        $resolved['token']=hash('sha256',json_encode([$draft,$selection,$group['snapshot_hash']??null,$resolved['row'],
            $geometry,$anchor],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return $resolved;
    }

    public static function propose(OfficeCalcDraftMaterialSource $materials,int $actor,array $resolved,
        array $alternatives,array $parameters,string $date,string $token,bool $confirmed):array
    {
        if(!$confirmed||!hash_equals($resolved['token'],$token))
            throw new DomainException('Controleer de actuele bron en bevestig dat de rechte netto zaagmaten exact gelijk zijn aan de beoordeelde breedte en hoogte.');
        if(count($alternatives)>19)throw new DomainException('Selecteer maximaal negentien aanvullende materiaalvarianten.');
        $variants=[$resolved['anchor']];
        $seen=[$resolved['anchor_article']=>true];
        foreach($alternatives as $selection){
            if(!is_string($selection)||preg_match('/^([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D',$selection,$match)!==1)
                throw new DomainException('Ongeldige materiaalvariant.');
            $id=(int)$match[1];
            if(isset($seen[$id]))throw new DomainException('Dubbele materiaalvariant.');
            $seen[$id]=true;
            $variants[]=$materials->chooseLinearStock((string)$actor,$id,(int)$match[2],$date);
        }
        // The optimizer rejects a mismatching profile and always compares the
        // anchor selected by the existing budget recipe. No substitution.
        $result=OfficeCalcWindowMaterialTakeoff::previewCutting($resolved['line'],$resolved['pieces'],$variants,$parameters);
        $result['source_selection']=$resolved['selection'];
        $result['measurement']=$resolved['geometry'];
        $result['article_sources']=$variants;
        $result['budgeted_material_cost']=$resolved['row']['direct_total'];
        $result['budgeted_material_cents']=bcadd(bcmul($resolved['row']['direct_total'],'100',8),'0.5',0);
        $result['prepared_difference_cents']=bcsub($result['prepared']['purchase_cost_cents'],$result['budgeted_material_cents'],0);
        return $result;
    }

    private static function mm(mixed $value):int
    {
        if(!is_string($value)||preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,8})?$/D',$value)!==1)
            throw new DomainException('Volledige beoordeelde maatvoering ontbreekt.');
        $mm=bcmul($value,'1000',8);
        if(bccomp($mm,bcadd($mm,'0',0),8)!==0||bccomp($mm,'1',8)<0||bccomp($mm,'100000',8)>0)
            throw new DomainException('Deze zaagmotor vereist exacte hele millimeters; er wordt niet afgerond.');
        return (int)$mm;
    }
}
