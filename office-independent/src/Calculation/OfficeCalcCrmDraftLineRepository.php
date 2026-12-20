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
        require_once __DIR__.'/OfficeCalcVersionSelection.php';
        $row=OfficeCalcVersionSelection::current($this->db,(int)$calc['id']);
        if (!is_array($row)) {
            if (!$create) return null;
            $insert=$this->db->prepare('INSERT INTO calculation_versions(calculation_id,version_no,status) VALUES(?,1,?)');
            OfficeCalcVersionSelection::initialNumber($this->db,(int)$calc['id']);
            $insert->execute([(int)$calc['id'],'draft']);
            return (int)$this->db->lastInsertId();
        }
        if ($row['status']!=='draft') throw new DomainException('Calc version is locked');
        return (int)$row['id'];
    }

    public function save(int $draftId,int $actorId,string $lineId,string $costType,
        string $description,int $quantity,int $unitCostCents,?string $activityRef,
        callable $canManageOpportunity,?string $expectedRevision=null,string $reason='Calculatieregel gewijzigd',?string $exactQuantity=null,?string $exactUnitCost=null,?string $unit=null,?array $priceSource=null,?array $quantityAdjustment=null,?array $labor=null,?array $costComponents=null,?int $buildingElementId=null,?int $buildingElementRevision=null,?int $sourceBuildingId=null,?\Closure $afterSave=null,?int $newHeadingId=null,?array $componentAdjustment=null): void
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
            if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')!=='enabled'||($costType!=='labor'&&$costComponents===null)||$exactQuantity===null||$exactUnitCost===null)throw new DomainException('Arbeidsnormopslag niet beschikbaar.');
            require_once __DIR__.'/OfficeCalcLaborNorm.php';
            $computed=OfficeCalcLaborNorm::calculate($exactQuantity,(string)($labor['driver']??''),(string)($labor['input']??''),(string)($labor['hourly_rate']??''));
            if(bccomp($computed['labor_unit_cost'],$costComponents['labor']??$exactUnitCost,4)!==0)throw new DomainException('Arbeidskosten komen niet overeen met de normberekening.');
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
            require_once __DIR__.'/OfficeCalcUnitCatalog.php';
            if($unit!==null&&$priceSource===null&&$buildingElementId===null&&!str_starts_with($lineId,'rcp-'))
                (new OfficeCalcUnitCatalog($this->db))->assertManualChoice($unit,is_array($existingRow)?(string)$existingRow['unit']:null);
            if ($existing === false && str_starts_with($lineId, 'rcp-')) throw new DomainException('Gebruik de receptbediening om een receptregel toe te voegen.');
            $existingRecipe = is_array($existingRow) ? self::recipeMetadata($existingRow) : null;
            if(isset($existingRecipe['glass_origin']))throw new DomainException('Wijzig glasposities via de vrijgegeven glasbron.');
            require_once __DIR__.'/OfficeCalcMeasuredConversion.php';
            $priorDetails=is_array($existingRow)?json_decode((string)($existingRow['source_details']??''),true):null;
            if(is_array($priorDetails)&&array_key_exists(OfficeCalcMeasuredConversion::KEY,$priorDetails)){
                if(!OfficeCalcMeasuredConversion::enabled()||$exactQuantity===null||$unit!==(string)$existingRow['unit']
                    ||bccomp($exactQuantity,(string)$existingRow['quantity'],4)!==0||$priceSource!==null||$componentAdjustment!==null
                    ||($quantityAdjustment['material_loss_percent']??null)!==null||($quantityAdjustment['extra_labor_hours']??null)!==null
                    ||(string)$existingRow['code']!==self::TYPES[$costType].':'.$lineId)
                    throw new DomainException('Wijzig de beoordeelde maatvoering niet via vrije invoer. Maak een afzonderlijke gecontroleerde scopewijziging.');
            }
            require_once __DIR__.'/OfficeCalcComponentAdjustments.php';
            $oldComponentAdjustment=is_array($existingRow)?OfficeCalcComponentAdjustments::read($existingRow):null;
            if($oldComponentAdjustment!==null&&$componentAdjustment===null)
                throw new DomainException('Bewerk deze componentcorrectie via het werkblad; bronwaarden mogen niet stil verdwijnen.');
            if($componentAdjustment!==null){
                $oldDetails=is_array($existingRow)?json_decode((string)($existingRow['source_details']??''),true):[];
                require_once __DIR__.'/OfficeCalcLineRules.php';
                if(!OfficeCalcComponentAdjustments::enabled()||$costComponents===null||$priceSource!==null
                    ||$exactQuantity===null||$unit===null||trim($unit)===''||$buildingElementId!==null
                    ||$existingRecipe!==null||str_starts_with($lineId,'rcp-')
                    ||($quantityAdjustment['material_loss_percent']??null)!==null||($quantityAdjustment['extra_labor_hours']??null)!==null
                    ||(is_array($existingRow)&&(
                        ($existingRow['price_source_type']??'manual')!=='manual'
                        ||trim((string)($existingRow['calc_quantity_source_ref']??''))!==''
                        ||($existingRow['calc_material_loss_percent']??null)!==null||($existingRow['calc_extra_labor_hours']??null)!==null
                        ||(string)$existingRow['unit']!==$unit||OfficeCalcLineRules::metadata($existingRow)['type']!=='normal'
                        ||(is_array($oldDetails)&&array_diff(array_keys($oldDetails),[OfficeCalcComponentAdjustments::KEY,OfficeCalcLineRules::KEY,'_office_external_source_v1'])!==[])
                    )))
                    throw new DomainException('Componentcorrecties zijn alleen beschikbaar op normale handmatige regels zonder gekoppelde bron.');
                if(is_array($existingRow)&&getenv('OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED')==='enabled'){
                    $linked=$this->db->prepare('SELECT 1 FROM office_calc_line_building_sources WHERE calculation_line_id=?');
                    $linked->execute([(int)$existing]);
                    if($linked->fetchColumn())throw new DomainException('Bewerk de gekoppelde bouwdeelbron via het recept.');
                }
            }
            if (is_array($existingRecipe['input']['dwelling_application'] ?? null))
                throw new DomainException('Deze regel hoort bij concrete woningen. Bewerk aantallen, prijzen en afwijkingen via het woningrecept.');
            if ($existingRecipe !== null && ((string)$existingRow['code'] !== self::TYPES[$costType].':'.$lineId
                || ($unit !== null && $unit !== (string)$existingRow['unit'])))
                throw new DomainException('Wijzig de kostensoort of eenheid via Recept bewerken en herberekenen.');
            if ($existingRecipe !== null && $adjustmentEnabled && $quantityAdjustment === null
                && ($existingRow['calc_material_loss_percent'] ?? null) === null
                && ($existingRow['calc_extra_labor_hours'] ?? null) === null) {
                $quantityAdjustment = ['net_quantity' => $exactQuantity ?? (string)$quantity,
                    'material_loss_percent' => null, 'extra_labor_hours' => null];
            }
            if ($labor === null && is_array($existingRow) && isset($existingRow['calc_labor_driver'])) {
                $nextLaborCost=$costComponents['labor']??($costType==='labor'
                    ?($exactUnitCost??number_format($unitCostCents/100,4,'.',''))
                    :(string)$existingRow['labour_unit_cost']);
                if (bccomp((string)$existingRow['quantity'], $exactQuantity ?? (string)$quantity, 4) !== 0
                    || bccomp((string)$existingRow['labour_unit_cost'],$nextLaborCost,4) !== 0)
                    throw new DomainException('Bewerk de arbeidsnorm of uren samen met de hoeveelheid en het tarief.');
                $labor = ['norm' => $existingRow['calc_labor_norm'], 'hours' => $existingRow['calc_labor_hours'],
                    'hourly_rate' => $existingRow['calc_labor_hourly_rate'], 'driver' => $existingRow['calc_labor_driver'],
                    'rate_code' => (string)($existingRow['calc_labor_rate_code'] ?? '')];
            }
            if ($existingRecipe !== null && $costType !== 'labor' && $labor !== null)
                throw new DomainException('Neem arbeidsnormen voor dit recept op in de bestaande receptbediening.');
            if ($existingRecipe !== null && $costType === 'labor' && $labor !== null) {
                // Recipe labor is stored in hours at its reviewed hourly rate. The
                // grid's bidirectional norm control may supply a different total;
                // normalize it before writing rather than changing the price per hour.
                $exactQuantity = (string)$labor['hours'];
                $exactUnitCost = (string)$labor['hourly_rate'];
                if (bccomp($exactQuantity, '0', 4) <= 0 || bccomp($exactQuantity, '1000000', 4) >= 0)
                    throw new DomainException('Gebruik het receptformulier om een arbeidsregel zonder uren te verwijderen.');
                $labor['norm'] = '1.0000';
                $labor['driver'] = 'hours';
                if ($costComponents !== null) $costComponents['labor'] = $exactUnitCost;
                if ($quantityAdjustment !== null) $quantityAdjustment['net_quantity'] = $exactQuantity;
            }
            if ($existingRecipe !== null && bccomp((string)$existingRow['quantity'], $exactQuantity ?? (string)$quantity, 4) !== 0) {
                $recipeLineKey=substr((string)$existingRow['code'],strlen('X:rcp-'.$existingRecipe['instance_id'].'-'));
                foreach($existingRecipe['input']['lines'] as $dependent) {
                    if(($dependent['basis']??'')==='line' && ($dependent['parent_line_key']??'')===$recipeLineKey)
                        throw new DomainException('Deze hoeveelheid stuurt andere receptregels aan. Wijzig haar via Recept bewerken en herberekenen.');
                }
            }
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
            if($newHeadingId!==null){
                foreach(['OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED','OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)
                    if(getenv($flag)!=='enabled')throw new DomainException('Paragraafinvoer is nog niet beschikbaar.');
                if($existing!==false)throw new DomainException('Verplaats een bestaande regel via de paragraafindeling.');
                require_once __DIR__.'/OfficeCalcHeadingRepository.php';
                (new OfficeCalcHeadingRepository($this->db))->assign($version,$newHeadingId,$savedLineRowId);
            }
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
            if (is_array($existingRow) && self::recipeMetadata($existingRow) !== null) {
                $this->preserveRecipeOverride($version, $existingRow, $savedLineRowId, $costType, trim($description),
                    (string)$storedQuantity, $unit ?? (string)$existingRow['unit'], (string)$value, $priceSource, $costs, $actorId);
            }
            if (is_array($existingRow)) $this->preserveLineProperties($version, $savedLineRowId, $existingRow, true);
            if($componentAdjustment!==null){
                $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE id=? AND version_id=?');
                $q->execute([$savedLineRowId,$version]);$saved=$q->fetch(PDO::FETCH_ASSOC);
                if(!$saved)throw new DomainException('Calculatieregel ontbreekt.');
                $details=json_decode((string)($saved['source_details']??''),true)?:[];
                unset($details[OfficeCalcComponentAdjustments::KEY]);
                if($componentAdjustment!==[])$details[OfficeCalcComponentAdjustments::KEY]=$componentAdjustment;
                $saved['source_details']=json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                if($componentAdjustment!==[]&&OfficeCalcComponentAdjustments::read($saved)!==$componentAdjustment)
                    throw new DomainException('Componentcorrectie sluit niet aan op de opgeslagen regel.');
                $this->db->prepare('UPDATE calculation_lines SET source_details=? WHERE id=? AND version_id=?')
                    ->execute([$details===[]?null:$saved['source_details'],$savedLineRowId,$version]);
            }
            $this->refreshDirectCost($version);
            if($collaboration!==null)$collaboration->record($draftId,$actorId,$existing===false?'line_created':'line_saved',$reason,$before,$collaboration->state($draftId));
            // Trusted application callback only; shares this PDO transaction.
            // Any review/audit failure must roll back the canonical edit too.
            if ($afterSave !== null) $afterSave($this->db, $savedLineRowId, $version);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }


    /** Convert a single existing, explicitly confirmed, document-linked draft row.
     * This is not a new quantity source or a change to the building register. */
    public function saveMeasuredConversion(int $draft,int $actor,string $lineId,string $basis,string $proposalHash,
        string $expected,callable $rights,\Brebo\Office\Documents\OfficeBuildingDocumentTakeoff $takeoff):void
    {
        require_once __DIR__.'/OfficeCalcMeasuredConversion.php';
        require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        require_once __DIR__.'/OfficeCalcLineRules.php';
        if(!OfficeCalcMeasuredConversion::enabled()||$this->db->inTransaction()
            ||!preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$lineId)||!preg_match('/^[a-f0-9]{64}$/D',$proposalHash))
            throw new DomainException('Bevestigde maatvoeringomzetting is niet beschikbaar.');
        $this->db->beginTransaction();
        try{
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.$suffix);
            $q->execute([$draft]);if(!$q->fetchColumn())throw new DomainException('Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $audit=new OfficeCalcDraftCollaboration($this->db);
            $before=$audit->state($draft);$audit->expect($expected,$before);
            $version=$this->version($draft,false);
            if($version===null)throw new DomainException('Calculatieversie ontbreekt.');
            $q=$this->db->prepare('SELECT status FROM calculation_versions WHERE id=?'.$suffix);
            $q->execute([$version]);if($q->fetchColumn()!=='draft')throw new DomainException('Calculatieversie is vergrendeld.');
            $lines=array_values(array_filter($this->list($draft,$actor,$rights),static fn(array $line):bool=>$line['line_id']===$lineId));
            if(count($lines)!==1)throw new DomainException('De calculatieregel ontbreekt of is niet uniek.');
            $line=$lines[0];
            $codes=array_map(static fn(string $prefix):string=>$prefix.':'.$lineId,array_values(self::TYPES));
            $q=$this->db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' AND code IN (?,?,?,?,?)".$suffix);
            $q->execute([$version,...$codes]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)!==1)throw new DomainException('De calculatieregel ontbreekt of is niet uniek.');
            $row=$rows[0];
            $beforeRows=array_values(array_filter($before['lines'],static fn(array $prior):bool=>(string)$prior['id']===(string)$row['id']));
            if(count($beforeRows)!==1||$beforeRows[0]!==$row)throw new DomainException('De calculatieregel is intussen gewijzigd.');
            $q=$this->db->prepare('SELECT building_id,building_element_id,building_element_revision FROM office_calc_line_building_sources WHERE calculation_line_id=?'.$suffix);
            $q->execute([$row['id']]);$source=$q->fetch(PDO::FETCH_ASSOC);
            if(!$source||(int)$source['building_id']!==$line['source_building_id']
                ||(int)$source['building_element_id']!==$line['building_element_id']
                ||(int)$source['building_element_revision']!==$line['building_element_revision'])
                throw new DomainException('De gekoppelde bouwdeelbron is gewijzigd.');
            $details=($row['source_details']??'')===''||$row['source_details']===null?[]:json_decode($row['source_details'],true,64,JSON_THROW_ON_ERROR);
            if(!is_array($details)||array_diff(array_keys($details),[OfficeCalcLineRules::KEY,'_office_external_source_v1'])!==[]
                ||bccomp($line['net_quantity_decimal'],$line['quantity_decimal'],4)!==0)
                throw new DomainException('De bestaande bron of nettohoeveelheid vraagt afzonderlijke beoordeling.');
            $proposal=OfficeCalcMeasuredConversion::forLine($this->db,$takeoff,$actor,$draft,$line,$basis,true);
            if(!hash_equals(OfficeCalcMeasuredConversion::proposalHash($proposal),$proposalHash))
                throw new DomainException('Het omrekenvoorstel is gewijzigd. Open een nieuw voorstel.');
            $labor=$proposal['labor'];
            if($labor===null && (($row['calc_labor_hours']??null)!==null||($row['calc_labor_norm']??null)!==null||($row['calc_labor_hourly_rate']??null)!==null))
                throw new DomainException('Onvolledige bestaande arbeidsgrondslag.');
            if($labor!==null&&getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')!=='enabled')
                throw new DomainException('Arbeidsnormopslag is niet vrijgegeven.');
            // Store only conversion evidence necessary for the Calc revision.
            // Document bytes, dimensions and document access remain with the reviewed source.
            $details[OfficeCalcMeasuredConversion::KEY]=[
                'basis'=>$basis,'original_quantity'=>$proposal['original_quantity'],'unit'=>$proposal['unit'],
                'quantity'=>$proposal['quantity'],'element_revision'=>$proposal['element_revision'],
                'proposal_hash'=>$proposalHash,'actor_id'=>$actor,'converted_at'=>gmdate('c')];
            if(isset($details[OfficeCalcLineRules::KEY])){
                $details[OfficeCalcLineRules::KEY]['reviewed']=false;
                $details[OfficeCalcLineRules::KEY]['reviewed_by']=null;
                $details[OfficeCalcLineRules::KEY]['reviewed_at']=null;
            }
            $costs=$proposal['components'];
            $sql='UPDATE calculation_lines SET unit=?,quantity=?,calc_net_quantity=?,labour_unit_cost=?,material_unit_cost=?,equipment_unit_cost=?,subcontracting_unit_cost=?,other_unit_cost=?,source_details=?';
            $params=[$proposal['unit'],$proposal['quantity'],$proposal['quantity'],$costs['labor'],$costs['material'],$costs['equipment'],$costs['subcontract'],$costs['other'],json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
            if($labor!==null){
                $sql.=',calc_labor_norm=?,calc_labor_hours=?,calc_labor_hourly_rate=?,calc_labor_driver=?';
                array_push($params,$labor['norm'],$labor['hours'],$labor['hourly_rate'],$labor['driver']);
            }
            $q=$this->db->prepare($sql.' WHERE id=? AND version_id=?');
            $q->execute([...$params,$row['id'],$version]);if($q->rowCount()!==1)throw new DomainException('Omrekening is niet opgeslagen.');
            $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE id=? AND version_id=?'.$suffix);
            $q->execute([$row['id'],$version]);$saved=$q->fetch(PDO::FETCH_ASSOC);
            if(!$saved)throw new DomainException('Omgerekende calculatieregel ontbreekt.');
            $old=OfficeCalcLineRules::project($row);$new=OfficeCalcLineRules::project($saved);
            foreach(['component_totals','direct_total','vat_total'] as $field)
                if($old[$field]!==$new[$field])throw new DomainException('Omrekening wijzigt de vastgelegde kosten.');
            if($labor!==null&&($saved['calc_labor_hours']!==$row['calc_labor_hours']||$saved['calc_labor_hourly_rate']!==$row['calc_labor_hourly_rate']))
                throw new DomainException('Omrekening wijzigt de vastgelegde uren of het tarief.');
            $this->refreshDirectCost($version);
            $audit->record($draft,$actor,'line_saved','Bevestigde maatvoeringomzetting '.$proposal['original_quantity'].' st naar '.$proposal['quantity'].' '.$proposal['unit'].'; bouwdeelrevisie '.$proposal['element_revision'],$before,$audit->state($draft));
            $this->db->commit();
        }catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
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
            $selected=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? AND code IN (?,?,?,?,?)');
            $selected->execute([$version,...array_values($codes)]);
            $removedRows=$selected->fetchAll(PDO::FETCH_ASSOC);
            if(count($removedRows)===1 && ($recipeMetadata=self::recipeMetadata($removedRows[0]))!==null){
                if(isset($recipeMetadata['glass_origin']))throw new DomainException('Een glasbron kan niet gedeeltelijk worden verwijderd.');
                if(is_array($recipeMetadata['input']['dwelling_application']??null))
                    throw new DomainException('Verwijder een woningreceptregel via Recept bewerken en controleer de woningafwijkingen.');
                $recipeLineKey=substr((string)$removedRows[0]['code'],strlen('X:rcp-'.$recipeMetadata['instance_id'].'-'));
                foreach($recipeMetadata['input']['lines'] as $dependent){
                    if(($dependent['basis']??'')==='line' && ($dependent['parent_line_key']??'')===$recipeLineKey)
                        throw new DomainException('Andere receptregels gebruiken deze bronregel. Pas eerst de afhankelijkheden aan via Recept bewerken.');
                }
            }
            if (getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')==='enabled') {
                foreach ($removedRows as $removed) $this->db->prepare('DELETE FROM office_calc_heading_line_links WHERE calculation_line_id=?')->execute([$removed['id']]);
            }
            if (getenv('OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED')==='enabled') {
                $sources=$this->db->prepare('SELECT s.* FROM office_calc_line_building_sources s
                    JOIN calculation_lines l ON l.id=s.calculation_line_id WHERE l.version_id=? AND l.code IN (?,?,?,?,?)');
                $sources->execute([$version,...array_values($codes)]);
                $before['removed_building_sources']=$sources->fetchAll(PDO::FETCH_ASSOC);
                foreach ($removedRows as $removed) $this->db->prepare('DELETE FROM office_calc_line_building_sources WHERE calculation_line_id=?')->execute([$removed['id']]);
            }
            $q=$this->db->prepare("DELETE FROM calculation_lines WHERE version_id=? AND line_type='item' AND code IN (?,?,?,?,?)");
            $q->execute([$version,...array_values($codes)]);
            if ($q->rowCount()!==1) throw new DomainException('De gekozen calculatieregel is niet uniek of ontbreekt.');
            $metadata=count($removedRows)===1?self::recipeMetadata($removedRows[0]):null;
            if ($metadata!==null) {
                $instance=$metadata['instance_id'];
                $key=substr((string)$removedRows[0]['code'],strlen('X:rcp-'.$instance.'-'));
                $metadata['input']['lines']=array_values(array_filter($metadata['input']['lines'],static fn(array $line):bool=>($line['key']??'')!==$key));
                unset($metadata['price_snapshots'][$key],$metadata['rate_snapshots'][$key],$metadata['snapshot_hash']);
                $metadata['reviewed_by']=$actor;$metadata['reviewed_at']=gmdate('c');
                $metadata['snapshot_hash']=hash('sha256',json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                $this->writeRecipeMetadata($version,$instance,$metadata);
            }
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
        require_once __DIR__.'/OfficeCalcLineRules.php';
        $q=$this->db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' ORDER BY sort_order,id");
        $q->execute([$version]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $total=OfficeCalcLineRules::summarize($rows)['direct_total'];
        $this->validateDistributions($version,$rows);
        $q=$this->db->prepare('UPDATE calculation_versions SET direct_cost=? WHERE id=? AND status=?');
        $q->execute([(string)$total,$version,'draft']);
        require_once __DIR__.'/OfficeCalcCommercialRepository.php';
        if (OfficeCalcCommercialRepository::available()) (new OfficeCalcCommercialRepository($this->db))->refreshVersion($version);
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

    /** Standard recipe templates belong to the package and do not require a building link. */
    public static function recipesAvailable(): bool
    {
        foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag) !== 'enabled') return false;
        return true;
    }

    public static function linkedRecipesAvailable(): bool
    {
        // Building linkage and material price lookup are independent capabilities.
        // Manual prices remain valid when the optional catalogue adapter is off.
        return self::recipeAvailable() && self::recipesAvailable();
    }

    /** One transaction owns recipe expansion, immutable price snapshots, canonical rows and audit. */
    public function saveBuildingRecipe(int $draft, int $actor, int $element, int $revision, array $input,
        callable $rights, ?string $expected, ?OfficeCalcDraftMaterialSource $materials = null, ?\Closure $afterSave = null): string
    {
        if($this->db->inTransaction())throw new DomainException('Een eigen calculatietransactie is vereist.');
        $this->db->beginTransaction();
        try{
            $instance=$this->saveBuildingRecipeInTransaction($draft,$actor,$element,$revision,$input,$rights,$expected,$materials,$afterSave);
            $this->db->commit();return $instance;
        }catch(Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
    }

    /** Apply one verified glass position through the canonical recipe transaction. */
    public function applyGlassPosition(int $draft,int $actor,array $request,callable $rights,?string $expected,
        ?OfficeCalcDraftMaterialSource $materials=null): string
    {
        require_once __DIR__.'/OfficeCalcGlassHandoff.php';
        require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
        if(!self::linkedRecipesAvailable()||$this->db->inTransaction()||($request['confirmed']??null)!=='1')
            throw new DomainException('Bevestig de glasbron en scope voordat u deze overneemt.');
        $this->db->beginTransaction();
        try{
            $batch=OfficeCalcGlassHandoff::forDraft($actor,$draft,new OfficeCalcDraftCollaboration($this->db));
            $id=filter_var($request['position_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($batch===null||$id===false||!isset($batch['positions'][$id])
                ||($request['batch_sha256']??null)!==$batch['sha256'])
                throw new DomainException('Glasbron ontbreekt of gewijzigd; open de bron opnieuw.');
            $instance=$this->writeGlassPosition($draft,$actor,$batch,$id,$request,$rights,$expected,$materials);
            $this->db->commit();return $instance;
        }catch(Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();throw $error;
        }
    }

    /** Only the private validated source path may call this method. */
    private function writeGlassPosition(int $draft,int $actor,array $batch,int $id,array $request,callable $rights,
        ?string $expected,?OfficeCalcDraftMaterialSource $materials): string
    {
        $position=$batch['positions'][$id];$selected=null;
        if($position['scope']!=='install'){
            $choice=$request['material_choice']??null;
            if($materials===null||!is_string($choice)||!preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D',$choice,$m))
                throw new DomainException('Kies een overeenkomende actuele glasprijs.');
            $selected=$materials->choose((string)$actor,(int)$m[1],(int)$m[2],$batch['price_date'],OfficeCalcGlassHandoff::materialQuantity($position));
        }
        $rate=is_string($request['rate_code']??null)?$request['rate_code']:'';
        $input=OfficeCalcGlassHandoff::recipe($position,$selected,$rate);
        $origin=['batch_sha256'=>$batch['sha256'],'price_date'=>$batch['price_date'],'position'=>$position,'rate_code'=>$rate];
        return $this->saveBuildingRecipeInTransaction($draft,$actor,$position['target_element_id'],$position['target_element_revision'],
            $input,$rights,$expected,$materials,null,null,$origin);
    }

    /** Every member is written through the existing canonical recipe writer. Nothing commits until all members pass. */
    public function applyApprovedHousingPackage(int $draft,int $actor,array $request,callable $rights,?string $expected,
        ?OfficeCalcDraftMaterialSource $materials=null): array
    {
        require_once __DIR__.'/OfficeCalcApprovedRecipeLibrary.php';
        require_once __DIR__.'/OfficeCalcApprovedReferenceReader.php';
        require_once __DIR__.'/OfficeCalcDwellingSource.php';
        require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        if(!self::linkedRecipesAvailable()||!OfficeCalcDwellingSource::available()||$this->db->inTransaction()
            ||($request['complete']??null)!=='1'||($request['confirmed']??null)!=='1')
            throw new DomainException('Bevestig het volledige woningtypepakket; er is niets opgeslagen.');
        $selector=$request['selector']??null;$hash=$request['package_hash']??null;
        $building=filter_var($request['target_building_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $type=filter_var($request['target_housing_type_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $ids=$request['dwelling_ids']??null;$members=$request['members']??null;
        if(!is_string($selector)||!is_string($hash)||!is_int($building)||!is_int($type)
            ||!is_array($ids)||count($ids)<1||count($ids)>100||!is_array($members))
            throw new DomainException('Kies een doelwoningtype, één tot honderd concrete woningen en alle pakketonderdelen.');
        $objects=[];
        foreach($ids as $raw){
            $id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!is_int($id)||isset($objects[$id]))throw new DomainException('Kies unieke geldige woningen.');
            $objects[$id]=['selected'=>'1'];
        }
        $this->db->beginTransaction();
        try{
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.$lock);$q->execute([$draft]);
            if(!$q->fetchColumn())throw new DomainException('Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $audit=new OfficeCalcDraftCollaboration($this->db);
            $audit->expect($expected,$audit->state($draft));
            $point=(new OfficeCalcApprovedReferenceReader($this->db))->read($draft,$actor,$rights,$selector);
            $package=OfficeCalcApprovedRecipeLibrary::selectHousingPackage($point,$hash);
            if($package['blockers']!==[]||count($members)!==count($package['recipes']))
                throw new DomainException('Het volledige woningtypepakket kan nog niet veilig worden overgenomen.');
            $application=bin2hex(random_bytes(12));$instances=[];
            $origin=['package_hash'=>$hash,'application_id'=>$application,'source_building_id'=>$package['source_building_id'],
                'source_housing_type_id'=>$package['source_housing_type_id'],'target_building_id'=>$building,'target_housing_type_id'=>$type,
                'member_count'=>count($package['recipes']),'applied_by'=>$actor,'applied_at'=>gmdate('c')];
            foreach($package['recipes'] as $recipe){
                $member=$members[$recipe['instance_id']]??null;
                if(!is_array($member)||!is_string($member['element']??null)
                    ||!preg_match('/^([1-9][0-9]{0,17}):([1-9][0-9]{0,8}):([a-f0-9]{64})$/D',$member['element'],$match)
                    ||!is_array($member['prices']??null)||count($member['prices'])!==count($recipe['lines']))
                    throw new DomainException('Kies voor elk recept een nieuw bouwdeel en alle nieuwe prijzen.');
                $element=(int)$match[1];$revision=(int)$match[2];
                $input=OfficeCalcApprovedRecipeLibrary::editorInput($recipe);
                $input['library_origin']['confirmed']='1';
                $input['width_m']=is_string($member['width_m']??null)?$member['width_m']:'';
                $input['height_m']=is_string($member['height_m']??null)?$member['height_m']:'';
                $input['dwelling_application']=['mode'=>'selection','source_hash'=>$match[3],
                    'quantity_per_dwelling'=>OfficeCalcBuildingRecipe::number($member['quantity_per_dwelling']??null,'hoeveelheid per woning'),
                    'objects'=>$objects];
                foreach($input['lines'] as &$line){
                    $price=$member['prices'][$line['key']]??null;
                    if(!is_array($price)||!is_string($price['source']??null))throw new DomainException('Kies voor iedere regel een actuele prijsbron.');
                    if($price['source']==='manual'){
                        $line['unit_cost']=OfficeCalcBuildingRecipe::number($price['manual']??null,'nieuwe handmatige eenheidsprijs');
                    }elseif(preg_match('/^article:([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D',$price['source'],$p)
                        &&$line['cost_type']==='material'&&$line['price_basis']==='consumption_unit'){
                        $line['supplier_article_id']=$p[1];$line['price_id']=$p[2];
                    }elseif(preg_match('/^rate:([A-Z][A-Z0-9_-]{0,15})$/D',$price['source'],$p)&&$line['cost_type']==='labor'){
                        $line['rate_code']=$p[1];
                    }else throw new DomainException('De gekozen prijsbron hoort niet bij de receptregel.');
                }
                unset($line);
                $instances[]=$this->saveBuildingRecipeInTransaction($draft,$actor,$element,$revision,$input,$rights,
                    $audit->token($audit->state($draft)),$materials,null,$origin);
            }
            $this->db->commit();
            return ['application_id'=>$application,'instances'=>$instances];
        }catch(Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
    }

    private function saveBuildingRecipeInTransaction(int $draft, int $actor, int $element, int $revision, array $input,
        callable $rights, ?string $expected, ?OfficeCalcDraftMaterialSource $materials, ?\Closure $afterSave,
        ?array $packageOrigin=null,?array $glassOrigin=null): string
    {
        require_once __DIR__.'/OfficeCalcBuildingRecipe.php';
        require_once __DIR__.'/OfficeCalcLineRules.php';
        require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        $unbound = $element === 0 && $revision === 0;
        if (!self::recipesAvailable() || $draft < 1 || $actor < 1
            || (($element === 0) !== ($revision === 0))
            || (!$unbound && !self::linkedRecipesAvailable()) || !$this->db->inTransaction())
            throw new DomainException('Recepten zijn niet beschikbaar of de bronkoppeling is ongeldig.');
        require_once __DIR__.'/OfficeCalcStandardRecipeCatalog.php';
        $templateCode = is_string($input['template_code'] ?? null) ? trim($input['template_code']) : '';
        $templateOrigin = $templateCode !== '' ? OfficeCalcStandardRecipeCatalog::origin($templateCode) : null;
        if ($unbound && $templateOrigin === null)
            throw new DomainException('Kies eerst een standaardrecept uit de meegeleverde bibliotheek.');
        $instance = $input['recipe_instance_id'] ?? '';
        if (!is_string($instance) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $instance)) throw new DomainException('Ongeldig receptnummer.');
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $q = $this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.$lock);
            $q->execute([$draft]);
            if (!$q->fetchColumn()) throw new DomainException('Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
            $audit = new OfficeCalcDraftCollaboration($this->db);
            $before = $audit->state($draft);
            $audit->expect($expected, $before);
            $version = $this->version($draft, true);
            if ($unbound) {
                $source = OfficeCalcStandardRecipeCatalog::source($templateCode);
            } else {
                $q = $this->db->prepare('SELECT e.* FROM office_building_elements e
                    JOIN office_crm_deal_buildings b ON b.building_id=e.building_id
                    JOIN office_calc_crm_drafts d ON d.opportunity_id=b.opportunity_id
                    LEFT JOIN office_housing_types h ON h.id=e.housing_type_id AND h.building_id=e.building_id
                    WHERE d.id=? AND e.id=? AND (e.housing_type_id IS NULL OR h.id IS NOT NULL)'.$lock);
                $q->execute([$draft, $element]);
                $source = $q->fetch(PDO::FETCH_ASSOC);
                if (!$source || (int)$source['revision'] !== $revision)
                    throw new DomainException('Het bouwdeel is gewijzigd of hoort niet meer bij deze Deal. Open de calculatie opnieuw.');
                $source = ['id' => (int)$source['id'], 'building_id' => (int)$source['building_id'], 'revision' => (int)$source['revision'],
                    'housing_type_id' => $source['housing_type_id'] === null ? null : (int)$source['housing_type_id'],
                    'quantity' => (string)$source['quantity'], 'unit' => (string)$source['unit'], 'description' => (string)$source['description'],
                    'source_kind' => (string)($source['source_kind'] ?? ''), 'source_reference' => (string)($source['source_reference'] ?? '')];
            }
            $rows = $this->recipeRows($version, $instance);
            $previous = $rows === [] ? null : self::recipeMetadata($rows[0]);
            if((str_starts_with($instance,'gls-')||isset($previous['glass_origin']))&&$glassOrigin===null)
                throw new DomainException('Gebruik de vrijgegeven glasbron om deze positie te verwerken.');
            if($glassOrigin!==null){
                $p=$glassOrigin['position'];$prior=$previous['glass_origin']??null;
                if($unbound||$packageOrigin!==null||$templateOrigin!==null||$instance!==$p['instance']
                    ||$source['id']!==$p['target_element_id']||$source['building_id']!==$p['target_building_id']
                    ||!in_array($source['unit'],['st','stuk','stuks','pcs'],true)
                    ||bccomp($source['quantity'],(string)$p['quantity'],4)!==0)
                    throw new DomainException('Glaspositie komt niet overeen met het gekoppelde bouwdeel en aantal.');
                if($rows!==[]&&(!is_array($prior)||$prior['position']['position_id']!==$p['position_id']
                    ||$prior['position']['legacy_project_id']!==$p['legacy_project_id']
                    ||$prior['position']['legacy_building_id']!==$p['legacy_building_id']))
                    throw new DomainException('Dit glasrecept hoort bij een andere bron.');
                if(is_array($prior)&&$prior===$glassOrigin)
                    throw new DomainException('Deze glasbron is al overgenomen; geen dubbele regels toegevoegd.');
            }
            if($rows===[]&&$templateCode==='glas-vervangen')
                throw new DomainException('Gebruik de bestaande glasmodule als glasbron, niet het generieke HR++ sjabloon.');
            if ($rows !== []) {
                $previousSource = is_array($previous['source'] ?? null) ? $previous['source'] : [];
                $previousElement = (int)($previousSource['id'] ?? 0);
                $previousBuilding = (int)($previousSource['building_id'] ?? 0);
                $mayBindTemplate = $previousElement === 0 && $element > 0;
                if ($previous === null || ($previousElement !== $element && !$mayBindTemplate)
                    || ($previousElement > 0 && $previousBuilding !== (int)$source['building_id']))
                    throw new DomainException('Dit receptnummer hoort bij een andere bron.');
            }
            if($packageOrigin!==null&&($rows!==[]||$source['building_id']!==$packageOrigin['target_building_id']
                ||$source['housing_type_id']!==$packageOrigin['target_housing_type_id']))
                throw new DomainException('Alle pakketonderdelen moeten bij hetzelfde gekozen doelgebouw en woningtype horen.');
            $previousTemplate = $previous['template_origin'] ?? null;
            if ($previousTemplate !== null && $templateOrigin !== null
                && (($previousTemplate['code'] ?? null) !== ($templateOrigin['code'] ?? null)
                    || (int)($previousTemplate['version'] ?? 0) !== (int)($templateOrigin['version'] ?? 0)))
                throw new DomainException('Een receptinstantie behoudt haar oorspronkelijke standaardsjabloon. Maak een nieuwe instantie voor een ander sjabloon.');
            $templateOrigin = $templateOrigin ?? $previousTemplate;
            if ($templateOrigin !== null && (string)$source['unit'] !== (string)$templateOrigin['unit'])
                throw new DomainException('De gekozen bouwdeeleenheid komt niet overeen met de eenheid van het standaardsjabloon.');
            if ($unbound && (array_key_exists('dwelling_application',$input) || $packageOrigin !== null || array_key_exists('library_origin',$input)))
                throw new DomainException('Koppel een standaardrecept eerst aan een bron voordat een woningpakket of projectreferentie wordt toegepast.');
            $historicalOrigin = $previous['historical_origin'] ?? null;
            if (array_key_exists('historical_origin', $input) || ($rows === [] && str_starts_with($instance, 'hrp-'))) {
                if ($rows !== [] || $unbound || $templateOrigin !== null || $packageOrigin !== null
                    || array_key_exists('library_origin', $input)) {
                    throw new DomainException('Open het historische voorstel als nieuw gekoppeld recept.');
                }
                require_once __DIR__.'/OfficeCalcHistoricalRecipeProposals.php';
                $historicalOrigin = OfficeCalcHistoricalRecipeProposals::verifyApplication(
                    OfficeCalcHistoricalRecipeProposals::forDraft($actor, $draft, $audit),
                    $input['historical_origin'] ?? null, $instance, $source, $input['lines'] ?? null
                );
            }
            $libraryOrigin=$previous['library_origin']??null;
            if(array_key_exists('library_origin',$input)){
                if($rows!==[]||!is_array($input['library_origin']))
                    throw new DomainException('Een bibliotheekrecept kan alleen als nieuw recept worden toegepast.');
                require_once __DIR__.'/OfficeCalcApprovedRecipeLibrary.php';
                $libraryOrigin=OfficeCalcApprovedRecipeLibrary::verifyApplication($this->db,$draft,$actor,$rights,$input['library_origin'],$source,$input);
            }
            $dwellingRequest = $unbound ? null : (array_key_exists('dwelling_application', $input) ? $input['dwelling_application']
                : ($previous['input']['dwelling_application'] ?? null));
            if ($dwellingRequest === null && is_array($previous['input']['dwelling_application'] ?? null))
                throw new DomainException('Kies expliciet Gebouwbron om de woningtoepassing te wissen.');
            if ($dwellingRequest !== null) {
                if (!is_array($dwellingRequest)) throw new DomainException('Ongeldige woningtoepassing.');
                require_once __DIR__.'/OfficeCalcDwellingSource.php';
                $dwellingSnapshot = (new OfficeCalcDwellingSource($this->db))->bind($draft, $actor, $element, $dwellingRequest, $rights);
                if ($dwellingSnapshot === null) unset($input['dwelling_application']);
                else {
                    foreach ($rows as $storedRow) if (OfficeCalcLineRules::metadata($storedRow)['actual_quantity'] !== null)
                        throw new DomainException('Wis eerst het losse werkelijke aantal en leg de afwijking vast bij de concrete woning.');
                    $input['dwelling_application'] = $dwellingSnapshot;
                }
            } else unset($input['dwelling_application']);
            $prices = [];
            $priceSnapshots = [];
            $rateSnapshots = [];
            $normSnapshots = [];
            $normStore = null;
            require_once __DIR__.'/OfficeCalcKnowledgeNorm.php';
            $refreshPrices = ($input['refresh_prices'] ?? '') === '1';
            $date = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
            if (!is_array($input['lines'] ?? null)) throw new DomainException('Receptregels ontbreken.');
            foreach ($input['lines'] as &$line) {
                if (!is_array($line)) throw new DomainException('Ongeldige receptregel.');
                $key = $line['key'] ?? '';
                if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $key)) throw new DomainException('Ongeldige receptregelcode.');
                // A knowledge token is resolved under the same write transaction. A free-text
                // source remains a manual assumption, never a verified knowledge norm.
                $verifiedNorm = null;
                if (OfficeCalcKnowledgeNorm::isReference($line['norm_source'] ?? null)) {
                    if ($normStore === null) {
                        require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
                        require_once dirname(__DIR__).'/Documents/OfficeAiKnowledgeAccess.php';
                        require_once dirname(__DIR__).'/Documents/OfficeAiKnowledgeStore.php';
                        $knowledgeAccess = new \Brebo\Office\Documents\OfficeAiKnowledgeAccess($this->db);
                        $normStore = new \Brebo\Office\Documents\OfficeAiKnowledgeStore($this->db, \Closure::fromCallable($knowledgeAccess));
                    }
                    $verifiedNorm = OfficeCalcKnowledgeNorm::verify($normStore,$actor,$source,$line);
                    $normSnapshots[$key] = $verifiedNorm;
                }
                $article = trim((string)($line['supplier_article_id'] ?? ''));
                $price = trim((string)($line['price_id'] ?? ''));
                if ($article !== '' || $price !== '') {
                    if (($line['cost_type'] ?? '') !== 'material' || !ctype_digit($article) || (int)$article < 1 || !ctype_digit($price) || (int)$price < 1)
                        throw new DomainException('Kies artikel en prijsversie samen voor een materiaalregel.');
                    $saved = $previous['price_snapshots'][$key] ?? null;
                    if ($verifiedNorm === null && !$refreshPrices && is_array($saved) && (int)($saved['supplier_article_id'] ?? 0) === (int)$article
                        && (int)($saved['price_id'] ?? 0) === (int)$price) {
                        $selected = $saved['source'];
                    } else {
                        if ($materials === null) throw new DomainException('Geen leesrecht op de materialenprijslijst.');
                        $selected = $materials->choose((string)$actor, (int)$article, (int)$price, $date,
                            $glassOrigin!==null&&$key==='glass'?OfficeCalcGlassHandoff::materialQuantity($glassOrigin['position']):null);
                    }
                    if($glassOrigin!==null&&$key==='glass'&&!OfficeCalcGlassHandoff::matchesPrice($glassOrigin['position'],$selected))
                        throw new DomainException('De glasprijs is gewijzigd ten opzichte van de bron.');
                    $prices[$key] = $selected;
                    $priceSnapshots[$key] = ['supplier_article_id' => (int)$article, 'price_id' => (int)$price, 'source' => $selected];
                }
                $rateCode = trim((string)($line['rate_code'] ?? ''));
                if ($rateCode !== '') {
                    if (($line['cost_type'] ?? '') !== 'labor' || getenv('OFFICE_CALC_LABOR_RATES_SCHEMA_VERIFIED') !== 'enabled')
                        throw new DomainException('Arbeidstarieven zijn niet beschikbaar.');
                    $saved = $previous['rate_snapshots'][$key] ?? null;
                    if ($verifiedNorm === null && !$refreshPrices && is_array($saved) && ($saved['code'] ?? '') === $rateCode) $rate = $saved;
                    else {
                        require_once __DIR__.'/OfficeCalcLaborRateCatalog.php';
                        $rate = (new OfficeCalcLaborRateCatalog($this->db))->resolve($rateCode);
                    }
                    if($glassOrigin!==null&&bccomp((string)$rate['hourly_rate'],'0',4)<=0)throw new DomainException('Geen positief actueel arbeidstarief voor glas.');
                    $line['unit_cost'] = (string)$rate['hourly_rate'];
                    $rateSnapshots[$key] = $rate;
                }
            }
            unset($line);
            $projection = OfficeCalcBuildingRecipe::calculate($input, $source, $prices, $previous['input'] ?? []);
            foreach($projection['input']['lines'] as $normalizedLine){
                if(isset($normSnapshots[$normalizedLine['key']])&&($normalizedLine['cost_components']!==null
                    ||$normalizedLine['manual_quantity']!==''))
                    throw new DomainException('Een bevestigde kennisnorm kan niet tegelijk een gemengde kostenafwijking of handmatige regelhoeveelheid hebben.');
            }
            $metadata = ['instance_id' => $instance, 'name' => $projection['name'], 'source' => $source,
                'input' => $projection['input'], 'price_snapshots' => $priceSnapshots, 'rate_snapshots' => $rateSnapshots,
                'reviewed_by' => $actor, 'reviewed_at' => gmdate('c')];
            if ($normSnapshots !== []) $metadata['norm_snapshots'] = $normSnapshots;
            if ($historicalOrigin !== null) $metadata['historical_origin'] = $historicalOrigin;
            if($glassOrigin!==null)$metadata['glass_origin']=$glassOrigin;
            if($libraryOrigin!==null)$metadata['library_origin']=$libraryOrigin;
            if($templateOrigin!==null)$metadata['template_origin']=$templateOrigin;
            $savedPackage=$packageOrigin??($previous['housing_package_origin']??null);
            if($savedPackage!==null)$metadata['housing_package_origin']=$savedPackage;
            $metadata['snapshot_hash'] = hash('sha256', json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $existing = [];
            foreach ($rows as $row) $existing[substr((string)$row['code'], strlen('X:rcp-'.$instance.'-'))] = $row;
            foreach($projection['input']['lines'] as $dependent){
                $parent=$dependent['parent_line_key']??null;
                if(($dependent['basis']??'')==='line'&&$parent!==null&&isset($existing[$parent])
                    &&OfficeCalcLineRules::metadata($existing[$parent])['actual_quantity']!==null)
                    throw new DomainException('Een gekoppelde bronregel heeft een werkelijk aantal. Wis dat aantal bij Regeleigenschappen en leg de afwijking vast in het recept voordat u afhankelijke regels toevoegt.');
            }
            $q = $this->db->prepare('SELECT COALESCE(MAX(sort_order),0) FROM calculation_lines WHERE version_id=?');
            $q->execute([$version]);
            $sort = (int)$q->fetchColumn();
            $kept = [];
            foreach ($projection['lines'] as $line) {
                $costs = $line['cost_components'];
                $code = self::TYPES[$line['cost_type']].':rcp-'.$instance.'-'.$line['key'];
                $stored = $existing[$line['key']] ?? null;
                if ($stored !== null) {
                    $id = (int)$stored['id'];
                    $q = $this->db->prepare('UPDATE calculation_lines SET code=?,description=?,unit=?,quantity=?,labour_unit_cost=?,material_unit_cost=?,equipment_unit_cost=?,subcontracting_unit_cost=?,other_unit_cost=? WHERE id=? AND version_id=?');
                    $q->execute([$code, $line['description'], $line['canonical_unit'], $line['canonical_quantity'], ...array_values($costs), $id, $version]);
                } else {
                    $q = $this->db->prepare("INSERT INTO calculation_lines(version_id,parent_id,sort_order,line_type,code,description,unit,quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost) VALUES(?,NULL,?,'item',?,?,?,?,?,?,?,?,?)");
                    $q->execute([$version, ++$sort, $code, $line['description'], $line['canonical_unit'], $line['canonical_quantity'], ...array_values($costs)]);
                    $id = (int)$this->db->lastInsertId();
                }
                $kept[$id] = true;
                $this->db->prepare('DELETE FROM office_calc_line_building_sources WHERE calculation_line_id=?')->execute([$id]);
                if ($element > 0) {
                    $this->db->prepare('INSERT INTO office_calc_line_building_sources(calculation_line_id,building_id,building_element_id,building_element_revision) VALUES(?,?,?,?)')->execute([$id,$source['building_id'],$element,$revision]);
                }
                $priceSource = $line['price_source'];
                $details = $priceSource === null ? [] : json_decode((string)$priceSource['source_details'], true, 512, JSON_THROW_ON_ERROR);
                $details[OfficeCalcBuildingRecipe::METADATA_KEY] = $metadata;
                $details = json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (strlen($details) > 65000) throw new DomainException('Recept is te groot; verdeel het over meerdere recepten.');
                $q = $this->db->prepare('UPDATE calculation_lines SET price_source_type=?,office_source_id=?,source_reference=?,source_supplier=?,source_unit_price=?,source_price_date=?,source_document_id=?,source_details=? WHERE id=? AND version_id=?');
                $q->execute([$priceSource['price_source_type'] ?? 'recipe', $priceSource['office_source_id'] ?? $instance,
                    $priceSource['source_reference'] ?? ('recipe:'.$instance.':'.$line['key']), $priceSource['source_supplier'] ?? null,
                    $line['unit_cost'], $priceSource['source_price_date'] ?? $date, $priceSource['source_document_id'] ?? null, $details, $id, $version]);
                if ($stored !== null) $this->preserveLineProperties($version, $id, $stored, true);
                if (getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED') === 'enabled') {
                    $isLabor = $line['cost_type'] === 'labor';
                    $q = $this->db->prepare('UPDATE calculation_lines SET calc_labor_norm=?,calc_labor_hours=?,calc_labor_hourly_rate=?,calc_labor_driver=? WHERE id=?');
                    $q->execute([$isLabor ? '1.0000' : null, $isLabor ? $line['canonical_quantity'] : null, $isLabor ? $line['unit_cost'] : null, $isLabor ? 'hours' : null, $id]);
                }
                if (getenv('OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED') === 'enabled') {
                    $q = $this->db->prepare('UPDATE calculation_lines SET calc_labor_rate_code=? WHERE id=?');
                    $q->execute([$rateSnapshots[$line['key']]['code'] ?? null, $id]);
                }
                if (getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED') === 'enabled') {
                    $q = $this->db->prepare('UPDATE calculation_lines SET calc_net_quantity=?,calc_material_loss_percent=NULL,calc_extra_labor_hours=NULL,calc_quantity_source_ref=? WHERE id=?');
                    $quantitySource = $element > 0 ? 'building_element:'.$element.':'.$revision
                        : 'standard_recipe:'.$templateOrigin['code'].'@'.$templateOrigin['version'];
                    $q->execute([$line['canonical_quantity'], $quantitySource, $id]);
                }
            }
            foreach ($rows as $row) if (!isset($kept[(int)$row['id']])) {
                if (getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')==='enabled')
                    $this->db->prepare('DELETE FROM office_calc_heading_line_links WHERE calculation_line_id=?')->execute([$row['id']]);
                $this->db->prepare('DELETE FROM office_calc_line_building_sources WHERE calculation_line_id=?')->execute([$row['id']]);
                $this->db->prepare('DELETE FROM calculation_lines WHERE id=? AND version_id=?')->execute([$row['id'], $version]);
            }
            $this->refreshDirectCost($version);
            $auditLabel = $element > 0
                ? 'Bouwdeelrecept '.$projection['name'].' · '.count($kept).' regels · bronrevisie '.$revision
                : 'Standaardrecept '.$projection['name'].' · '.count($kept).' regels · nog niet aan gebouw gekoppeld';
            $audit->record($draft, $actor, 'line_saved', $auditLabel, $before, $audit->state($draft));
            if ($afterSave !== null) $afterSave($this->db, $instance, $version);
            return $instance;
    }

    /** Current financial values come from canonical rows, not from the recipe input snapshot. */
    public function recipeGroups(int $draft, int $actor, callable $rights): array
    {
        if (!self::recipesAvailable()) return [];
        require_once __DIR__.'/OfficeCalcBuildingRecipe.php';
        $lines = $this->list($draft, $actor, $rights);
        $groups = [];
        foreach ($lines as $line) {
            $metadata = self::recipeMetadata($line);
            if ($metadata === null) continue;
            $id = $metadata['instance_id'];
            if (!isset($groups[$id])) {
                $prices = [];
                foreach (($metadata['price_snapshots'] ?? []) as $key => $snapshot) $prices[$key] = $snapshot['source'];
                $group = OfficeCalcBuildingRecipe::calculate($metadata['input'], $metadata['source'], $prices);
                $group['snapshot_hash'] = (string)($metadata['snapshot_hash'] ?? '');
                $group['historical_origin'] = $metadata['historical_origin'] ?? null;
                $group['glass_origin']=$metadata['glass_origin']??null;
                $group['library_origin'] = $metadata['library_origin'] ?? null;
                $group['template_origin'] = $metadata['template_origin'] ?? null;
                $group['housing_package_origin'] = $metadata['housing_package_origin'] ?? null;
                $group['canonical_lines'] = [];
                $group['direct_cost'] = '0.00000000';
                $group['labor_hours'] = '0.0000';
                $group['cost_components'] = array_fill_keys(array_keys(self::TYPES), '0.00000000');
                $groups[$id] = $group;
            }
            $groups[$id]['canonical_lines'][] = $line;
            foreach ($line['effective_component_totals'] as $type => $amount) {
                $groups[$id]['cost_components'][$type] = bcadd($groups[$id]['cost_components'][$type], $amount, 8);
                $groups[$id]['direct_cost'] = bcadd($groups[$id]['direct_cost'], $amount, 8);
            }
            if ($line['cost_type'] === 'labor' && $line['included']) $groups[$id]['labor_hours'] = bcadd($groups[$id]['labor_hours'], $line['effective_quantity'], 4);
        }
        foreach($groups as $id=>&$group){
            $stored=[];$group['requires_recalculation']=false;
            foreach($group['canonical_lines'] as $line)$stored[substr($line['line_id'],strlen('rcp-'.$id.'-'))]=$line;
            foreach($group['lines'] as &$line){
                $canonical=$stored[$line['key']]??null;
                $formulaQuantity=$line['canonical_quantity'];
                $line['formula_canonical_quantity']=$formulaQuantity;
                $line['requires_recalculation']=$canonical===null?bccomp($formulaQuantity,'0',4)!==0
                    :bccomp($formulaQuantity,$canonical['quantity_decimal'],4)!==0;
                if($line['requires_recalculation'])$group['requires_recalculation']=true;
                if($canonical===null){$line['cost_total']='0.00000000';$line['cost_cents']=0;continue;}
                // Formula previews may change after a precision correction. Read
                // price, financial quantity and costs from the persisted rows.
                $line['contract_quantity']=bcadd($canonical['quantity_decimal'],'0',4);
                $line['canonical_quantity']=$canonical['effective_quantity'];
                $line['unit_cost']=bcadd($canonical['unit_cost_decimal'],'0',4);
                $line['cost_components']=array_map(static fn(string $amount):string=>bcadd($amount,'0',4),$canonical['cost_components']);
                $line['cost_total']=$canonical['direct_total'];
                $line['cost_cents']=(int)bcadd(bcmul($canonical['direct_total'],'100',8),'0.5',0);
                foreach(['rule_type','rule_label','included','option_total','actual_quantity','vat_percent','reviewed'] as $field)$line[$field]=$canonical[$field];
                $line['hours']=$canonical['cost_type']==='labor'&&$canonical['included']?$canonical['effective_quantity']:'0.0000';
                $package=(string)$line['package_size'];
                if(bccomp($package,'0',4)>0){
                    $isPackagePrice=$line['canonical_unit']==='verpakking';
                    $line['purchase_quantity']=$isPackagePrice?bcmul($canonical['effective_quantity'],$package,4):$canonical['effective_quantity'];
                    $line['package_count']=$isPackagePrice?$canonical['effective_quantity']:bcdiv($canonical['effective_quantity'],$package,4);
                    // A stored purchase quantity does not prove consumption.
                    if($line['requires_recalculation']||$canonical['actual_quantity']!==null)$line['required_quantity']=null;
                }else{
                    $line['required_quantity']=$canonical['effective_quantity'];
                    $line['purchase_quantity']=$canonical['effective_quantity'];
                }
            }
            unset($line);
        }
        unset($group);
        return array_values($groups);
    }

    private function recipeRows(int $version, string $instance): array
    {
        $prefix = 'rcp-'.$instance.'-';
        $q = $this->db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' AND SUBSTR(code,3,?)=? ORDER BY sort_order,id");
        $q->execute([$version, strlen($prefix), $prefix]);
        return array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC), static function(array $row) use ($instance): bool {
            $metadata = self::recipeMetadata($row);
            return $metadata === null || $metadata['instance_id'] === $instance;
        }));
    }

    private static function recipeMetadata(array $line): ?array
    {
        $details = json_decode((string)($line['source_details'] ?? ''), true);
        $metadata = is_array($details) ? ($details['_office_recipe_v1'] ?? null) : null;
        if (!is_array($metadata) || !is_string($metadata['instance_id'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $metadata['instance_id'])
            || !is_array($metadata['source'] ?? null) || !is_array($metadata['input'] ?? null)) return null;
        return $metadata;
    }

    /** A deliberate edit of a generated line becomes an explicit, durable recipe override. */
    private function preserveRecipeOverride(int $version, array $original, int $lineId, string $type,
        string $description, string $quantity, string $unit, string $cost, ?array $priceSource, array $costs, int $actor): void
    {
        $metadata = self::recipeMetadata($original);
        if ($metadata === null) return;
        $instance = $metadata['instance_id'];
        $key = substr((string)$original['code'], strlen('X:rcp-'.$instance.'-'));
        foreach ($metadata['input']['lines'] as &$inputLine) {
            if (($inputLine['key'] ?? '') !== $key) continue;
            require_once __DIR__.'/OfficeCalcKnowledgeNorm.php';
            // A text-only grid edit must not turn a verified formula into an override.
            // Any actual override is manual: do not leave a verified norm attached
            // to a quantity or mixed-component snapshot its editor cannot verify.
            $hasNorm = OfficeCalcKnowledgeNorm::isReference($inputLine['norm_source'] ?? null)
                || isset($metadata['norm_snapshots'][$key]);
            if ($hasNorm) {
                $unchanged = $type === $inputLine['cost_type'] && $unit === (string)$original['unit']
                    && bccomp($quantity, (string)$original['quantity'], 4) === 0
                    && bccomp($cost, (string)$original[self::COST_COLUMNS[$type]], 4) === 0
                    && $priceSource === null;
                foreach (self::COST_COLUMNS as $column) {
                    $unchanged = $unchanged && bccomp((string)$costs[$column], (string)$original[$column], 4) === 0;
                }
                if ($unchanged) {
                    $inputLine['description'] = $description;
                    continue;
                }
                $inputLine['norm_source'] = '';
                unset($metadata['norm_snapshots'][$key]);
                if (($metadata['norm_snapshots'] ?? []) === []) unset($metadata['norm_snapshots']);
            }
            if ($type !== $inputLine['cost_type']) {
                $inputLine['loss_pct'] = '0.0000';
                $inputLine['package_size'] = '0.0000';
                $inputLine['price_basis'] = 'consumption_unit';
                $inputLine['rate_code'] = '';
                unset($metadata['rate_snapshots'][$key]);
            }
            $inputLine['description'] = $description;
            $inputLine['cost_type'] = $type;
            $inputLine['manual_quantity'] = ($inputLine['price_basis'] ?? '') === 'package'
                ? bcmul($quantity, (string)$inputLine['package_size'], 4) : $quantity;
            if (($inputLine['price_basis'] ?? '') !== 'package') $inputLine['unit'] = $unit;
            $inputLine['unit_cost'] = $cost;
            $inputLine['cost_components'] = [];
            foreach (self::COST_COLUMNS as $kind => $column) $inputLine['cost_components'][$kind] = $costs[$column];
            $samePrice = ($original['code'][0] ?? '') === self::TYPES[$type]
                && bccomp((string)$original[self::COST_COLUMNS[$type]], $cost, 4) === 0
                && (string)$original['unit'] === $unit;
            if (!$samePrice) {
                $inputLine['rate_code'] = '';
                unset($metadata['rate_snapshots'][$key]);
            }
            if ($priceSource !== null) {
                $details = json_decode((string)$priceSource['source_details'], true, 512, JSON_THROW_ON_ERROR);
                $metadata['price_snapshots'][$key] = ['supplier_article_id' => (int)$details['supplier_article_id'],
                    'price_id' => (int)$details['price_id'], 'source' => $priceSource];
                $inputLine['supplier_article_id'] = (string)$details['supplier_article_id'];
                $inputLine['price_id'] = (string)$details['price_id'];
            } elseif (!$samePrice) {
                unset($metadata['price_snapshots'][$key]);
                $inputLine['supplier_article_id'] = '';
                $inputLine['price_id'] = '';
            }
        }
        unset($inputLine);
        unset($metadata['snapshot_hash']);
        $metadata['reviewed_by']=$actor;$metadata['reviewed_at']=gmdate('c');
        $metadata['snapshot_hash'] = hash('sha256', json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->writeRecipeMetadata($version, $instance, $metadata);
    }

    private function writeRecipeMetadata(int $version, string $instance, array $metadata): void
    {
        foreach ($this->recipeRows($version, $instance) as $row) {
            $details = json_decode((string)($row['source_details'] ?? ''), true) ?: [];
            $details['_office_recipe_v1'] = $metadata;
            $encoded = json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($encoded) > 65000) throw new DomainException('Recept is te groot voor de werkbank.');
            $q = $this->db->prepare('UPDATE calculation_lines SET source_details=? WHERE id=? AND version_id=?');
            $q->execute([$encoded, $row['id'], $version]);
        }
    }

    public static function linePropertiesAvailable(): bool
    {
        foreach (['OFFICE_CALC_DRAFT_MATERIALS_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag) !== 'enabled') return false;
        return true;
    }

    public function saveLineProperties(int $draft, int $actor, string $lineId, array $input,
        callable $rights, ?string $expected): void
    {
        require_once __DIR__.'/OfficeCalcLineRules.php';
        require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        if (!self::linePropertiesAvailable() || $draft < 1 || $actor < 1 || !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$lineId) || $this->db->inTransaction())
            throw new DomainException('Regeleigenschappen zijn niet beschikbaar.');
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
            $q->execute([$draft]);if(!$q->fetchColumn())throw new DomainException('Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $audit=new OfficeCalcDraftCollaboration($this->db);$before=$audit->state($draft);$audit->expect($expected,$before);
            $version=$this->version($draft,false);if($version===null)throw new DomainException('Voeg eerst een calculatieregel toe.');
            $codes=array_map(static fn(string $prefix):string=>$prefix.':'.$lineId,array_values(self::TYPES));
            $q=$this->db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' AND code IN (?,?,?,?,?)");
            $q->execute([$version,...$codes]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)!==1)throw new DomainException('De calculatieregel ontbreekt of is niet uniek.');
            $row=$rows[0];$details=json_decode((string)($row['source_details']??''),true)?:[];
            // This action is a patch: an unchecked or absent field must never
            // silently convert an existing option, override or VAT rate.
            $previous=OfficeCalcLineRules::metadata($row);
            $merged=array_replace($previous,$input);
            if(array_key_exists('rule_type',$input))$merged['type']=$input['rule_type'];
            foreach(['basis','targets','weights'] as $field)if(array_key_exists('distribution_'.$field,$input)){
                $merged['distribution']??=[];
                if(!is_array($merged['distribution']))throw new DomainException('Ongeldige verdeelsleutel.');
                $merged['distribution'][$field]=$input['distribution_'.$field];
            }
            $properties=OfficeCalcLineRules::normalize($merged);
            require_once __DIR__.'/OfficeCalcComponentAdjustments.php';
            if(OfficeCalcComponentAdjustments::read($row)!==null&&$properties['type']!=='normal')throw new DomainException('Verwijder eerst de componentcorrecties voordat je het regeltype wijzigt.');
            require_once __DIR__.'/OfficeCalcMeasuredConversion.php';
            if(array_key_exists(OfficeCalcMeasuredConversion::KEY,$details)&&$properties['type']!=='normal')
                throw new DomainException('Een bevestigde maatvoeringregel behoudt haar normale, gekoppelde scope.');
            $priorFinancial=$previous;$nextFinancial=$properties;
            unset($priorFinancial['reviewed'],$nextFinancial['reviewed'],$priorFinancial['print_visibility'],$nextFinancial['print_visibility']);
            if(!array_key_exists('reviewed',$input)&&$priorFinancial!==$nextFinancial)$properties['reviewed']=false;
            $recipe=self::recipeMetadata($row);
            if(isset($recipe['glass_origin'])&&($properties['actual_quantity']!==null||$properties['type']!=='normal'))
                throw new DomainException('Wijzig scope en hoeveelheid via de glasbron.');
            if($properties['actual_quantity']!==null&&is_array($recipe['input']['dwelling_application']??null))
                throw new DomainException('Leg het afwijkende aantal vast bij de concrete woning in het recept.');
            if($properties['actual_quantity']!==null&&$recipe!==null){
                $key=substr((string)$row['code'],strlen('X:rcp-'.$recipe['instance_id'].'-'));
                foreach($recipe['input']['lines'] as $dependent)if(($dependent['basis']??'')==='line'&&($dependent['parent_line_key']??'')===$key)
                    throw new DomainException('Deze hoeveelheid stuurt andere receptregels aan. Wijzig haar via Recept bewerken en herberekenen.');
            }
            $properties['reviewed_by']=$properties['reviewed']?(array_key_exists('reviewed',$input)?$actor:($details[OfficeCalcLineRules::KEY]['reviewed_by']??null)):null;
            $properties['reviewed_at']=$properties['reviewed']?(array_key_exists('reviewed',$input)?gmdate('c'):($details[OfficeCalcLineRules::KEY]['reviewed_at']??null)):null;
            $details[OfficeCalcLineRules::KEY]=$properties;
            $encoded=json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if(strlen($encoded)>65000)throw new DomainException('De regel bevat te veel brongegevens.');
            $q=$this->db->prepare('UPDATE calculation_lines SET source_details=? WHERE id=? AND version_id=?');
            $q->execute([$encoded,$row['id'],$version]);
            // Presentation-only changes retain the financial review and do not rewrite stored financial totals.
            if($priorFinancial!==$nextFinancial||$previous['print_visibility']===$properties['print_visibility'])$this->refreshDirectCost($version);
            $audit->record($draft,$actor,'line_saved','Regeleigenschappen: '.OfficeCalcLineRules::LABELS[$properties['type']].' · btw '.$properties['vat_percent'].'%'.($properties['reviewed']?' · gecontroleerd':'').' · Afdruk: '.OfficeCalcLineRules::PRINT_VISIBILITY[$properties['print_visibility']],$before,$audit->state($draft));
            $this->db->commit();
        } catch(Throwable $error) {if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }

    public function ruleSummary(int $draft, int $actor, callable $rights): array
    {
        require_once __DIR__.'/OfficeCalcLineRules.php';
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
        $version=$this->version($draft,false);$rows=[];
        if($version!==null){$q=$this->db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' ORDER BY sort_order,id");$q->execute([$version]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);}
        $result=OfficeCalcLineRules::summarize($rows);
        $result['distributions']=$version===null?[]:$this->validateDistributions($version,$rows);
        return $result;
    }

    private function validateDistributions(int $version, array $rows): array
    {
        require_once __DIR__.'/OfficeCalcLineRules.php';
        $hasDistribution=false;
        foreach($rows as $row)if(OfficeCalcLineRules::metadata($row)['type']==='distributed'){$hasDistribution=true;break;}
        if(!$hasDistribution)return [];
        if(getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')!=='enabled')throw new DomainException('Activeer eerst de bestaande calculatiehoofdgroepen voor een verdeling.');
        require_once __DIR__.'/OfficeCalcHeadingRepository.php';
        $headings=(new OfficeCalcHeadingRepository($this->db))->list($version);
        $q=$this->db->prepare('SELECT links.* FROM office_calc_heading_line_links links JOIN calculation_lines l ON l.id=links.calculation_line_id WHERE l.version_id=?');$q->execute([$version]);
        return OfficeCalcLineRules::allocations($rows,$headings,$q->fetchAll(PDO::FETCH_ASSOC));
    }

    private function preserveLineProperties(int $version, int $lineId, array $original, bool $invalidateReview): void
    {
        $details=json_decode((string)($original['source_details']??''),true);
        require_once __DIR__.'/OfficeCalcMeasuredConversion.php';
        if(!is_array($details)||(!is_array($details['_office_rule_v1']??null)
            &&!array_key_exists(OfficeCalcMeasuredConversion::KEY,$details)
            &&!array_key_exists('_office_external_source_v1',$details)))return;
        $q=$this->db->prepare('SELECT source_details FROM calculation_lines WHERE id=? AND version_id=?');$q->execute([$lineId,$version]);
        $current=json_decode((string)$q->fetchColumn(),true)?:[];
        if(is_array($details['_office_rule_v1']??null)){
            $properties=$details['_office_rule_v1'];
            if($invalidateReview){$properties['reviewed']=false;$properties['reviewed_by']=null;$properties['reviewed_at']=null;}
            $current['_office_rule_v1']=$properties;
        }
        if(array_key_exists(OfficeCalcMeasuredConversion::KEY,$details))$current[OfficeCalcMeasuredConversion::KEY]=$details[OfficeCalcMeasuredConversion::KEY];
        // Source provenance is immutable even if a normal line edit replaces
        // material-price details or a note fragment's editable description.
        if(array_key_exists('_office_external_source_v1',$details))$current['_office_external_source_v1']=$details['_office_external_source_v1'];
        $encoded=json_encode($current,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if(strlen($encoded)>65000)throw new DomainException('De regel bevat te veel brongegevens.');
        $this->db->prepare('UPDATE calculation_lines SET source_details=? WHERE id=? AND version_id=?')->execute([$encoded,$lineId,$version]);
    }

    public function addHeading(int $draft, int $actor, string $system, string $code, string $title,
        callable $rights, ?string $expected, ?int $parentId = null): int
    {
        require_once __DIR__.'/OfficeCalcHeadingRepository.php';
        require_once __DIR__.'/OfficeCalcHeadingCode.php';
        $heading = OfficeCalcHeadingCode::normalize($system, $code, $title);
        return $this->mutateHeadings($draft, $actor, $rights, $expected, function(int $version) use ($heading, $parentId): int {
            $q = $this->db->prepare('SELECT 1 FROM office_calc_version_headings WHERE version_id=? AND code_system=? AND heading_code=?');
            $q->execute([$version, $heading['system'], $heading['code']]);
            if ($q->fetchColumn()) throw new DomainException('Deze hoofdgroepcode bestaat al in de calculatie.');
            $q = $this->db->prepare('SELECT COALESCE(MAX(sort_order),0)+1 FROM office_calc_version_headings WHERE version_id=?');
            $q->execute([$version]);
            return (new OfficeCalcHeadingRepository($this->db))->add($version, $heading['system'], $heading['code'], $heading['title'], (int)$q->fetchColumn(), $parentId);
        }, 'Hoofdgroep toegevoegd: '.$heading['code'].' '.$heading['title']);
    }

    public function renameHeading(int $draft,int $actor,int $headingId,string $system,string $code,string $title,callable $rights,?string $expected): void
    {
        require_once __DIR__.'/OfficeCalcHeadingRepository.php';
        $this->mutateHeadings($draft,$actor,$rights,$expected,function(int $version)use($headingId,$system,$code,$title):void{
            (new OfficeCalcHeadingRepository($this->db))->rename($version,$headingId,$system,$code,$title);
        },'Paragraaf #'.$headingId.' aangepast');
    }

    public function removeEmptyHeading(int $draft,int $actor,int $headingId,callable $rights,?string $expected): void
    {
        require_once __DIR__.'/OfficeCalcHeadingRepository.php';
        $this->mutateHeadings($draft,$actor,$rights,$expected,function(int $version)use($headingId):void{
            (new OfficeCalcHeadingRepository($this->db))->removeEmpty($version,$headingId);
        },'Lege paragraaf #'.$headingId.' verwijderd');
    }

    public function assignHeading(int $draft, int $actor, string $lineId, ?int $headingId,
        callable $rights, ?string $expected): void
    {
        require_once __DIR__.'/OfficeCalcHeadingRepository.php';
        if (!preg_match('/^[a-zA-Z0-9_-]{1,60}$/D', $lineId) || ($headingId !== null && $headingId < 1))
            throw new DomainException('Kies een geldige calculatieregel en hoofdgroep.');
        $this->mutateHeadings($draft, $actor, $rights, $expected, function(int $version) use ($lineId, $headingId): void {
            $codes = array_map(static fn(string $prefix): string => $prefix.':'.$lineId, array_values(self::TYPES));
            $q = $this->db->prepare("SELECT id FROM calculation_lines WHERE version_id=? AND line_type='item' AND code IN (?,?,?,?,?)");
            $q->execute([$version, ...$codes]);
            $ids = $q->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) !== 1) throw new DomainException('De calculatieregel ontbreekt of is niet uniek.');
            if ($headingId === null) $this->db->prepare('DELETE FROM office_calc_heading_line_links WHERE calculation_line_id=?')->execute([$ids[0]]);
            else (new OfficeCalcHeadingRepository($this->db))->assign($version, $headingId, (int)$ids[0]);
        }, 'Regel '.$lineId.($headingId === null ? ' uit hoofdgroep gehaald' : ' aan hoofdgroep #'.$headingId.' toegewezen'));
    }

    private function mutateHeadings(int $draft, int $actor, callable $rights, ?string $expected,
        callable $operation, string $reason): mixed
    {
        foreach (['OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag) !== 'enabled') throw new DomainException('Hoofdgroepen zijn nog niet beschikbaar.');
        if ($draft < 1 || $actor < 1 || $this->db->inTransaction()) throw new DomainException('Ongeldige hoofdgroepwijziging.');
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
            $q->execute([$draft]);
            if (!$q->fetchColumn()) throw new DomainException('Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
            $audit = new OfficeCalcDraftCollaboration($this->db);
            $before = $audit->state($draft);
            $audit->expect($expected, $before);
            $version = $this->version($draft, true);
            $result = $operation($version);
            // A reclassification can alter a distribution's target weights or
            // turn a previous target into a parent. Validate in the same commit.
            $q = $this->db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' ORDER BY sort_order,id");
            $q->execute([$version]);
            $this->validateDistributions($version, $q->fetchAll(PDO::FETCH_ASSOC));
            $audit->record($draft, $actor, 'line_saved', $reason, $before, $audit->state($draft));
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function list(int $draftId,int $actorId,callable $canManageOpportunity): array
    {
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        require_once __DIR__.'/OfficeCalcLineRules.php';
        require_once __DIR__.'/OfficeCalcProjectLaborTotal.php';
        (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actorId,$draftId,$canManageOpportunity);
        $version=$this->version($draftId,false);
        if ($version===null) return [];
        $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? AND line_type=? ORDER BY sort_order,id');
        $q->execute([$version,'item']);
        $results=[];
        $headingLinks=[];
        if(getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')==='enabled'){
            $headings=$this->db->prepare('SELECT links.calculation_line_id,h.id,h.code_system,h.heading_code,h.title FROM office_calc_heading_line_links links JOIN office_calc_version_headings h ON h.id=links.heading_id WHERE h.version_id=?');
            $headings->execute([$version]);
            foreach($headings->fetchAll(PDO::FETCH_ASSOC) as $heading)$headingLinks[(int)$heading['calculation_line_id']]=$heading;
        }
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
            $ruleProjection=OfficeCalcLineRules::project($row);
            $sourceDetails=json_decode((string)($row['source_details']??''),true);
            $externalSource=is_array($sourceDetails)?($sourceDetails['_office_external_source_v1']??null):null;
            if($externalSource!==null&&(!is_array($externalSource)
                ||!is_string($externalSource['source_sha256']??null)
                ||!preg_match('/^[a-f0-9]{64}$/D',$externalSource['source_sha256'])
                ||!is_int($externalSource['source_ordinal']??null)
                ||$externalSource['source_ordinal']<1
                ||!is_string($externalSource['source_code']??null)
                ||!is_string($externalSource['memo']??null)
                ||!is_string($externalSource['source_unit']??null)
                ||!is_string($externalSource['source_quantity']??null)
                ||!is_string($externalSource['source_price']??null)
                ||!is_string($externalSource['source_cost_per_unit']??null)
                ||!is_string($externalSource['source_norm']??null)
                ||!is_string($externalSource['source_minutes']??null)))
                throw new DomainException('De oorspronkelijke .calc-herkomst van deze regel is beschadigd.');
            require_once __DIR__.'/OfficeCalcComponentAdjustments.php';
            $results[]=[
                'component_adjustment'=>OfficeCalcComponentAdjustments::read($row),
                'line_id'=>substr($code,2),
                'heading_id'=>isset($headingLinks[(int)$row['id']])?(int)$headingLinks[(int)$row['id']]['id']:null,
                'heading_code'=>(string)($headingLinks[(int)$row['id']]['heading_code']??''),
                'heading_title'=>(string)($headingLinks[(int)$row['id']]['title']??''),
                'heading_system'=>(string)($headingLinks[(int)$row['id']]['code_system']??''),
                'source_building_id'=>$buildingSource!==null?(int)$buildingSource['building_id']:null,
                'building_element_id'=>$buildingSource!==null?(int)$buildingSource['building_element_id']:null,
                'building_element_revision'=>$buildingSource!==null?(int)$buildingSource['building_element_revision']:null,
                'cost_type'=>$type,
                'rule_type'=>$ruleProjection['rule_type'],
                'rule_label'=>$ruleProjection['rule_label'],
                'included'=>$ruleProjection['included'],
                'actual_quantity'=>$ruleProjection['actual_quantity'],
                'effective_quantity'=>$ruleProjection['effective_quantity'],
                'direct_total'=>$ruleProjection['direct_total'],
                'option_total'=>$ruleProjection['option_total'],
                'effective_component_totals'=>$ruleProjection['component_totals'],
                'vat_percent'=>$ruleProjection['vat_percent'],
                'vat_total'=>$ruleProjection['vat_total'],
                'reviewed'=>$ruleProjection['reviewed'],
                'distribution'=>$ruleProjection['distribution'],
                'print_visibility'=>$ruleProjection['print_visibility'],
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
            if($externalSource!==null)$results[array_key_last($results)]['external_source']=$externalSource;
            $index=array_key_last($results);
            $laborTotal=OfficeCalcProjectLaborTotal::summarize([$results[$index]]);
            $results[$index]['effective_labor_hours']=$laborTotal['labor_lines']>0&&$laborTotal['complete']?$laborTotal['hours']:null;
        }
        return $results;
    }
}
