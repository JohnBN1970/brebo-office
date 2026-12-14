<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;
use Brebo\Office\Documents\OfficeAiKnowledgeAccess;
use Brebo\Office\Documents\OfficeAiKnowledgeStore;

require_once __DIR__.'/LockedBaselineLines.php';
require_once __DIR__.'/ProjectActualsComparison.php';
require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
require_once dirname(__DIR__).'/Documents/OfficeAiKnowledgeAccess.php';
require_once dirname(__DIR__).'/Documents/OfficeAiKnowledgeStore.php';
require_once dirname(__DIR__).'/Inzet/OfficeInzetActualTime.php';

/** Explicit, idempotent transfer of a factual hours observation to the existing draft/review store. */
final class ProjectActualsKnowledge
{
    private OfficeAiKnowledgeAccess $access;
    public function __construct(private readonly PDO $db){$this->access=new OfficeAiKnowledgeAccess($db);}

    private function authorize(string $actor,int $project):void
    {
        if(getenv('OFFICE_TEST_WORK_BUDGET_PANEL_ENABLED')!=='enabled'
            ||!(new \Brebo\Office\Finance\OfficeFinanceAccess($this->db,$actor))->allows()
            ||!($this->access)($actor,'project',(string)$project,'create'))
            throw new DomainException('actuals_knowledge_access_denied');
    }

    public function prepare(string $actor,int $project,string $date):?array
    {
        $this->authorize($actor,$project);
        $baseline=(new LockedBaselineLines($this->db))->forProject($project);
        if($baseline===null||$baseline['execution_snapshot']===null)return null;
        if(getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')!=='enabled')return null;
        try{
            $clock=\Brebo\Office\Inzet\OfficeInzetActualTime::forProject($this->db,$actor,$project,$date);
        }catch(\Throwable $error){
            error_log('Office actuals reviewed clock unavailable: '.$error::class);
            return null;
        }
        return ProjectActualsComparison::knowledgeDraft(ProjectActualsComparison::build([
            'project_id'=>$project,'baseline_id'=>$baseline['baseline_id'],'baseline_version'=>$baseline['version_number'],
            'execution_snapshot'=>$baseline['execution_snapshot'],'cost_lines'=>$baseline['lines']
        ],$clock,null,$date));
    }

    public static function token(string $session,string $secret,int $project,string $hash):string
    {
        if($session===''||strlen($secret)<32||$project<1||preg_match('/^[a-f0-9]{64}$/D',$hash)!==1)
            throw new DomainException('actuals_knowledge_csrf_denied');
        return hash_hmac('sha256',json_encode(['actuals_knowledge_draft_v1',$session,$project,$hash],JSON_THROW_ON_ERROR),$secret);
    }

    public function save(string $actor,int $project,string $date,string $session,string $secret,string $hash,string $csrf,bool $confirmed):string
    {
        $this->authorize($actor,$project);
        if(!$confirmed||!hash_equals(self::token($session,$secret,$project,$hash),$csrf))
            throw new DomainException('actuals_knowledge_csrf_denied');
        if($this->db->inTransaction())throw new \LogicException('actuals_knowledge_outer_transaction');
        $this->db->beginTransaction();
        try{
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
            $q=$this->db->prepare('SELECT id FROM office_projects WHERE id=?'.$lock);$q->execute([$project]);
            if($q->fetchColumn()===false)throw new DomainException('actuals_knowledge_access_denied');
            $draft=$this->prepare($actor,$project,$date);
            if($draft===null||!hash_equals($draft['hash'],$hash))throw new DomainException('actuals_knowledge_stale');
            // No second knowledge register. An identical observation is never
            // duplicated or silently resurrected after withdrawal.
            $q=$this->db->prepare("SELECT DISTINCT knowledge_id FROM office_ai_knowledge_revisions
                WHERE scope_type='project' AND scope_id=? AND domain_code='calculation' AND source_reference=? LIMIT 2");
            $q->execute([(string)$project,$draft['source']]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
            if(count($ids)>1)throw new DomainException('actuals_knowledge_duplicate_source');
            $store=new OfficeAiKnowledgeStore($this->db,\Closure::fromCallable($this->access));
            $id=$ids[0]??$store->create($actor,'project',(string)$project,'calculation',$draft['title'],$draft['content'],$draft['source']);
            $this->db->commit();return (string)$id;
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }
}
