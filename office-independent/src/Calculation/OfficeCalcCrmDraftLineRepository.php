<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;
use Throwable;

/**
 * Single Calc source: calculation_versions + calculation_lines in Office-test.
 * office_calc_crm_drafts owns only CRM identity/rights, never parallel line data.
 * Existing project calculations are not imported or written.
 */
final class OfficeCalcCrmDraftLineRepository
{
    private const TYPES = [
        'labor' => 'L', 'material' => 'M', 'equipment' => 'E',
        'subcontract' => 'S', 'other' => 'O',
    ];
    private const COST_COLUMNS = [
        'labor' => 'labour_unit_cost',
        'material' => 'material_unit_cost',
        'equipment' => 'equipment_unit_cost',
        'subcontract' => 'subcontracting_unit_cost',
        'other' => 'other_unit_cost',
    ];

    public function __construct(private readonly PDO $db) {}

    private function version(int $draftId, bool $create): ?int
    {
        $q=$this->db->prepare('SELECT c.id,c.status FROM calculations c INNER JOIN office_calc_crm_drafts d ON d.calculation_id=c.office_calculation_id WHERE d.id=? AND c.office_project_id IS NULL');
        $q->execute([$draftId]);
        $calc=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($calc)) {
            if (!$create) return null;
            $insert=$this->db->prepare('INSERT INTO calculations(office_project_id,office_calculation_id,code,title,status) VALUES(NULL,?,?,?,?)');
            $identity=$this->db->prepare('SELECT calculation_id FROM office_calc_crm_drafts WHERE id=? AND project_id IS NULL');
            $identity->execute([$draftId]);
            $officeCalcId=$identity->fetchColumn();
            if ($officeCalcId===false || (int)$officeCalcId<1) throw new DomainException('Office Calc identity missing');
            $insert->execute([(int)$officeCalcId,'CRM-DRAFT-'.$draftId,'CRM calculatie #'.$draftId,'draft']);
            $calc=['id'=>(int)$this->db->lastInsertId(),'status'=>'draft'];
        }
        if ($calc['status']!=='draft') throw new DomainException('Calc is locked');
        $q=$this->db->prepare('SELECT id,status FROM calculation_versions WHERE calculation_id=? ORDER BY version_no DESC LIMIT 1');
        $q->execute([(int)$calc['id']]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            if (!$create) return null;
            $insert=$this->db->prepare('INSERT INTO calculation_versions(calculation_id,version_no,status) VALUES(?,1,?)');
            $insert->execute([(int)$calc['id'],'draft']);
            return (int)$this->db->lastInsertId();
        }
        if ($row['status']!=='draft') throw new DomainException('Calc version is locked');
        return (int)$row['id'];
    }

    public function save(int $draftId,int $actorId,string $lineId,string $costType,
        string $description,int $quantity,int $unitCostCents,?string $activityRef,
        callable $canManageOpportunity,?string $expectedRevision=null,string $reason='Calculatieregel gewijzigd',?string $exactQuantity=null,?string $exactUnitCost=null,?string $unit=null,?array $priceSource=null,?array $quantityAdjustment=null,?array $labor=null,?array $costComponents=null,?int $buildingElementId=null,?int $buildingElementRevision=null,?int $sourceBuildingId=null): void
    {
        if ($draftId<1 || $actorId<1 || !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$lineId)
            || !isset(self::TYPES[$costType]) || trim($description)==='' || mb_strlen($description)>500
            || $quantity<1 || $unitCostCents<0 || $unitCostCents>100000000000
            || $activityRef!==null || $this->db->inTransaction()) {
            throw new DomainException('Invalid canonical Calc line');
        }
        if($exactQuantity!==null&&(!preg_match('/^[0-9]{1,6}(?:\\.[0-9]{1,4})?$/D',$exactQuantity)||bccomp($exactQuantity,'0',4)<=0))throw new DomainException('Ongeldige hoeveelheid.');
        if($exactUnitCost!==null&&!preg_match('/^[0-9]{1,8}(?:\\.[0-9]{1,4})?$/D',$exactUnitCost))throw new DomainException('Ongeldige eenheidsprijs.');
        if($unit!==null&&(trim($unit)===''||mb_strlen($unit)>32))throw new DomainException('Ongeldige eenheid.');
        if($costComponents!==null){
            if(getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')!=='enabled'||$exactUnitCost===null||$priceSource!==null)throw new DomainException('Gecombineerde kosten zijn voor deze regel niet beschikbaar.');
            if(array_keys($costComponents)!==array_keys(self::COST_COLUMNS))throw new DomainException('Alle vijf kostencomponenten zijn verplicht.');
            foreach($costComponents as $kind=>$amount){
                if(!is_string($amount)||!preg_match('/^[0-9]{1,8}(?:\\.[0-9]{1,4})?$/D',$amount))throw new DomainException('Ongeldige kostencomponent: '.$kind);
            }
            if(bccomp($costComponents[$costType],$exactUnitCost,4)!==0)throw new DomainException('Primaire kostensoort en eenheidsprijs verschillen.');
        }
        $adjustmentEnabled=getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')==='enabled';
        if($quantityAdjustment!==null){
            if(!$adjustmentEnabled||$exactQuantity===null||$exactUnitCost===null)throw new DomainException('Correctieopslag niet beschikbaar.');
            require_once __DIR__.'/OfficeCalcQuantityAdjustments.php';
            $checked=OfficeCalcQuantityAdjustments::snapshot(
                $exactQuantity,
                $quantityAdjustment['net_quantity']??null,
                $quantityAdjustment['material_loss_percent']??null,
                $quantityAdjustment['extra_labor_hours']??null,
                $costType
            );
            if($checked['net_quantity']===null)throw new DomainException('Nettohoeveelheid ontbreekt.');
        }
        if($labor!==null){
            if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')!=='enabled'||$costType!=='labor'||$exactQuantity===null||$exactUnitCost===null)throw new DomainException('Arbeidsnormopslag niet beschikbaar.');
            require_once __DIR__.'/OfficeCalcLaborNorm.php';
            $computed=OfficeCalcLaborNorm::calculate($exactQuantity,(string)($labor['driver']??''),(string)($labor['input']??''),(string)($labor['hourly_rate']??''));
            if(bccomp($computed['labor_unit_cost'],$exactUnitCost,4)!==0)throw new DomainException('Arbeidskosten komen niet overeen met de normberekening.');
            $code=(string)($labor['rate_code']??'');
            if($code!==''&&(!preg_match('/^[A-Z][A-Z0-9_-]{0,15}$/D',$code)||getenv('OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED')!=='enabled'))throw new DomainException('Disciplinecode-opslag niet beschikbaar.');
            $labor=$computed;
            $labor['rate_code']=$code;
        }
        $priceSourcesEnabled=getenv('OFFICE_CALC_DRAFT_MATERIALS_ENABLED')==='enabled';
        if($priceSource!==null){
            if(!$priceSourcesEnabled||$costType!=='material'||($priceSource['price_source_type']??'')!=='article'||$exactUnitCost===null||bccomp((string)($priceSource['source_unit_price']??'-1'),$exactUnitCost,4)!==0||($priceSource['unit']??null)!==$unit)throw new DomainException('Ongeldige gecontroleerde materiaalbron.');
            foreach(['office_source_id'=>128,'source_reference'=>255,'source_supplier'=>255,'source_details'=>65000]as$key=>$max)if(!is_string($priceSource[$key]??null)||mb_strlen($priceSource[$key])>$max)throw new DomainException('Onvolledige materiaalbron.');
            $date=(string)($priceSource['source_price_date']??'');$parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new DomainException('Ongeldige prijsdatum.');
        }
        $this->db->beginTransaction();
        try {
            require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
            // Lock the identity to serialize first Calc creation and line edits.
            $driver=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql='SELECT id FROM office_calc_crm_drafts WHERE id=?'.
                ($driver==='mysql'?' FOR UPDATE':'');
            $q=$this->db->prepare($sql);
            $q->execute([$draftId]);
            if ($q->fetchColumn()===false
                || !(new OfficeCalcCrmDraftAccess($this->db))->canManage($actorId,$draftId,$canManageOpportunity)) {
                throw new DomainException('CRM Calc access denied');
            }
            $collaboration=null;$before=null;
            if(getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')==='enabled'){
                require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
                $collaboration=new OfficeCalcDraftCollaboration($this->db);
                $before=$collaboration->state($draftId);$collaboration->expect($expectedRevision,$before);
            }
            if($buildingElementId!==null || $buildingElementRevision!==null || $sourceBuildingId!==null){
                if(!$buildingElementId || !$buildingElementRevision || !$sourceBuildingId
                    || getenv('OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED')!=='enabled'
                    || getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED')!=='enabled'){
                    throw new DomainException('Bouwdeelbronopslag niet vrijgegeven.');
                }
                $scope=$this->db->prepare('SELECT 1 FROM office_building_elements e
                    JOIN office_crm_deal_buildings b ON b.building_id=e.building_id
                    JOIN office_calc_crm_drafts d ON d.opportunity_id=b.opportunity_id
                    LEFT JOIN office_housing_types h ON h.id=e.housing_type_id AND h.building_id=e.building_id
                    WHERE d.id=? AND e.id=? AND e.building_id=? AND e.revision=?
                    AND (e.housing_type_id IS NULL OR h.id IS NOT NULL) LIMIT 1');
                $scope->execute([$draftId,$buildingElementId,$sourceBuildingId,$buildingElementRevision]);
                if(!$scope->fetchColumn())throw new DomainException('Bouwdeel hoort niet bij de Deal of is gewijzigd.');
            }
            $version=$this->version($draftId,true);
            $codes=array_map(static fn(string $prefix):string=>$prefix.':'.$lineId,array_values(self::TYPES));
            $holders=implode(',',array_fill(0,count($codes),'?'));
            $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? AND code IN ('.$holders.') LIMIT 1');
            $q->execute(array_merge([$version],$codes));
            $existingRow=$q->fetch(PDO::FETCH_ASSOC);$existing=$existingRow===false?false:$existingRow['id'];
            $elementSource=null;
            if($buildingElementId!==null){
                if($existing!==false||$exactQuantity===null||getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')!=='enabled'||getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')!=='enabled')throw new DomainException('Bouwdeelbron niet beschikbaar.');
                $q=$this->db->prepare('SELECT id,revision,quantity,unit FROM office_building_elements WHERE id=? AND building_id=? AND housing_type_id IS NULL'.($driver==='mysql'?' FOR UPDATE':''));
                $q->execute([$buildingElementId,$sourceBuildingId]);
                $elementSource=$q->fetch(PDO::FETCH_ASSOC);
                if(!$elementSource||$buildingElementRevision===null||(int)$elementSource['revision']!==$buildingElementRevision||$unit!==$elementSource['unit']||bccomp($exactQuantity,(string)$elementSource['quantity'],4)!==0)throw new DomainException('Bouwdeelbron gewijzigd of ongeldig.');
            }
            // Do not silently invalidate a persisted adjustment when an existing line is edited.
            // Require explicit correction metadata for edits of adjusted rows, so the stored snapshot cannot be invalidated.
            if($adjustmentEnabled&&$existing!==false&&$quantityAdjustment===null){
                $check=$this->db->prepare('SELECT calc_material_loss_percent,calc_extra_labor_hours FROM calculation_lines WHERE id=? AND version_id=?');
                $check->execute([(int)$existing,$version]);
                $adjusted=$check->fetch(PDO::FETCH_ASSOC);
                if(is_array($adjusted)&&($adjusted['calc_material_loss_percent']!==null||$adjusted['calc_extra_labor_hours']!==null)){
                    throw new DomainException('Bewerk eerst de correctie; bestaande gecorrigeerde regel is beveiligd.');
                }
            }
            $value=$exactUnitCost??number_format($unitCostCents/100,4,'.','');
            $storedQuantity=$exactQuantity??$quantity;
            // Existing mixed-cost lines must retain their other canonical components on edit.
            $costs=array_fill_keys(array_values(self::COST_COLUMNS),'0.0000');
            if(is_array($existingRow)){
                foreach(self::COST_COLUMNS as $column){
                    $costs[$column]=(string)$existingRow[$column];
                }
            }
            if ($costComponents===null && is_array($existingRow) && $existingRow['code']!==self::TYPES[$costType].':'.$lineId) {
                $oldType=array_search(substr($existingRow['code'],0,1),self::TYPES,true);
                $filled=array_keys(array_filter($costs,static fn(string $amount):bool=>bccomp($amount,'0',4)!==0));
                if ($filled!==[] && $filled!==[self::COST_COLUMNS[$oldType]]) {
                    throw new DomainException('Geef bij herindeling van een gemengde regel alle kostencomponenten op.');
                }
                $costs[self::COST_COLUMNS[$oldType]]='0.0000';
            }
            $costs[self::COST_COLUMNS[$costType]]=$value;
            if($costComponents!==null){foreach(self::COST_COLUMNS as $kind=>$column)$costs[$column]=$costComponents[$kind];}
            $code=self::TYPES[$costType].':'.$lineId;
            if ($existing!==false) {
                $q=$this->db->prepare('UPDATE calculation_lines SET code=?,description=?,quantity=?,unit=COALESCE(?,unit),labour_unit_cost=?,material_unit_cost=?,equipment_unit_cost=?,subcontracting_unit_cost=?,other_unit_cost=? WHERE id=? AND version_id=?');
                $q->execute([$code,trim($description),$storedQuantity,$unit,
                    $costs['labour_unit_cost'],$costs['material_unit_cost'],
                    $costs['equipment_unit_cost'],$costs['subcontracting_unit_cost'],
                    $costs['other_unit_cost'],(int)$existing,$version]);
            } else {
                $q=$this->db->prepare('SELECT COALESCE(MAX(sort_order),0)+1 FROM calculation_lines WHERE version_id=?');
                $q->execute([$version]);
                $sort=(int)$q->fetchColumn();
                $q=$this->db->prepare('INSERT INTO calculation_lines(version_id,parent_id,sort_order,line_type,code,description,unit,quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost) VALUES(?,NULL,?,?,?,?,?,?,?,?,?,?,?)');
                $q->execute([$version,$sort,'item',$code,trim($description),$unit,$storedQuantity,
                    $costs['labour_unit_cost'],$costs['material_unit_cost'],
                    $costs['equipment_unit_cost'],$costs['subcontracting_unit_cost'],
                    $costs['other_unit_cost']]);
            }
            $savedLineRowId=$existing!==false?(int)$existing:(int)$this->db->lastInsertId();
            if(getenv('OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED')==='enabled'){
                $lineRowId=$savedLineRowId;
                if($buildingElementId!==null){
                    $sourceWrite=$this->db->prepare('INSERT INTO office_calc_line_building_sources
                        (calculation_line_id,building_id,building_element_id,building_element_revision)
                        VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE building_id=VALUES(building_id),
                        building_element_id=VALUES(building_element_id),building_element_revision=VALUES(building_element_revision)');
                    $sourceWrite->execute([$lineRowId,$sourceBuildingId,$buildingElementId,$buildingElementRevision]);
                } elseif($existing===false){
                    // A new manually entered line has no building source.
                } else {
                    // Preserve the prior source on ordinary edits.
                }
            }
            if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'){
                $lineRowId=$savedLineRowId;
                $q=$this->db->prepare('UPDATE calculation_lines SET calc_labor_norm=?,calc_labor_hours=?,calc_labor_hourly_rate=?,calc_labor_driver=? WHERE id=? AND version_id=?');
                $q->execute([$labor['norm']??null,$labor['hours']??null,$labor['hourly_rate']??null,$labor['driver']??null,$lineRowId,$version]);
            }
            if($labor!==null&&getenv('OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED')==='enabled'){
                $lineRowId=$savedLineRowId;
                $q=$this->db->prepare('UPDATE calculation_lines SET calc_labor_rate_code=? WHERE id=? AND version_id=?');
                $q->execute([$labor['rate_code']!==''?$labor['rate_code']:null,$lineRowId,$version]);
            }
            if($quantityAdjustment!==null){
                $lineRowId=$savedLineRowId;
                $q=$this->db->prepare('UPDATE calculation_lines SET calc_net_quantity=?,calc_material_loss_percent=?,calc_extra_labor_hours=?,calc_quantity_source=?,calc_quantity_source_ref=? WHERE id=? AND version_id=?');
                $q->execute([
                    $quantityAdjustment['net_quantity'],
                    $quantityAdjustment['material_loss_percent']??null,
                    $quantityAdjustment['extra_labor_hours']??null,
                    'manual',
                    (is_array($existingRow)&&str_starts_with((string)($existingRow['calc_quantity_source_ref']??''),'building_element:'))?$existingRow['calc_quantity_source_ref']:null,
                    $lineRowId,$version
                ]);
            }
            if($elementSource!==null){
                $lineRowId=$savedLineRowId;
                $q=$this->db->prepare('UPDATE calculation_lines SET calc_quantity_source_ref=? WHERE id=? AND version_id=?');
                $q->execute(['building_element:'.$elementSource['id'].':'.$elementSource['revision'],$lineRowId,$version]);
            }
            if($priceSourcesEnabled){
                $lineRowId=$savedLineRowId;
                $preserve=false;
                if($priceSource===null&&is_array($existingRow)&&($existingRow['price_source_type']??'manual')==='article'){
                    $sameCode=(string)$existingRow['code']===$code;$samePrice=bccomp((string)$existingRow[self::COST_COLUMNS[$costType]],(string)$value,4)===0;
                    $preserve=$sameCode&&$samePrice&&($unit===null||(string)$existingRow['unit']===$unit);
                }
                if(!$preserve){
                    $source=$priceSource??['price_source_type'=>'manual','office_source_id'=>null,'source_reference'=>null,'source_supplier'=>null,'source_unit_price'=>null,'source_price_date'=>null,'source_document_id'=>null,'source_details'=>null];
                    $q=$this->db->prepare('UPDATE calculation_lines SET price_source_type=?,office_source_id=?,source_reference=?,source_supplier=?,source_unit_price=?,source_price_date=?,source_document_id=?,source_details=? WHERE id=? AND version_id=?');
                    $q->execute([$source['price_source_type'],$source['office_source_id'],$source['source_reference'],$source['source_supplier'],$source['source_unit_price'],$source['source_price_date'],$source['source_document_id'],$source['source_details'],$lineRowId,$version]);
                }
            }
            $this->refreshDirectCost($version);
            if($collaboration!==null)$collaboration->record($draftId,$actorId,$existing===false?'line_created':'line_saved',$reason,$before,$collaboration->state($draftId));
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }


    public function remove(int $draft,int $actor,string $lineId,string $expected,string $reason,callable $rights):void
    {
        if (getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')!=='enabled' ||
            getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED')!=='enabled' ||
            !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$lineId)) {
            throw new DomainException('Verwijderen is niet beschikbaar.');
        }
        $this->db->beginTransaction();
        try {
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.$lock);
            $q->execute([$draft]);
            if (!$q->fetchColumn()) throw new DomainException('Calculatie ontbreekt.');
            require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $audit=new OfficeCalcDraftCollaboration($this->db);
            $before=$audit->state($draft);
            $audit->expect($expected,$before);
            $version=$this->version($draft,false);
            $codes=array_map(static fn(string $prefix):string=>$prefix.':'.$lineId,self::TYPES);
            if (getenv('OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED')==='enabled') {
                $sources=$this->db->prepare('SELECT s.* FROM office_calc_line_building_sources s
                    JOIN calculation_lines l ON l.id=s.calculation_line_id WHERE l.version_id=? AND l.code IN (?,?,?,?,?)');
                $sources->execute([$version,...array_values($codes)]);
                $before['removed_building_sources']=$sources->fetchAll(PDO::FETCH_ASSOC);
            }
            $q=$this->db->prepare("DELETE FROM calculation_lines WHERE version_id=? AND line_type='item' AND code IN (?,?,?,?,?)");
            $q->execute([$version,...array_values($codes)]);
            if ($q->rowCount()!==1) throw new DomainException('De gekozen calculatieregel is niet uniek of ontbreekt.');
            $this->refreshDirectCost($version);
            $audit->record($draft,$actor,'line_deleted',$reason,$before,$audit->state($draft));
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function refreshDirectCost(int $version): void
    {
        $q=$this->db->prepare('SELECT COALESCE(SUM(quantity*(labour_unit_cost+material_unit_cost+equipment_unit_cost+subcontracting_unit_cost+other_unit_cost)),0) FROM calculation_lines WHERE version_id=?');
        $q->execute([$version]);
        $total=$q->fetchColumn();
        $q=$this->db->prepare('UPDATE calculation_versions SET direct_cost=? WHERE id=? AND status=?');
        $q->execute([(string)$total,$version,'draft']);
    }

    public static function recipeAvailable(): bool
    {
        foreach (['OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED'] as $flag) {
            if (getenv($flag) !== 'enabled') return false;
        }
        return true;
    }

    /** Apply one operator-priced montage and sealing recipe to a measured building total. */
    public function applyMontageRecipe(int $draft, int $actor, int $element, int $revision, array $input, callable $rights, ?string $expected): void
    {
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        require_once __DIR__.'/OfficeCalcRecipeSnapshot.php';
        if (!self::recipeAvailable()) throw new DomainException('Bouwdeelrecepten zijn nog niet beschikbaar.');
        $fields = [];
        foreach (['hours_factor','hourly_rate','seal_factor','seal_price'] as $key) {
            $value = is_string($input[$key] ?? null) ? str_replace(',', '.', trim($input[$key])) : '';
            if (!preg_match('/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,4})?$/D', $value) || bccomp($value,'0',4)<=0) {
                throw new DomainException('Vul voor beide regels een positieve norm en prijs in met maximaal vier decimalen.');
            }
            $fields[$key] = $value;
        }
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.$lock);
            $q->execute([$draft]);
            if (!$q->fetchColumn()) throw new DomainException('Calculatie ontbreekt.');
            require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $q=$this->db->prepare('SELECT e.building_id,e.quantity,e.unit,e.description,e.revision FROM office_building_elements e
                JOIN office_crm_deal_buildings b ON b.building_id=e.building_id JOIN office_calc_crm_drafts d ON d.opportunity_id=b.opportunity_id
                WHERE d.id=? AND e.id=? AND e.classification_code=? AND e.housing_type_id IS NULL'.$lock);
            $q->execute([$draft,$element,'31']);
            $source=$q->fetch(PDO::FETCH_ASSOC);
            if (!$source || (int)$source['revision']!==$revision) throw new DomainException('Het bouwdeel is gewijzigd of hoort niet meer bij deze deal. Open de calculatie opnieuw.');
            $collaboration=null;
            if (getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')==='enabled') {
                require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
                $collaboration=new OfficeCalcDraftCollaboration($this->db);
                $before=$collaboration->state($draft);
                $collaboration->expect($expected,$before);
            }
            $recipe=['code'=>'kozijn-montage-afdichting','version'=>1,'unit'=>$source['unit'],'lines'=>[
                ['code'=>'montage','description'=>'Montage · '.$source['description'],'unit'=>'uur','cost_type'=>'labor','per_unit'=>$fields['hours_factor'],'unit_cost'=>$fields['hourly_rate']],
                ['code'=>'afdichting','description'=>'Afdichting · '.$source['description'],'unit'=>'m','cost_type'=>'material','per_unit'=>$fields['seal_factor'],'unit_cost'=>$fields['seal_price']],
            ]];
            $snapshot=OfficeCalcRecipeSnapshot::expand($recipe,(string)$source['quantity'],$source['unit'],'building_element:'.$element.':'.$revision);
            $version=$this->version($draft,true);
            $prefix='recipe1-'.$element.'-';
            $q=$this->db->prepare('SELECT 1 FROM calculation_lines WHERE version_id=? AND SUBSTR(code,3) IN (?,?)');
            $q->execute([$version,$prefix.'montage',$prefix.'afdichting']);
            if ($q->fetchColumn()) throw new DomainException('Dit montagerecept is al in deze calculatie opgenomen.');
            $q=$this->db->prepare('SELECT COALESCE(MAX(sort_order),0) FROM calculation_lines WHERE version_id=?');
            $q->execute([$version]);
            $sort=(int)$q->fetchColumn();
            $insert=$this->db->prepare("INSERT INTO calculation_lines(version_id,parent_id,sort_order,line_type,code,description,unit,quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost) VALUES(?,NULL,?,'item',?,?,?,?,?,?,0,0,0)");
            $link=$this->db->prepare('INSERT INTO office_calc_line_building_sources(calculation_line_id,building_id,building_element_id,building_element_revision) VALUES(?,?,?,?)');
            foreach ($snapshot['lines'] as $line) {
                if (bccomp($line['quantity'],'0',4)<=0 || bccomp($line['quantity'],'1000000',4)>=0) throw new DomainException('De berekende hoeveelheid valt buiten het bereik van de werkbank.');
                $labor=$line['cost_type']==='labor';
                $insert->execute([$version,++$sort,self::TYPES[$line['cost_type']].':'.$prefix.$line['code'],$line['description'],$line['unit'],$line['quantity'],$labor?$line['unit_cost']:0,$labor?0:$line['unit_cost']]);
                $id=(int)$this->db->lastInsertId();
                $link->execute([$id,$source['building_id'],$element,$revision]);
                if ($labor && getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled') {
                    $q=$this->db->prepare("UPDATE calculation_lines SET calc_labor_norm=1,calc_labor_hours=?,calc_labor_hourly_rate=?,calc_labor_driver='hours' WHERE id=?");
                    $q->execute([$line['quantity'],$line['unit_cost'],$id]);
                }
            }
            $this->refreshDirectCost($version);
            if ($collaboration) $collaboration->record($draft,$actor,'line_saved','Montagerecept v1 · bouwdeel '.$element.' revisie '.$revision.' · '.json_encode($fields,JSON_THROW_ON_ERROR),$before,$collaboration->state($draft));
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function list(int $draftId,int $actorId,callable $canManageOpportunity): array
    {
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actorId,$draftId,$canManageOpportunity);
        $version=$this->version($draftId,false);
        if ($version===null) return [];
        $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? AND line_type=? ORDER BY sort_order,id');
        $q->execute([$version,'item']);
        $results=[];
        $sourceLookup=null;
        if(getenv('OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED')==='enabled'){
            $sourceLookup=$this->db->prepare('SELECT building_id,building_element_id,building_element_revision FROM office_calc_line_building_sources WHERE calculation_line_id=?');
        }
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $buildingSource=null;
            if($sourceLookup!==null){
                $sourceLookup->execute([(int)$row['id']]);
                $buildingSource=$sourceLookup->fetch(PDO::FETCH_ASSOC)?:null;
                $sourceLookup->closeCursor();
            }
            $code=(string)$row['code'];
            $prefix=substr($code,0,1);
            $type=array_search($prefix,self::TYPES,true);
            if ($type===false || substr($code,1,1)!==':') continue;
            $results[]=[
                'line_id'=>substr($code,2),
                'source_building_id'=>$buildingSource!==null?(int)$buildingSource['building_id']:null,
                'building_element_id'=>$buildingSource!==null?(int)$buildingSource['building_element_id']:null,
                'building_element_revision'=>$buildingSource!==null?(int)$buildingSource['building_element_revision']:null,
                'cost_type'=>$type,
                'description'=>$row['description'],
                'quantity'=>(int)$row['quantity'],
                'quantity_decimal'=>(string)$row['quantity'],
                'net_quantity_decimal'=>(string)($row['calc_net_quantity']??$row['quantity']),
                'material_loss_percent'=>isset($row['calc_material_loss_percent'])?(string)$row['calc_material_loss_percent']:null,
                'labor_norm'=>getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'&&isset($row['calc_labor_norm'])?(string)$row['calc_labor_norm']:null,
                'labor_hours'=>getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'&&isset($row['calc_labor_hours'])?(string)$row['calc_labor_hours']:null,
                'labor_hourly_rate'=>getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'&&isset($row['calc_labor_hourly_rate'])?(string)$row['calc_labor_hourly_rate']:null,
                'labor_driver'=>getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'&&isset($row['calc_labor_driver'])?(string)$row['calc_labor_driver']:null,
                'labor_rate_code'=>getenv('OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED')==='enabled'&&isset($row['calc_labor_rate_code'])?(string)$row['calc_labor_rate_code']:null,
                'extra_labor_hours'=>isset($row['calc_extra_labor_hours'])?(string)$row['calc_extra_labor_hours']:null,
                'cost_components'=>[
                    'labor'=>(string)$row['labour_unit_cost'],
                    'material'=>(string)$row['material_unit_cost'],
                    'equipment'=>(string)$row['equipment_unit_cost'],
                    'subcontract'=>(string)$row['subcontracting_unit_cost'],
                    'other'=>(string)$row['other_unit_cost'],
                ],
                'unit_cost_decimal'=>(string)$row[self::COST_COLUMNS[$type]],
                'unit'=>(string)($row['unit']??''),
                'price_source_type'=>(string)($row['price_source_type']??'manual'),
                'source_supplier'=>(string)($row['source_supplier']??''),
                'source_reference'=>(string)($row['source_reference']??''),
                'source_details'=>(string)($row['source_details']??''),
                'unit_cost_cents'=>(int)round((float)$row[self::COST_COLUMNS[$type]]*100),
                'quantity_source_ref'=>(string)($row['calc_quantity_source_ref']??''),
                'activity_ref'=>null,
            ];
        }
        return $results;
    }
}
