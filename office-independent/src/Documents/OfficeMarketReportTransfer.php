<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use DateTimeImmutable;
use DomainException;
use PDO;
use Brebo\Office\Project\OfficeNativeProjectAccess;

require_once __DIR__.'/OfficeMarketWeekReport.php';
require_once __DIR__.'/OfficeReportContextGate.php';
require_once __DIR__.'/OfficeReportProjectAuthorization.php';
require_once __DIR__.'/OfficeReportCentralAccess.php';
require_once __DIR__.'/OfficeReportDraftStore.php';
require_once __DIR__.'/OfficePdoReportDraftStore.php';
require_once __DIR__.'/OfficeReportDraftService.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';

/** One immutable market snapshot -> one native report draft in an explicitly selected existing project archive. */
final class OfficeMarketReportTransfer
{
    private readonly OfficeMarketMonitor $monitor;
    private readonly OfficeMarketReview $review;
    private readonly OfficeReportProjectAuthorization $projectAuth;
    private readonly OfficeReportCentralAccess $central;
    private readonly OfficeReportDraftService $drafts;

    public function __construct(private readonly PDO $db){
        $this->monitor=new OfficeMarketMonitor($db);
        $this->review=new OfficeMarketReview($db);
        $this->projectAuth=new OfficeReportProjectAuthorization(new OfficeNativeProjectAccess($db));
        $this->central=new OfficeReportCentralAccess($db);
        $gate=new OfficeReportContextGate(fn(string $actor,string $type,string $id,string $action):bool=>
            $this->projectAuth->__invoke($actor,$type,$id,$action)
            &&$this->central->__invoke($actor,'report.submit',$type,$id));
        $this->drafts=new OfficeReportDraftService($gate,new OfficePdoReportDraftStore($db));
    }
    public function canStart(string $actor):bool{
        foreach(['OFFICE_TEST_REPORT_STUDIO_ENABLED','OFFICE_TEST_REPORT_SCHEMA_VERIFIED',
            'OFFICE_TEST_REPORT_APPROVAL_ENABLED','OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED',
            'OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'] as $flag)
            if(getenv($flag)!=='enabled')return false;
        return $this->monitor->ready()&&$this->review->ready()&&$this->monitor->allows($actor,'report_create');
    }
    private function requireAccess(string $actor,int $project):void{
        if(!$this->canStart($actor)||$project<1
            ||!$this->projectAuth->__invoke($actor,'project',(string)$project,'edit')
            ||!$this->central->__invoke($actor,'report.submit','project',(string)$project))
            throw new DomainException('Marktmonitor- en native rapportagerechten voor dit project zijn vereist.');
    }
    private static function hash(array $data):string{
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    private function prepare(string $actor,DateTimeImmutable $week,int $snapshotId,int $project,string $expected):array{
        $this->requireAccess($actor,$project);
        if($snapshotId<1||!preg_match('/^[a-f0-9]{64}$/D',$expected))throw new \InvalidArgumentException('Ongeldig bronbewijs.');
        $snapshot=$this->review->snapshot($actor,$week,$snapshotId);
        if(!hash_equals($expected,$snapshot['metadata']['content_sha256']))throw new DomainException('Vastlegging gewijzigd.');
        $suffix=$this->db->inTransaction()&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT id,code,title FROM office_projects WHERE id=?'.$suffix);
        $q->execute([$project]);$destination=$q->fetch(PDO::FETCH_ASSOC);
        if(!$destination)throw new DomainException('Projectarchief niet beschikbaar.');
        $q=$this->db->prepare("SELECT m.operator_id,m.permission FROM office_project_memberships m
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.project_id=? AND m.permission IN ('read','manage') ORDER BY m.operator_id,m.permission".$suffix);
        $q->execute([$project]);$audience=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$audience)throw new DomainException('Projecttoegang niet beschikbaar.');
        $draft=OfficeMarketWeekReport::build($snapshot);
        // Keep the original snapshot untouched. Native issuance supplies the report
        // number; the body describes the actual evidentiary limits, not draft status.
        $draft['chapters'][0]['blocks'][0]['data']['text']='Managementinformatie uit de Markt- & Kennismonitor. Week eindigend '
            .$week->format('Y-m-d').' 08:00 Europe/Amsterdam. Geen definitieve juridische, technische of financiële vrijgave.';
        $draft['chapters'][0]['blocks'][]=['id'=>'market-studio-scope','type'=>'text','data'=>[
            'text'=>'Het gekozen projectdossier dient als archief voor deze algemene managementrapportage. Het is geen projectspecifieke impactanalyse.','style'=>'normal']];
        OfficeReportDraftValidator::validate($draft);
        $report='market-week-'.$snapshotId.'-'.$expected;
        $preview=['actor'=>$actor,'project_id'=>$project,'project_code'=>(string)$destination['code'],'project_title'=>(string)$destination['title'],
            'audience_count'=>count(array_unique(array_column($audience,'operator_id'))),'audience_sha256'=>self::hash($audience),
            'week'=>$week->format('Y-m-d'),'snapshot_id'=>$snapshotId,'source_sha256'=>$expected,
            'report_id'=>$report,'draft_sha256'=>self::hash($draft)];
        return ['preview'=>$preview,'draft'=>$draft];
    }
    public function preview(string $actor,DateTimeImmutable $week,int $snapshotId,int $project,string $expected):array{
        $data=$this->prepare($actor,$week,$snapshotId,$project,$expected);
        return $data['preview']+['preview_hash'=>self::hash($data['preview'])];
    }
    public function transfer(string $actor,DateTimeImmutable $week,int $snapshotId,int $project,string $expected,string $previewHash,bool $confirmed):array{
        if(!$confirmed||!preg_match('/^[a-f0-9]{64}$/D',$previewHash)||$this->db->inTransaction())
            throw new DomainException('Expliciet akkoord op de overdracht is vereist.');
        $this->db->beginTransaction();
        try{
            $data=$this->prepare($actor,$week,$snapshotId,$project,$expected);$preview=$data['preview'];
            if(!hash_equals(self::hash($preview),$previewHash))throw new DomainException('Project, toegang of bronbewijs gewijzigd; controleer de voorvertoning opnieuw.');
            $id=$preview['report_id'];
            $current=$this->drafts->read($actor,'project',(string)$project,$id);
            if($current!==null){
                // Even if the native report has since been edited, rejected or issued,
                // never overwrite it or manufacture another revision on repeat transfer.
                $q=$this->db->prepare("SELECT draft_json FROM office_report_draft_revisions
                    WHERE context_type='project' AND context_id=? AND report_id=? AND revision=1 FOR UPDATE");
                $q->execute([(string)$project,$id]);$original=$q->fetchColumn();
                if(!is_string($original)||!hash_equals(self::hash($data['draft']),self::hash(json_decode($original,true,512,JSON_THROW_ON_ERROR))))
                    throw new DomainException('Bestaande rapportidentiteit heeft ander bronbewijs.');
                $revision=$current['revision'];$created=false;
            }else{
                $revision=$this->drafts->save($actor,'project',(string)$project,$id,0,$data['draft']);$created=true;
            }
            $this->requireAccess($actor,$project);
            $this->db->commit();
            return ['project_id'=>$project,'report_id'=>$id,'revision'=>$revision,'created'=>$created];
        }catch(\Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
    }
}
