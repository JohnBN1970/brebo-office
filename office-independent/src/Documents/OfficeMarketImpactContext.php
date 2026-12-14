<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;
use PDO;
use DomainException;

/** Native domain evidence; the provider sees only bounded, aliased candidate labels. */
final class OfficeMarketImpactContext
{
    public const KINDS=['calculation'=>'Conceptcalculatie / recepten','maintenance'=>'MJOP / DMJOP','project'=>'Project / bouwdelen'];
    public function __construct(private readonly PDO $db){}
    public static function hash(array $value):string{
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    private static function label(string $value):string{
        if(preg_match('//u',$value)!==1)throw new DomainException('Ongeldige dossieromschrijving.');
        $value=trim((string)preg_replace('/[\x00-\x1f\x7f]+/',' ',$value));
        if($value==='')throw new DomainException('Lege dossieromschrijving.');
        return mb_strcut($value,0,180,'UTF-8');
    }
    private static function cents(string $value):?int{
        if(!preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D',$value))return null;
        return (int)bcadd(bcmul($value,'100',8),'0.5',0);
    }
    private static function item(string $kind,string $id,string $label,array $evidence,?int $cents=null,string $basis=''):array{
        return ['kind'=>$kind,'record_id'=>$id,'label'=>self::label($label),'record_sha256'=>self::hash($evidence),
            'baseline_cents'=>$cents,'baseline_kind'=>$basis];
    }
    /** Allocate fractional cents by largest remainder; the five rounded components reconcile to the rounded canonical total. */
    public static function componentCents(array $components):?array{
        $codes=['labor','material','equipment','subcontract','other'];
        if(count($components)!==5||array_diff($codes,array_keys($components)))return null;
        $sum='0.00000000';$floors=[];$fractions=[];
        foreach($codes as $code){
            $value=(string)$components[$code];
            if(!preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D',$value))return null;
            $sum=bcadd($sum,$value,8);$scaled=bcmul($value,'100',8);
            $floors[$code]=(int)bcadd($scaled,'0',0);$fractions[$code]=bcsub($scaled,(string)$floors[$code],8);
        }
        $total=self::cents($sum);if($total===null)return null;
        $remaining=$total-array_sum($floors);
        uasort($fractions,static fn(string $a,string $b):int=>bccomp($b,$a,8));
        foreach(array_keys($fractions) as $key){if($remaining<=0)break;++$floors[$key];--$remaining;}
        return $remaining===0?$floors:null;
    }
    public function load(string $actor,string $kind,int $scopeId,int $offset=0):array{
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$actor)||!isset(self::KINDS[$kind])||$scopeId<1
            ||$offset<0||$offset>9990||$offset%30!==0)throw new \InvalidArgumentException('Ongeldige dossierselectie.');
        $state=match($kind){
            'calculation'=>$this->calc((int)$actor,$scopeId),
            'maintenance'=>$this->maintenance((int)$actor,$scopeId),
            'project'=>$this->project((int)$actor,$scopeId)
        };
        $items=array_slice($state['items'],$offset,30);
        if($items===[])throw new DomainException('Geen records in deze dossierselectie.');
        $mapping=[];$candidates=[];
        foreach($items as $i=>$item){
            $ref='r'.($i+1);$mapping[$ref]=$item;
            $candidates[]=['ref'=>$ref,'kind'=>$item['kind'],'label'=>$item['label']];
        }
        $local=['kind'=>$kind,'scope_id'=>$scopeId,'offset'=>$offset,'revision'=>$state['revision'],'total'=>count($state['items']),'mapping'=>$mapping];
        $local['context_sha256']=self::hash($local);
        return ['local'=>$local,'candidates'=>$candidates];
    }
    private function calc(int $actor,int $draft):array{
        foreach(['OFFICE_TEST_CRM_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)
            if(getenv($flag)!=='enabled')throw new DomainException('Conceptcalculaties nog niet beschikbaar.');
        if(getenv('OFFICE_CRM_AUTH_MODE')!=='session_only')throw new DomainException('CRM-sessie vereist.');
        require_once dirname(__DIR__).'/Calculation/OfficeCalcDraftCollaboration.php';
        require_once dirname(__DIR__).'/Calculation/OfficeCalcCrmDraftLineRepository.php';
        $collaboration=new \Brebo\Office\Calculation\OfficeCalcDraftCollaboration($this->db);
        $repo=new \Brebo\Office\Calculation\OfficeCalcCrmDraftLineRepository($this->db);
        // Same policy as office-calc-crm-workbench: active owner/explicit collaborator, open Deal, draft only.
        $rights=static function(PDO $connection,int $user,int $opportunity)use($draft,$collaboration):bool{
            $q=$connection->prepare('SELECT 1 FROM office_calc_crm_drafts WHERE id=? AND opportunity_id=?');
            $q->execute([$draft,$opportunity]);return $q->fetchColumn()!==false&&$collaboration->canEdit($user,$draft);
        };
        $state=$collaboration->read($draft,$actor,$rights,$repo);
        $items=[];$recipes=[];
        foreach($state['lines'] as $line){
            if($line['rule_type']==='note')continue;
            $items[]=self::item('line',(string)$line['line_id'],(string)$line['description'],$line,
                self::cents((string)$line['direct_total']),'Directe kosten, excl. btw en opslagen')
                +['component_cents'=>self::componentCents($line['effective_component_totals'])];
            $details=json_decode((string)($line['source_details']??''),true);
            $meta=is_array($details)?($details['_office_recipe_v1']??null):null;
            $id=is_array($meta)?($meta['instance_id']??null):null;
            $name=is_array($meta)?($meta['input']['recipe_name']??null):null;
            if(is_string($id)&&preg_match('/^[A-Za-z0-9_-]{1,32}$/D',$id)&&str_starts_with((string)$line['line_id'],'rcp-'.$id.'-')&&is_string($name)&&trim($name)!==''){
                if(!isset($recipes[$id]))$recipes[$id]=['name'=>$name,'lines'=>[],'cost'=>'0.00000000','components'=>array_fill_keys(['labor','material','equipment','subcontract','other'],'0.00000000')];
                $recipes[$id]['lines'][]=$line;
                $recipes[$id]['cost']=bcadd($recipes[$id]['cost'],(string)$line['direct_total'],8);
                foreach($line['effective_component_totals'] as $component=>$amount)$recipes[$id]['components'][$component]=bcadd($recipes[$id]['components'][$component],(string)$amount,8);
            }
        }
        $groups=[];
        foreach($recipes as $id=>$recipe)$groups[]=self::item('recipe',(string)$id,$recipe['name'],$recipe['lines'],
            self::cents($recipe['cost']),'Receptkosten omvatten de onderliggende regels; niet dubbeltellen')
            +['component_cents'=>self::componentCents($recipe['components'])];
        return ['revision'=>$state['token'],'items'=>array_merge($groups,$items)];
    }
    private static function native():void{
        if(getenv('OFFICE_NATIVE_PROJECTS_ENABLED')!=='enabled'||getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')!=='enabled')
            throw new DomainException('Native dossiers nog niet beschikbaar.');
    }
    private function maintenance(int $actor,int $building):array{
        self::native();
        require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceRepository.php';
        require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceSchema.php';
        if(!\Brebo\Office\Maintenance\OfficeMaintenanceSchema::ready($this->db))throw new DomainException('Onderhoudsschema ontbreekt.');
        $access=new \Brebo\Office\Maintenance\OfficeMaintenanceAccess($this->db);
        $access->require($actor,$building,true);
        $state=(new \Brebo\Office\Maintenance\OfficeMaintenanceRepository($this->db))->load($actor,$building);
        if($state['revision']<1)throw new DomainException('Sla het onderhoudsdossier eerst op.');
        $d=$state['dossier'];$items=[];$measures=[];
        foreach($d['elements'] as $element)$items[]=self::item('element',(string)$element['id'],(string)$element['name'],$element,
            isset($element['replacement_cost_cents'])?(int)$element['replacement_cost_cents']:null,'Geregistreerde vervangingswaarde');
        foreach($d['measures'] as $measure){
            $measures[$measure['id']]=$measure;
            $items[]=self::item('measure',(string)$measure['id'],(string)$measure['description'],$measure,
                isset($measure['unit_cost_cents'])?(int)$measure['unit_cost_cents']:null,'Geregistreerde eenheidsprijs');
        }
        foreach($d['dmjop_assets']??[] as $scenario=>$assets){
            foreach($assets as $id=>$asset){
                if(!isset($measures[$id]))continue;
                $items[]=self::item('dmjop_asset',$scenario.':'.$id,(string)$measures[$id]['description'],
                    ['scenario'=>$scenario,'measure'=>$measures[$id],'asset'=>$asset],
                    isset($asset['acquisition_cents'])?(int)$asset['acquisition_cents']:null,'Geregistreerde investering');
            }
        }
        $access->require($actor,$building,true);
        return ['revision'=>self::hash(['revision'=>$state['revision'],'dossier'=>$d]),'items'=>$items];
    }
    private function project(int $actor,int $project):array{
        self::native();
        require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
        $access=new \Brebo\Office\Project\OfficeNativeProjectAccess($this->db);
        if(!$access->canManage($actor,$project))throw new DomainException('Project niet toegankelijk voor impactanalyse.');
        $q=$this->db->prepare('SELECT id,code,title,status FROM office_projects WHERE id=?');$q->execute([$project]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new DomainException('Project niet beschikbaar.');
        $items=[self::item('project',(string)$project,'Project (status: '.$row['status'].')',$row)];$evidence=[$row];
        if(getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')==='enabled'){
            $q=$this->db->prepare('SELECT DISTINCT e.* FROM office_building_elements e JOIN office_project_buildings pb ON pb.building_id=e.building_id
                JOIN office_buildings b ON b.id=e.building_id AND b.active=1
                LEFT JOIN office_housing_types h ON h.id=e.housing_type_id AND h.building_id=e.building_id
                WHERE pb.project_id=? AND (e.housing_type_id IS NULL OR h.id IS NOT NULL) ORDER BY e.id LIMIT 10001');
            $q->execute([$project]);$elements=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($elements)>10000)throw new DomainException('Projectselectie te groot.');
            foreach($elements as $element){
                $evidence[]=$element;
                $items[]=self::item('element',$element['building_id'].':'.$element['id'],(string)$element['description'],$element);
            }
        }
        if(!$access->canManage($actor,$project))throw new DomainException('Projectrechten gewijzigd.');
        return ['revision'=>self::hash($evidence),'items'=>$items];
    }
}
