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
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeAccess.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeStore.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeView.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeContext.php';

/** MJOP knowledge adapter. Draft authoring uses the existing independently reviewed project store. */
final class OfficeMaintenanceKnowledge
{
    private const DOMAINS = ['inspection','construction'];
    private readonly OfficeAiKnowledgeStore $store;

    public function __construct(private readonly PDO $db)
    {
        $access = new OfficeAiKnowledgeAccess($db);
        $this->store = new OfficeAiKnowledgeStore($db, \Closure::fromCallable($access));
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
        require_once __DIR__.'/OfficeMaintenanceAdvice.php';
        require_once __DIR__.'/OfficeMaintenanceActions.php';
        $read=static function(string $key,int $max,bool $optional=false)use($fields):string{
            $value=$fields[$key]??null;
            if(!is_string($value)||preg_match('//u',$value)!==1||strlen($value)>$max||(!$optional&&trim($value)==='')||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value))throw new \InvalidArgumentException('Ongeldig of ontbrekend kennisveld: '.$key.'.');
            return trim($value);
        };
        $title=$read('title',255);$reference=$read('source',1000);
        $cycle=$read('cycle_years',3);$price=$read('unit_cost_euros',14,true);$priceYear=$read('price_year',4,true);
        $fallback=$read('building_year_fallback',1);
        if(!preg_match('/^(0|[1-9][0-9]{0,2})$/D',$cycle)||!in_array($fallback,['0','1'],true)
            ||($price==='')!==($priceYear==='')||($priceYear!==''&&!preg_match('/^[0-9]{4}$/D',$priceYear)))throw new \InvalidArgumentException('Ongeldige cyclus, terugval of bronprijs.');
        $defect=$read('defect_code',100,true);
        $rule=['schema'=>'mjop_advice_v1','classification'=>$read('classification',100),'material'=>$read('material',180),
            'description'=>$read('description',2000),'unit'=>$read('unit',30),'kind'=>$read('kind',30),
            'defect_code'=>$defect===''?null:$defect,'cycle_years'=>(int)$cycle,'cycle_basis'=>$read('cycle_basis',20),
            'building_year_fallback'=>$fallback==='1','unit_cost_cents'=>$price===''?null:OfficeMaintenanceActions::hundredths($price),
            'price_year'=>$priceYear===''?null:(int)$priceYear];
        $content=json_encode($rule,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        OfficeMaintenanceAdvice::rule(['content'=>$content]);
        return $this->store->create((string)$actor,'project',(string)$project,$domain,$title,$content,$reference);
    }

    public function workspace(int $actor,int $building,array $query): array
    {
        $result=['enabled'=>self::enabled(),'projects'=>[],'project'=>null,'domain'=>'inspection','catalogue'=>[],'selected'=>null,'error'=>''];
        if (!$result['enabled']) return $result;
        $result['projects']=$this->projects($actor,$building);
        $project=$query['knowledge_project']??'';
        $domain=$query['knowledge_domain']??'inspection';
        $token=$query['knowledge_source']??'';
        if (!is_string($project)||!is_string($domain)||!is_string($token)||!in_array($domain,self::DOMAINS,true)) {
            throw new DomainException('Ongeldige kennisselectie.');
        }
        $result['domain']=$domain;
        if ($project==='') {
            if ($token!=='') throw new DomainException('Kies eerst een project.');
            return $result;
        }
        if (!preg_match('/^[1-9][0-9]*$/D',$project) || !is_int($projectId=filter_var($project,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))
            || !in_array($projectId,array_column($result['projects'],'id'),true)) throw new DomainException('Kennisproject niet toegankelijk.');
        $result['project']=$projectId;
        $result['can_create']=$this->canCreate($actor,$building,$projectId,$domain);
        $result['catalogue']=$this->catalogue($actor,$building,$projectId,$domain);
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

    /** At most 100 current approved sources, as in the existing knowledge store. */
    public function catalogue(int $actor,int $building,int $project,string $domain): array
    {
        $this->authorize($actor,$building,$project,$domain);
        $rows=$this->store->approved((string)$actor,'project',(string)$project,$domain);
        return array_map(static fn(array $row):array=>[
            'id'=>$row['knowledge_id'],'revision'=>(int)$row['revision'],
            'title'=>$row['title'],'source'=>$row['source_reference'],
            'domain'=>$row['domain_code'],'sha256'=>$row['content_sha256'],
        ],$rows);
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
