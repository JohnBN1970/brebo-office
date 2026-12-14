<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;
use Brebo\Office\Documents\OfficeBuildingDocumentTakeoff;
require_once __DIR__.'/OfficeCalcWorksheetUnitConversion.php';
require_once __DIR__.'/OfficeCalcLaborNorm.php';

/** Exact conversion of a currently reviewed building-wide count.
 * Area and perimeter in the document receipt are already scope totals.
 * The repository owns confirmation, locking, persistence and audit. */
final class OfficeCalcMeasuredConversion
{
    public const KEY='_office_measured_conversion_v1';

    public static function enabled():bool
    {
        foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED',
            'OFFICE_CALC_DRAFT_MATERIALS_ENABLED','OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED',
            'OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED',
            'OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag)!=='enabled') return false;
        return OfficeBuildingDocumentTakeoff::enabled();
    }

    public static function proposalHash(array $proposal):string
    {
        return hash('sha256',json_encode($proposal,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    public static function preview(array $line,array $element,array $geometry,string $basis):array
    {
        if(!in_array($basis,['area','perimeter'],true)||($line['unit']??null)!=='st'
            ||($line['price_source_type']??null)!=='manual'||($line['rule_type']??null)!=='normal'
            ||str_starts_with((string)($line['line_id']??''),'rcp-')
            ||($line['actual_quantity']??null)!==null||($line['component_adjustment']??null)!==null
            ||($line['material_loss_percent']??null)!==null||($line['extra_labor_hours']??null)!==null
            ||($element['housing_type_id']??null)!==null||($element['unit']??null)!=='st'
            ||($line['building_element_id']??null)!==(int)($element['id']??0)
            ||($line['source_building_id']??null)!==(int)($element['building_id']??0)
            ||($line['building_element_revision']??null)!==(int)($element['revision']??0)
            ||($line['quantity_source_ref']??null)!=='building_element:'.$element['id'].':'.$element['revision']
            ||($geometry['source_reference']??null)!==($element['source_reference']??null)
            ||!is_string($geometry['source_reference']??null)||!preg_match('/^office-doc:[1-9][0-9]*:[a-f0-9]{64}:takeoff:[a-f0-9]{32}:row:[0-9]+$/D',$geometry['source_reference'])
            ||!is_string($line['quantity_decimal']??null)||!is_string($element['quantity']??null)
            ||bccomp($line['quantity_decimal'],$element['quantity'],4)!==0)
            throw new DomainException('Omrekening vereist de ongewijzigde, gekoppelde en beoordeelde bouwdeelbron.');
        $quantity=$geometry[$basis==='area'?'area_m2':'perimeter_m']??null;
        $width=$geometry['width_m']??null;$height=$geometry['height_m']??null;
        foreach([$quantity,$width,$height] as $v)if(!is_string($v)||!preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D',$v)||bccomp($v,'0',8)<=0)
            throw new DomainException('Beoordeelde maatvoering is onvolledig.');
        // Independently check the recorded total, including the reviewed
        // quantity once, rather than multiplying a scope total twice.
        $perItem=$basis==='area'?bcmul($width,$height,16):bcmul(bcadd($width,$height,8),'2',8);
        $recomputed=bcmul($perItem,$element['quantity'],20);
        if(bccomp($recomputed,$quantity,20)!==0)throw new DomainException('Maatvoering sluit niet exact aan op het beoordeelde aantal.');
        $next=OfficeCalcWorksheetUnitConversion::toQuantity($line['quantity_decimal'],$quantity,$line['cost_components']);
        $labor=null;
        if(($line['labor_driver']??null)!==null){
            $labor=OfficeCalcLaborNorm::calculate($next['quantity'],'hours',(string)$line['labor_hours'],(string)$line['labor_hourly_rate']);
            if(bccomp(bcmul($labor['norm'],$next['quantity'],8),(string)$line['labor_hours'],8)!==0
                ||bccomp($labor['labor_unit_cost'],$next['components']['labor'],4)!==0
                ||bccomp(bcmul($next['quantity'],$next['components']['labor'],8),bcmul((string)$line['labor_hours'],(string)$line['labor_hourly_rate'],8),8)!==0)
                throw new DomainException('Arbeidsnorm past na omrekening niet exact binnen vier decimalen.');
        }
        return $next+['unit'=>$basis==='area'?'m²':'m¹','basis'=>$basis,'source_reference'=>$geometry['source_reference'],
            'element_revision'=>(int)$element['revision'],'original_quantity'=>$line['quantity_decimal'],
            'width_m'=>$width,'height_m'=>$height,'labor'=>$labor,'writes_performed'=>false];
    }

    /** The caller obtained the line via the authorized existing draft reader. */
    public static function forLine(PDO $db,OfficeBuildingDocumentTakeoff $takeoff,int $actor,int $draft,array $line,string $basis,bool $lock=false):array
    {
        $building=$line['source_building_id']??null;$element=$line['building_element_id']??null;
        if(!is_int($building)||!is_int($element)||min($building,$element)<1)throw new DomainException('Geen gekoppelde maatvoering.');
        if($lock&&!$db->inTransaction())throw new DomainException('Maatvoering mist een transactie.');
        $suffix=$lock&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$db->prepare('SELECT id,building_id,housing_type_id,unit,quantity,revision,source_reference FROM office_building_elements WHERE id=? AND building_id=?'.$suffix);
        // Locked read verifies current grants, receipt, document context and original
        // bytes in the same transaction. The GET preview remains read-only.
        if($lock){
            $geometry=$takeoff->reviewedGeometry($actor,$draft,$building,$element,true);
            $q->execute([$element,$building]);$row=$q->fetch(PDO::FETCH_ASSOC);
        }else{
            $q->execute([$element,$building]);$row=$q->fetch(PDO::FETCH_ASSOC);
            $geometry=$takeoff->reviewedGeometry($actor,$draft,$building,$element);
            if($geometry!==null){
                $original=$takeoff->download($actor,$draft,$building,$geometry['document_id']);
                if(!str_contains($geometry['source_reference'],':'.$original['sha256'].':takeoff:')
                    ||($geometry['document_context_hash']??null)!==$original['context_hash'])throw new DomainException('Documentbron gewijzigd.');
            }
            $q->execute([$element,$building]);if($q->fetch(PDO::FETCH_ASSOC)!==$row)throw new DomainException('Maatvoering intussen gewijzigd.');
        }
        if(!$row||$geometry===null)throw new DomainException('Geen actuele beoordeelde maatvoering.');
        return self::preview($line,$row,$geometry,$basis)+['document_context_hash'=>$geometry['document_context_hash']];
    }
}
