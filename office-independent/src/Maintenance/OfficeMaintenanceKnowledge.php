<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use Brebo\Office\Documents\OfficeAiKnowledgeAccess;
use Brebo\Office\Documents\OfficeAiKnowledgeContext;
use Brebo\Office\Documents\OfficeAiKnowledgeStore;
use DomainException;
use PDO;

require_once __DIR__.'/OfficeMaintenanceAccess.php';
require_once dirname(__DIR__). '/Project/OfficeNativeProjectAccess.php';
require_once dirname(__DIR__).'/Materials/OfficeMaterialAccess.php';
require_once dirname(__DIR__).'/Materials/MaterialCatalogReadModel.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcApprovedReferenceReader.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcApprovedRecipeLibrary.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeAccess.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeStore.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeView.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeContext.php';

/** MJOP knowledge adapter. Draft authoring uses the existing independently reviewed project store. */
final class OfficeMaintenanceKnowledge
{
    private const DOMAINS = ['inspection','construction'];
    private readonly OfficeAiKnowledgeStore $store;
    private ?PDO $catalogDb;

    public function __construct(private readonly PDO $db, ?PDO $catalogDb=null)
    {
        $this->catalogDb=$catalogDb;
        $access = new OfficeAiKnowledgeAccess($db);
        require_once dirname(__DIR__).'/Documents/OfficeAiKnowledgeSourceValidator.php';
        $validator = new \Brebo\Office\Documents\OfficeAiKnowledgeSourceValidator($db,$catalogDb);
        $this->store = new OfficeAiKnowledgeStore($db, \Closure::fromCallable($access), \Closure::fromCallable($validator));
    }

    /** Material prices live in the existing canonical catalogue connection, not necessarily the Office core DB. */
    private function materialCatalogDatabase():PDO
    {
        if($this->catalogDb===null){
            require_once dirname(__DIR__).'/Materials/MaterialCatalogConnection.php';
            $this->catalogDb=\Brebo\Office\Materials\MaterialCatalogConnection::fromEnvironment();
        }
        return $this->catalogDb;
    }

    private function authorize(int $actor, int $building, int $project, string $domain): void
    {
        if (!in_array($domain,self::DOMAINS,true) || $project < 1) throw new DomainException('Ongeldige onderhoudskenniscontext.');
        (new OfficeMaintenanceAccess($this->db))->require($actor,$building);
        $q=$this->db->prepare('SELECT 1 FROM office_project_buildings WHERE building_id=? AND project_id=?');
        $q->execute([$building,$project]);
        if ($q->fetchColumn()===false) throw new DomainException('Project hoort niet bij dit gebouw.');
        // Building access never implies access to another project's knowledge.
        if (!(new OfficeAiKnowledgeAccess($this->db))((string)$actor,'project',(string)$project,'read')) {
            throw new DomainException('Onderhoudskennis niet toegankelijk of niet geactiveerd.');
        }
    }

    public static function enabled(): bool
    {
        return getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED')==='enabled';
    }

    /** Explicit project selection; a building link is never itself a knowledge grant. */
    public function projects(int $actor,int $building): array
    {
        (new OfficeMaintenanceAccess($this->db))->require($actor,$building);
        if (!self::enabled()) return [];
        $q=$this->db->prepare("SELECT DISTINCT p.id,p.code,p.title FROM office_project_buildings pb
            JOIN office_projects p ON p.id=pb.project_id
            JOIN office_project_memberships m ON m.project_id=p.id AND m.operator_id=?
            WHERE pb.building_id=? AND m.permission IN ('read','manage') ORDER BY p.id");
        $q->execute([$actor,$building]);
        $access=new OfficeAiKnowledgeAccess($this->db);
        $rows=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($access((string)$actor,'project',(string)$row['id'],'read')) {
                $rows[]=['id'=>(int)$row['id'],'label'=>trim((string)$row['code'].' · '.(string)$row['title'])];
            }
        }
        return $rows;
    }

    public function canCreate(int $actor,int $building,int $project,string $domain): bool
    {
        $this->authorize($actor,$building,$project,$domain);
        return (new OfficeMaintenanceAccess($this->db))->building($actor,$building,true)!==null
            && (new OfficeAiKnowledgeAccess($this->db))((string)$actor,'project',(string)$project,'create');
    }

    /** Explicit author input; no inferred cycle, price, material or classification. */
    public function createRule(int $actor,int $building,int $project,string $domain,array $fields):string
    {
        if(!$this->canCreate($actor,$building,$project,$domain))throw new DomainException('Onderhoudskennis aanmaken niet toegestaan.');
        require_once __DIR__.'/OfficeMaintenanceRuleInput.php';
        $rule=OfficeMaintenanceRuleInput::encode($fields);
        return $this->store->create((string)$actor,'project',(string)$project,$domain,$rule['title'],$rule['content'],$rule['source']);
    }

    /** Read-only reviewed material prices. Browser tokens are selectors, never trusted prices. */
    private function resolveMaterialPrice(int $actor,int $building,int $project,string $domain,string $token):array
    {
        if($domain!=='construction')throw new DomainException('Materiaalprijsbewijs hoort bij het kennisgebied Materialen en bouwtechniek.');
        $this->authorize($actor,$building,$project,$domain);
        if(!(new \Brebo\Office\Materials\OfficeMaterialAccess($this->db))->allows((string)$actor,'read'))
            throw new DomainException('Geen leesrecht op de beoordeelde materialenprijslijst.');
        if(!preg_match('/^([1-9][0-9]{0,8}):([1-9][0-9]{0,8}):([1-9][0-9]{0,8}):([a-f0-9]{64})$/D',$token,$m))
            throw new DomainException('Ongeldige materiaalprijsbron.');
        $reader=new \Brebo\Office\Materials\MaterialCatalogReadModel($this->materialCatalogDatabase(),(string)(getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:''));
        $row=$reader->reviewedPriceById((int)$m[1],(int)$m[2],(int)$m[3]);
        $current=$reader->currentArticle((int)$m[1],gmdate('Y-m-d'));
        if(!is_array($row)||!is_array($current)||(int)$current['price_id']!==(int)$m[2]
            ||(int)$current['import_id']!==(int)$m[3]||!hash_equals($m[4],$row['source_sha256']))
            throw new DomainException('Materiaalprijs is gewijzigd, verlopen of niet volledig beoordeeld. Zoek de bron opnieuw.');
        return ['token'=>$token,'supplier_article_id'=>(int)$row['supplier_article_id'],'price_id'=>(int)$row['price_id'],
            'import_id'=>(int)$row['import_id'],'supplier'=>(string)$row['supplier'],'article_code'=>(string)$row['article_code'],
            'description'=>(string)$row['description'],'unit'=>(string)$row['unit'],'currency'=>'EUR',
            'net_price'=>(string)$row['net_price'],'valid_from'=>(string)$row['valid_from'],
            'valid_until'=>is_string($row['valid_until']??null)&&$row['valid_until']!==''?$row['valid_until']:null,
            'source_sha256'=>$row['source_sha256'],'reviewed_at'=>$row['reviewed_at']];
    }

    /** @return list<array<string,mixed>> Only currently valid, reviewed EUR source rows with a complete receipt. */
    public function materialSources(int $actor,int $building,int $project,string $domain,string $search=''):array
    {
        if($domain!=='construction')throw new DomainException('Materiaalprijsbewijs hoort bij het kennisgebied Materialen en bouwtechniek.');
        $this->authorize($actor,$building,$project,$domain);
        if(!(new \Brebo\Office\Materials\OfficeMaterialAccess($this->db))->allows((string)$actor,'read'))
            throw new DomainException('Geen leesrecht op de beoordeelde materialenprijslijst.');
        $reader=new \Brebo\Office\Materials\MaterialCatalogReadModel($this->materialCatalogDatabase(),(string)(getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:''));
        $result=[];$seen=[];
        for($page=0;$page<20&&count($result)<50;$page++){
            $candidates=$reader->search($search,null,gmdate('Y-m-d'),$page,true);
            foreach($candidates as $candidate){
                $key=(int)$candidate['supplier_article_id'].':'.(int)$candidate['price_id'];
                if(isset($seen[$key]))continue;$seen[$key]=true;
                $row=$reader->reviewedPriceById((int)$candidate['supplier_article_id'],(int)$candidate['price_id'],(int)$candidate['import_id']);
                if(!is_array($row))continue;
                $token=(int)$row['supplier_article_id'].':'.(int)$row['price_id'].':'.(int)$row['import_id'].':'.$row['source_sha256'];
                $result[]=['token'=>$token,'supplier'=>(string)$row['supplier'],'article_code'=>(string)$row['article_code'],
                    'description'=>(string)$row['description'],'unit'=>(string)$row['unit'],'currency'=>'EUR',
                    'net_price'=>(string)$row['net_price'],'valid_from'=>(string)$row['valid_from'],
                    'price_id'=>(int)$row['price_id'],'import_id'=>(int)$row['import_id']];
                if(count($result)>=50)break;
            }
            if(count($candidates)<51)break;
        }
        return $result;
    }

    /** Store an immutable, project-scoped source-evidence draft; never an MJOP estimate. */
    public function createMaterialPriceEvidence(int $actor,int $building,int $project,string $domain,string $token):string
    {
        if($domain!=='construction'||!$this->canCreate($actor,$building,$project,$domain))
            throw new DomainException('Prijsbewijs aanmaken is niet toegestaan in dit kennisgebied.');
        $source=$this->resolveMaterialPrice($actor,$building,$project,$domain,$token);
        $evidence=['schema'=>'mjop_price_evidence_v1','price_kind'=>'cost','source_type'=>'reviewed_material_catalog',
            'supplier_article_id'=>$source['supplier_article_id'],'price_id'=>$source['price_id'],'import_id'=>$source['import_id'],
            'source_sha256'=>$source['source_sha256'],'supplier'=>$source['supplier'],'article_code'=>$source['article_code'],
            'description'=>$source['description'],'unit'=>$source['unit'],'currency'=>$source['currency'],
            'net_price'=>$source['net_price'],'valid_from'=>$source['valid_from'],'valid_until'=>$source['valid_until'],
            'reviewed_at'=>$source['reviewed_at']];
        $content=json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $title=mb_substr('Materiaalprijs · '.$source['supplier'].' · '.$source['article_code'],0,180);
        $reference='office:material-price:article:'.$source['supplier_article_id'].':price:'.$source['price_id']
            .':import:'.$source['import_id'].':sha256:'.$source['source_sha256'];
        return $this->store->create((string)$actor,'project',(string)$project,$domain,$title,$content,$reference);
    }

    private function calcReferenceReader():\Brebo\Office\Calculation\OfficeCalcApprovedReferenceReader
    {
        return new \Brebo\Office\Calculation\OfficeCalcApprovedReferenceReader($this->db);
    }

    /** Project-authorized approved quotations only; no target draft or CRM edit permission. */
    public function calcSources(int $actor,int $building,int $project,string $domain,int $page=1,string $search=''):array
    {
        if($domain!=='construction')throw new DomainException('Calc-recepten horen bij het kennisgebied Materialen en bouwtechniek.');
        $this->authorize($actor,$building,$project,$domain);
        return $this->calcReferenceReader()->projectOptions($project,$actor,$page,$search);
    }

    /** Resolve one recipe from one exact, independently authorized project quotation. */
    private function resolveCalcRecipeForProject(int $actor,int $project,string $selector,string $instance):array
    {
        $point=$this->calcReferenceReader()->readForProject($project,$actor,$selector);
        $recipe=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::select($point,$instance);
        return ['point'=>$point,'recipe'=>$recipe,'evidence'=>$this->calcRecipeEvidencePayload($point,$recipe)];
    }

    public function resolveCalcRecipe(int $actor,int $building,int $project,string $domain,string $selector,string $instance):array
    {
        if($domain!=='construction')throw new DomainException('Calc-recepten horen bij het kennisgebied Materialen en bouwtechniek.');
        $this->authorize($actor,$building,$project,$domain);
        return $this->resolveCalcRecipeForProject($actor,$project,$selector,$instance);
    }

    /** Store only recipe/norm structure and immutable provenance; no historical amounts or quantities. */
    private function calcRecipeEvidencePayload(array $point,array $recipe):array
    {
        $reference=$point['reference']??null;
        if(($point['verified']??false)!==true||!is_array($reference)
            ||!is_string($point['selector']??null)||!is_string($reference['source_hash']??null)
            ||!preg_match('/^[a-f0-9]{64}$/D',$reference['source_hash'])
            ||!is_string($reference['snapshot_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$reference['snapshot_sha256'])
            ||!is_string($recipe['recipe_snapshot_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$recipe['recipe_snapshot_hash'])
            ||!is_string($recipe['instance_id']??null)||!preg_match('/^[A-Za-z0-9_-]{1,32}$/D',$recipe['instance_id'])
            ||!is_string($recipe['name']??null)||trim($recipe['name'])===''
            ||!is_string($recipe['source_unit']??null)||trim($recipe['source_unit'])===''
            ||!is_array($recipe['lines']??null)||$recipe['lines']===[])
            throw new DomainException('De goedgekeurde Calc-receptbron is niet volledig herleidbaar.');
        $lines=[];
        foreach($recipe['lines'] as $line){
            foreach(['key','description','cost_type','unit','basis','factor','norm_source','rate_code','loss_pct','package_size','price_basis'] as $field){
                if(!is_string($line[$field]??null))throw new DomainException('Een receptregel mist norm-, eenheid- of meetbasisinformatie.');
            }
            $lines[]=['key'=>$line['key'],'description'=>$line['description'],'cost_type'=>$line['cost_type'],
                'unit'=>$line['unit'],'basis'=>$line['basis'],'parent_line_key'=>$line['parent_line_key'],
                'factor'=>$line['factor'],'norm_source'=>$line['norm_source'],'rate_code'=>$line['rate_code'],
                'loss_pct'=>$line['loss_pct'],'package_size'=>$line['package_size'],'price_basis'=>$line['price_basis']];
        }
        return ['schema'=>'mjop_calc_recipe_evidence_v1','source_type'=>'approved_calc_recipe',
            'project_id'=>(int)$reference['project_id'],'quotation_id'=>(int)$reference['quotation_id'],
            'quotation_version'=>(int)$reference['quotation_version'],'selector'=>$point['selector'],
            'quotation_snapshot_sha256'=>$reference['snapshot_sha256'],'quotation_source_sha256'=>$reference['source_hash'],
            'currency'=>(string)$reference['currency'],'recipe_instance_id'=>$recipe['instance_id'],
            'recipe_name'=>$recipe['name'],'recipe_source_unit'=>$recipe['source_unit'],
            'recipe_snapshot_sha256'=>$recipe['recipe_snapshot_hash'],'lines'=>$lines];
    }

    public function createCalcRecipeEvidence(int $actor,int $building,int $project,string $domain,
        string $selector,string $instance,string $expectedRecipeHash,string $expectedSourceHash):string
    {
        if($domain!=='construction'||!$this->canCreate($actor,$building,$project,$domain))
            throw new DomainException('Calc-receptbewijs aanmaken is niet toegestaan in dit kennisgebied.');
        if(!preg_match('/^[a-f0-9]{64}$/D',$expectedRecipeHash)||!preg_match('/^[a-f0-9]{64}$/D',$expectedSourceHash))
            throw new DomainException('De geselecteerde Calc-receptrevisie ontbreekt.');
        $resolved=$this->resolveCalcRecipe($actor,$building,$project,$domain,$selector,$instance);
        $evidence=$resolved['evidence'];
        if(!hash_equals($expectedRecipeHash,$evidence['recipe_snapshot_sha256'])
            ||!hash_equals($expectedSourceHash,$evidence['quotation_source_sha256']))
            throw new DomainException('De goedgekeurde Calc-bron is gewijzigd. Zoek de referentie opnieuw.');
        $content=json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $title=mb_substr('Calc-recept · '.$evidence['recipe_name'],0,180);
        $source='office:calc-approved-recipe:project:'.$project.':quotation:'.$evidence['quotation_id']
            .':version:'.$evidence['quotation_version'].':recipe:'.$instance
            .':recipe-sha256:'.$evidence['recipe_snapshot_sha256'].':source-sha256:'.$evidence['quotation_source_sha256'];
        return $this->store->create((string)$actor,'project',(string)$project,$domain,$title,$content,$source);
    }

    /** Approved recipe evidence is visible only while its exact project quotation and recipe still verify. */
    private function verifiedCalcRecipeEvidenceForProject(array $row,int $actor,int $project,string $domain):?array
    {
        try{$e=json_decode((string)($row['content']??''),true,64,JSON_THROW_ON_ERROR);}catch(\JsonException){return null;}
        if(!is_array($e)||($e['schema']??null)!=='mjop_calc_recipe_evidence_v1'
            ||($e['source_type']??null)!=='approved_calc_recipe'||($e['project_id']??null)!==$project
            ||!is_string($e['selector']??null)||!is_string($e['recipe_instance_id']??null)||$domain!=='construction')return null;
        try{$fresh=$this->resolveCalcRecipeForProject($actor,$project,$e['selector'],$e['recipe_instance_id'])['evidence'];}
        catch(\Throwable){return null;}
        if(json_encode($fresh,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)!==json_encode($e,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))return null;
        $expected='office:calc-approved-recipe:project:'.$project.':quotation:'.$fresh['quotation_id']
            .':version:'.$fresh['quotation_version'].':recipe:'.$fresh['recipe_instance_id']
            .':recipe-sha256:'.$fresh['recipe_snapshot_sha256'].':source-sha256:'.$fresh['quotation_source_sha256'];
        $reference=$row['source_reference']??$row['source']??null;
        return is_string($reference)&&hash_equals($expected,$reference)?$e:null;
    }

    private function verifiedCalcRecipeEvidence(array $row,int $actor,int $building,int $project,string $domain):?array
    {
        try{$this->authorize($actor,$building,$project,$domain);}catch(\Throwable){return null;}
        return $this->verifiedCalcRecipeEvidenceForProject($row,$actor,$project,$domain);
    }

    /** Shared knowledge readers use this at the storage boundary before exposing source content. */
    public function isKnowledgeEvidenceReadable(string $actor,string $type,string $scope,string $domain,array $row):bool
    {
        if($type!=='project'||!preg_match('/^[1-9][0-9]{0,18}$/D',$scope)||(string)(int)$scope!==$scope)return false;
        $raw=(string)($row['content']??'');
        $reference=$row['source_reference']??$row['source']??'';
        $reservedSource=is_string($reference)&&(str_starts_with($reference,'office:material-price:')
            ||str_starts_with($reference,'office:calc-approved-recipe:'));
        try{$content=json_decode($raw,true,64,JSON_THROW_ON_ERROR);}catch(\JsonException){return !$reservedSource;}
        if(!is_array($content))return !$reservedSource;
        if(!in_array(($content['schema']??null),['mjop_price_evidence_v1','mjop_calc_recipe_evidence_v1'],true))return !$reservedSource;
        if(!is_string($row['content_sha256']??null)||!hash_equals($row['content_sha256'],hash('sha256',$raw)))return false;
        if($domain!=='construction')return false;
        if(($content['schema']??null)==='mjop_price_evidence_v1'){
            try{return $this->verifiedPriceEvidence($row)!==null;}catch(\Throwable){return false;}
        }
        if(($content['schema']??null)==='mjop_calc_recipe_evidence_v1')
            return $this->verifiedCalcRecipeEvidenceForProject($row,(int)$actor,(int)$scope,$domain)!==null;
        return true;
    }

    public function workspace(int $actor,int $building,array $query,?array $target=null): array
    {
        $result=['enabled'=>self::enabled(),'projects'=>[],'project'=>null,'domain'=>'inspection','catalogue'=>[],'selected'=>null,'error'=>'','material_sources'=>[],'material_selected'=>null,'material_error'=>'','can_read_materials'=>false,'price_created'=>false,'calc_sources'=>[],'calc_reference_data'=>null,'calc_selected'=>null,'calc_error'=>'','calc_created'=>false,'can_read_calc'=>false];
        if (!$result['enabled']) return $result;
        $result['projects']=$this->projects($actor,$building);
        $project=$query['knowledge_project']??'';
        $domain=$query['knowledge_domain']??'inspection';
        $token=$query['knowledge_source']??'';
        $materialSearch=$query['material_search']??'';$materialBrowse=$query['material_browse']??'';$materialToken=$query['material_source']??'';
        $priceCreated=$query['knowledge_price_created']??'';
        $calcSearch=$query['calc_search']??'';$calcBrowse=$query['calc_browse']??'';$calcSelector=$query['calc_reference']??'';$calcInstance=$query['calc_recipe']??'';
        $calcCreated=$query['knowledge_calc_created']??'';$calcPage=$query['calc_page']??'1';
        if (!is_string($project)||!is_string($domain)||!is_string($token)||!is_string($materialSearch)||!is_string($materialBrowse)
            ||!is_string($materialToken)||!is_string($priceCreated)||!is_string($calcSearch)||!is_string($calcBrowse)
            ||!is_string($calcSelector)||!is_string($calcInstance)||!is_string($calcCreated)||!is_string($calcPage)
            ||!preg_match('/^[1-9][0-9]{0,5}$/D',$calcPage)||(int)$calcPage>100000||!in_array($domain,self::DOMAINS,true)) {
            throw new DomainException('Ongeldige kennisselectie.');
        }
        $result['domain']=$domain;
        if ($project==='') {
            if ($token!==''||$materialToken!==''||$calcSelector!==''||$calcInstance!=='') throw new DomainException('Kies eerst een project.');
            return $result;
        }
        if (!preg_match('/^[1-9][0-9]*$/D',$project) || !is_int($projectId=filter_var($project,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))
            || !in_array($projectId,array_column($result['projects'],'id'),true)) throw new DomainException('Kennisproject niet toegankelijk.');
        $result['project']=$projectId;
        $result['can_create']=$this->canCreate($actor,$building,$projectId,$domain);
        $result['catalogue']=$this->catalogue($actor,$building,$projectId,$domain,$target);
        $result['price_created']=$priceCreated==='1';
        $result['material_search']=$materialSearch;$result['material_browse']=$materialBrowse==='1';
        $result['can_read_materials']=(new \Brebo\Office\Materials\OfficeMaterialAccess($this->db))->allows((string)$actor,'read');
        if($domain==='construction'&&$result['can_create']&&$result['can_read_materials']&&$materialBrowse==='1'){
            try{$result['material_sources']=$this->materialSources($actor,$building,$projectId,$domain,$materialSearch);}
            catch(\Throwable){$result['material_error']='De centrale materialenprijslijst is momenteel niet beschikbaar.';}
        }
        if($materialToken!==''){
            try{$result['material_selected']=$this->resolveMaterialPrice($actor,$building,$projectId,$domain,$materialToken);}
            catch(\Throwable){$result['material_error']='Materiaalprijs niet meer beschikbaar of gewijzigd. Zoek de bron opnieuw.';}
        }
        $result['calc_search']=$calcSearch;$result['calc_browse']=$calcBrowse==='1';$result['calc_created']=$calcCreated==='1';
        $result['can_read_calc']=$domain==='construction'&&\Brebo\Office\Calculation\OfficeCalcApprovedReferenceReader::available()
            &&getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled'&&getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled'
            &&(new \Brebo\Office\Project\OfficeNativeProjectAccess($this->db))->canRead($actor,$projectId);
        if($domain==='construction'&&$result['can_read_calc']&&$calcBrowse==='1'){
            try{$result['calc_sources']=$this->calcSources($actor,$building,$projectId,$domain,(int)$calcPage,$calcSearch);}
            catch(\Throwable){$result['calc_error']='Goedgekeurde calculatiereferenties zijn momenteel niet beschikbaar voor dit project.';}
        }
        if($calcSelector!==''||$calcInstance!==''){
            try{
                if($calcSelector==='')throw new DomainException('Kies eerst een exacte offerteversie.');
                $point=$this->calcReferenceReader()->readForProject($projectId,$actor,$calcSelector);
                $library=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::fromVerifiedReference($point);
                $safeRecipes=[];
                foreach($library['recipes'] as $candidate){
                    $evidence=$this->calcRecipeEvidencePayload($point,$candidate);
                    $safeRecipes[]=['instance_id'=>$candidate['instance_id'],'name'=>$candidate['name'],
                        'source_unit'=>$candidate['source_unit'],'recipe_snapshot_hash'=>$candidate['recipe_snapshot_hash'],
                        'reference_source_hash'=>$candidate['reference_source_hash'],'lines'=>$evidence['lines']];
                }
                $result['calc_reference_data']=['selector'=>$point['selector'],'label'=>$point['label'],
                    'approval'=>$point['reference']['approval'],'currency'=>$point['reference']['currency'],
                    'unavailable_count'=>$library['unavailable_count'],'recipes'=>$safeRecipes];
                if($calcInstance!==''){
                    $resolved=$this->resolveCalcRecipe($actor,$building,$projectId,$domain,$calcSelector,$calcInstance);
                    $result['calc_selected']=[
                        'point'=>['selector'=>$resolved['point']['selector'],'label'=>$resolved['point']['label'],
                            'reference'=>array_intersect_key($resolved['point']['reference'],array_flip(['project_id','quotation_id','quotation_version','approval','currency','source_hash','snapshot_sha256']))],
                        'recipe'=>['instance_id'=>$resolved['recipe']['instance_id'],'name'=>$resolved['recipe']['name'],
                            'source_unit'=>$resolved['recipe']['source_unit'],'recipe_snapshot_hash'=>$resolved['recipe']['recipe_snapshot_hash'],
                            'reference_source_hash'=>$resolved['recipe']['reference_source_hash'],'lines'=>$resolved['evidence']['lines']],
                        'evidence'=>$resolved['evidence']];
                }
            }catch(\Throwable){$result['calc_error']='Deze goedgekeurde Calc-bron is niet meer toegankelijk of exact controleerbaar. Zoek de bron opnieuw.';}
        }
        if ($token!=='') {
            if (!preg_match('/^([a-f0-9]{32}):([1-9][0-9]{0,9}):([a-f0-9]{64})$/D',$token,$m)) throw new DomainException('Ongeldige kennisbron.');
            try {
                $result['selected']=$this->select($actor,$building,$projectId,$domain,[['id'=>$m[1],'revision'=>(int)$m[2],'sha256'=>$m[3]]])[0];
            } catch (\RuntimeException|DomainException $e) {
                $result['error']='Kennisbron niet meer beschikbaar of gewijzigd. Kies een actuele goedgekeurde bron.';
            }
        }
        return $result;
    }

    /** Re-resolve every approved material evidence revision against its exact reviewed import row. */
    private function verifiedPriceEvidence(array $row):?array
    {
        try{$e=json_decode((string)($row['content']??''),true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){return null;}
        if(!is_array($e)||($e['schema']??null)!=='mjop_price_evidence_v1'||($e['price_kind']??null)!=='cost'
            ||($e['source_type']??null)!=='reviewed_material_catalog'
            ||!is_int($e['supplier_article_id']??null)||$e['supplier_article_id']<1
            ||!is_int($e['price_id']??null)||$e['price_id']<1
            ||!is_int($e['import_id']??null)||$e['import_id']<1)return null;
        try{
            $reader=new \Brebo\Office\Materials\MaterialCatalogReadModel($this->materialCatalogDatabase(),(string)(getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:''));
            $source=$reader->reviewedPriceById((int)($e['supplier_article_id']??0),(int)($e['price_id']??0),(int)($e['import_id']??0));
        }catch(\Throwable){return null;}
        if(!is_array($source))return null;
        foreach(['supplier','article_code','description','unit','currency','net_price','valid_from','source_sha256','reviewed_at'] as $field){
            if(!is_string($e[$field]??null)||!is_string($source[$field]??null)||$e[$field]!==$source[$field])return null;
        }
        if(($e['valid_until']??null)!==($source['valid_until']??null))return null;
        $expected='office:material-price:article:'.$source['supplier_article_id'].':price:'.$source['price_id']
            .':import:'.$source['import_id'].':sha256:'.$source['source_sha256'];
        $reference=$row['source_reference']??$row['source']??null;
        if(!is_string($reference)||!hash_equals($expected,$reference))return null;
        return $e;
    }

    /** At most 100 current approved sources, as in the existing knowledge store. */
    public function catalogue(int $actor,int $building,int $project,string $domain,?array $target=null): array
    {
        $this->authorize($actor,$building,$project,$domain);
        $rows=$this->store->approved((string)$actor,'project',(string)$project,$domain);$result=[];
        foreach($rows as $row){
            $decoded=json_decode((string)$row['content'],true);
            $e=is_array($decoded)&&($decoded['schema']??null)==='mjop_price_evidence_v1'?$this->verifiedPriceEvidence($row):null;
            $calcEvidence=is_array($decoded)&&($decoded['schema']??null)==='mjop_calc_recipe_evidence_v1'?$this->verifiedCalcRecipeEvidence($row,$actor,$building,$project,$domain):null;
            if(is_array($decoded)&&in_array(($decoded['schema']??null),['mjop_price_evidence_v1','mjop_calc_recipe_evidence_v1'],true)&&$e===null&&$calcEvidence===null)continue;
            $item=['id'=>$row['knowledge_id'],'revision'=>(int)$row['revision'],'title'=>$row['title'],
                'source'=>$row['source_reference'],'domain'=>$row['domain_code'],'sha256'=>$row['content_sha256']];
            if($e!==null)$item['price_evidence']=array_intersect_key($e,array_flip(['supplier','article_code','description','unit','currency','net_price','valid_from','price_id','import_id','price_kind']));
            if($calcEvidence!==null)$item['calc_recipe_evidence']=array_intersect_key($calcEvidence,array_flip(['recipe_name','recipe_source_unit','quotation_id','quotation_version','currency','recipe_instance_id','lines']));
            if($target!==null&&$e===null&&$calcEvidence===null)$item['suggestion']=OfficeMaintenanceAdvice::suggestion($target,$row);
            $result[]=$item;
        }
        return $result;
    }

    /** Exact selected current revisions; stale, withdrawn or cross-project knowledge fails closed. */
    public function select(int $actor,int $building,int $project,string $domain,array $expected): array
    {
        $this->authorize($actor,$building,$project,$domain);
        if (!array_is_list($expected) || count($expected)>20) throw new DomainException('Kies maximaal twintig kennisbronnen.');
        $ids=[];$revisions=[];
        foreach ($expected as $source) {
            if (!is_array($source) || !is_string($id=$source['id']??null) ||
                !preg_match('/^[a-f0-9]{32}$/D',$id) || !is_int($rev=$source['revision']??null) || $rev<1 ||
                !is_string($hash=$source['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$hash) ||
                isset($revisions[$id])) throw new DomainException('Ongeldige of dubbele kennisbron.');
            $ids[]=$id;$revisions[$id]=[$rev,$hash];
        }
        $rows=(new OfficeAiKnowledgeContext($this->store))->select((string)$actor,(string)$project,$domain,$ids);
        foreach ($rows as &$row) {
            $decoded=json_decode((string)$row['content'],true);
            if(is_array($decoded)&&($decoded['schema']??null)==='mjop_price_evidence_v1'&&$this->verifiedPriceEvidence($row)===null)
                throw new DomainException('Dit prijsbewijs komt niet meer overeen met de exacte beoordeelde materiaalbron.');
            if(is_array($decoded)&&($decoded['schema']??null)==='mjop_calc_recipe_evidence_v1'
                &&$this->verifiedCalcRecipeEvidence($row,$actor,$building,$project,$domain)===null)
                throw new DomainException('Dit Calc-receptbewijs komt niet meer overeen met de exacte goedgekeurde offertebron.');
            $hash=hash('sha256',$row['content']);
            if ($row['revision']!==$revisions[$row['id']][0] || !hash_equals($revisions[$row['id']][1],$hash)) {
                throw new DomainException('Kennisbron gewijzigd; kies de actuele goedgekeurde revisie.');
            }
            $row['sha256']=$hash;$row['domain']=$domain;$row['project_id']=$project;
        }
        unset($row);
        $this->authorize($actor,$building,$project,$domain);
        return $rows;
    }
}
