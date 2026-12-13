<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

use PDO;
use DomainException;
use RuntimeException;
use Throwable;

require_once __DIR__.'/OfficeInnovationIdea.php';
require_once __DIR__.'/OfficeInnovationIdeaSchema.php';
require_once __DIR__.'/OfficeTestSiteAdministratorAccess.php';

/** CompanyControl/MySQL is the authoritative store for internal innovation ideas. */
final class OfficeInnovationIdeaRepository
{
    public function __construct(private readonly PDO $db) {}

    private function requireSchema(): void
    {
        if (!OfficeInnovationIdeaSchema::ready($this->db)) {
            throw new RuntimeException('Ideeënbus-schema is niet geïnstalleerd of wijkt af.');
        }
    }

    private function admin(string $operatorId): bool
    {
        return (new OfficeTestSiteAdministratorAccess($this->db))->isAuthorized($operatorId,true);
    }

    private static function compareText(string $value): string
    {
        $value=trim($value);
        $value=function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
        $value=preg_replace('/\s+/u',' ',$value)??$value;
        return trim($value);
    }

    public function create(string $operatorId, array $payload): array
    {
        $this->requireSchema();
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D',$operatorId)
            || (int)($payload['created_by_operator_id']??0)!==(int)$operatorId
            || !is_string($payload['idea_uuid']??null)
            || !preg_match('/\A[a-f0-9]{32}\z/D',$payload['idea_uuid'])
            || !isset(OfficeInnovationIdea::CATEGORIES[$payload['category']??''])
            || !is_string($payload['title']??null) || !is_string($payload['problem']??null)
            || !is_string($payload['proposal']??null) || !is_string($payload['expected_benefit']??null)
            || !is_bool($payload['allow_duplicate']??null)) {
            throw new DomainException('Ongeldige ideegegevens.');
        }
        $this->db->beginTransaction();
        try {
            if (!$payload['allow_duplicate']) {
                $q=$this->db->prepare('SELECT idea_uuid,title,problem,status FROM office_innovation_ideas
                    WHERE created_by_operator_id=? AND category=? ORDER BY created_at DESC,id DESC LIMIT 100');
                $q->execute([(int)$operatorId,$payload['category']]);
                $matches=[];
                $title=self::compareText($payload['title']);
                $problem=self::compareText($payload['problem']);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (self::compareText($row['title'])===$title || self::compareText($row['problem'])===$problem) {
                        $matches[]=['id'=>$row['idea_uuid'],'title'=>$row['title'],'status'=>$row['status']];
                        if (count($matches)===5) break;
                    }
                }
                if ($matches!==[]) {
                    $this->db->rollBack();
                    return ['ok'=>true,'id'=>$payload['idea_uuid'],'duplicate'=>true,'matches'=>$matches];
                }
            }
            $q=$this->db->prepare('INSERT INTO office_innovation_ideas
                (idea_uuid,created_by_operator_id,category,title,problem,proposal,expected_benefit,
                 status,priority,assessment,decision_reason,revision)
                VALUES (?,?,?,?,?,?,?,\'new\',\'normal\',\'\',\'\',1)');
            $q->execute([
                $payload['idea_uuid'],(int)$operatorId,$payload['category'],$payload['title'],
                $payload['problem'],$payload['proposal'],$payload['expected_benefit']
            ]);
            $ideaId=(int)$this->db->lastInsertId();
            $event=$this->db->prepare('INSERT INTO office_innovation_idea_events
                (event_uuid,idea_id,revision,action,from_status,to_status,assessment,reason,priority,operator_id)
                VALUES (?,?,1,\'created\',\'\',\'new\',\'\',\'\',\'normal\',?)');
            $event->execute([$payload['idea_uuid'],$ideaId,(int)$operatorId]);
            $this->db->commit();
            return ['ok'=>true,'id'=>$payload['idea_uuid'],'status'=>'new','revision'=>1];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Server-owned, current, administrator-only context for read-only feasibility preparation. */
    public function feasibilityContext(string $operatorId,string $uuid,int $revision): array
    {
        $this->requireSchema();
        if(!$this->admin($operatorId)||!preg_match('/\A[1-9][0-9]{0,18}\z/D',$operatorId)
            ||!preg_match('/\A[a-f0-9]{32}\z/D',$uuid)||$revision<1) {
            throw new DomainException('Geen bevoegdheid voor haalbaarheidsonderzoek.');
        }
        $q=$this->db->prepare('SELECT category,status,revision FROM office_innovation_ideas WHERE idea_uuid=?');
        $q->execute([$uuid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if($row===false||(int)$row['revision']!==$revision||!isset(OfficeInnovationIdea::CATEGORIES[$row['category']])) {
            throw new DomainException('Het idee is gewijzigd of niet beschikbaar.');
        }
        return ['category'=>$row['category'],'status'=>$row['status'],'revision'=>(int)$row['revision']];
    }

    public const PAGE_SIZE = 20;

    public function listForOperator(string $operatorId, int $requestedPage = 1): array
    {
        $this->requireSchema();
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D',$operatorId)) throw new DomainException('Ongeldige gebruiker.');
        $admin=$this->admin($operatorId);
        $scope=$admin?'':' WHERE created_by_operator_id=?';
        $params=$admin?[]:[(int)$operatorId];
        $counter=$this->db->prepare('SELECT status,COUNT(*) AS total FROM office_innovation_ideas'.$scope.' GROUP BY status');
        $counter->execute($params);
        $counts=array_fill_keys(array_keys(OfficeInnovationIdea::STATES),0);
        $total=0;
        foreach($counter->fetchAll(PDO::FETCH_ASSOC) as $row){
            if (!array_key_exists($row['status'],$counts)) throw new RuntimeException('Onbekende ideestatus.');
            $counts[$row['status']]=(int)$row['total'];
            $total+=(int)$row['total'];
        }
        $pages=max(1,(int)ceil($total/self::PAGE_SIZE));
        $page=min(max(1,$requestedPage),$pages);
        $offset=($page-1)*self::PAGE_SIZE;
        $sql='SELECT id AS record_id,idea_uuid AS id,created_by_operator_id AS actor,category,title,problem,proposal,
            expected_benefit AS benefit,status,priority,assessment,decision_reason,revision,
            created_at AS created,updated_at AS updated FROM office_innovation_ideas'.$scope
            .' ORDER BY created_at DESC,id DESC LIMIT '.self::PAGE_SIZE.' OFFSET '.$offset;
        $q=$this->db->prepare($sql);
        $q->execute($params);
        $ideas=$q->fetchAll(PDO::FETCH_ASSOC);
        $history=$this->db->prepare('SELECT operator_id AS actor,from_status,to_status,assessment,reason,priority,revision,created_at AS created
            FROM office_innovation_idea_events WHERE idea_id=? ORDER BY revision DESC LIMIT 10');
        foreach($ideas as &$idea){
            $history->execute([(int)$idea['record_id']]);
            $idea['events']=$history->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($idea);
        return ['ideas'=>$ideas,'admin'=>$admin,'counts'=>$counts,'total'=>$total,'page'=>$page,'pages'=>$pages];
    }

    /** Latest explicitly saved web-note snapshot per criterion; not a verified evidence ledger.
     * Match the generated header exactly. This uses all stored revisions, not the ten-event UI tail. */
    public function researchArchive(string $operatorId,string $uuid,int $revision,array $criteria): array
    {
        $context=$this->feasibilityContext($operatorId,$uuid,$revision);
        if(count($criteria)>11)throw new DomainException('Ongeldige onderzoekscriteria.');
        $q=$this->db->prepare('SELECT e.revision,e.created_at AS created,e.assessment
            FROM office_innovation_idea_events e JOIN office_innovation_ideas i ON i.id=e.idea_id
            WHERE i.idea_uuid=? AND i.revision=? AND e.revision<=i.revision
            AND BINARY SUBSTRING_INDEX(e.assessment,CHAR(10),1)=?
            AND BINARY SUBSTRING_INDEX(SUBSTRING_INDEX(e.assessment,CHAR(10),3),CHAR(10),-1)=?
            ORDER BY e.revision DESC LIMIT 1');
        $rows=[];
        foreach($criteria as $key=>$label){
            if(!is_string($key)||!is_string($label)||strlen($label)>120||preg_match('/[\r\n]/',$label))
                throw new DomainException('Ongeldig onderzoekscriterium.');
            $q->execute([$uuid,$revision,'WEBONDERZOEK — concept; bronnen nog niet onafhankelijk gecontroleerd','Criterium: '.$label]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if($row!==false)$rows[$key]=$row;
        }
        if($this->feasibilityContext($operatorId,$uuid,$revision)!==$context)
            throw new DomainException('Het onderzoek is gewijzigd. Vernieuw het dossier.');
        return $rows;
    }

    /** Latest explicitly saved, recognizable manual scenario; not a verified finance record. */
    public function savedBusinessCase(string $operatorId,string $uuid,int $revision): ?array
    {
        $context=$this->feasibilityContext($operatorId,$uuid,$revision);
        $q=$this->db->prepare('SELECT e.revision,e.created_at AS created,e.assessment
            FROM office_innovation_idea_events e JOIN office_innovation_ideas i ON i.id=e.idea_id
            WHERE i.idea_uuid=? AND i.revision=? AND e.revision<=i.revision
            AND BINARY SUBSTRING_INDEX(e.assessment,CHAR(10),1)=?
            ORDER BY e.revision DESC LIMIT 1');
        $q->execute([$uuid,$revision,OfficeInnovationIdea::BUSINESSCASE_HEADER]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if($this->feasibilityContext($operatorId,$uuid,$revision)!==$context)
            throw new DomainException('De businesscase is gewijzigd. Vernieuw het dossier.');
        return $row===false?null:$row;
    }

    public function transition(string $operatorId, array $payload): array
    {
        $this->requireSchema();
        if (!$this->admin($operatorId)) throw new DomainException('Geen bevoegdheid om ideeën te beoordelen.');
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D',$operatorId)
            || (int)($payload['actor_operator_id']??0)!==(int)$operatorId
            || !preg_match('/\A[a-f0-9]{32}\z/D',(string)($payload['idea_uuid']??''))
            || !preg_match('/\A[a-f0-9]{32}\z/D',(string)($payload['event_uuid']??''))
            || !isset(OfficeInnovationIdea::STATES[$payload['status']??''])
            || !isset(OfficeInnovationIdea::PRIORITIES[$payload['priority']??''])
            || !is_int($payload['expected_revision']??null) || $payload['expected_revision']<1
            || !is_string($payload['assessment']??null) || strlen($payload['assessment'])>4000
            || !is_string($payload['reason']??null) || strlen($payload['reason'])>2000) {
            throw new DomainException('Ongeldige beoordelingsgegevens.');
        }
        $this->db->beginTransaction();
        try {
            $duplicate=$this->db->prepare('SELECT idea_id,revision,to_status,assessment,reason,priority,operator_id
                FROM office_innovation_idea_events WHERE event_uuid=?');
            $duplicate->execute([$payload['event_uuid']]);
            $priorEvent=$duplicate->fetch(PDO::FETCH_ASSOC);
            if ($priorEvent!==false) {
                $idea=$this->db->prepare('SELECT idea_uuid FROM office_innovation_ideas WHERE id=?');
                $idea->execute([(int)$priorEvent['idea_id']]);
                $uuid=$idea->fetchColumn();
                $same=$uuid===$payload['idea_uuid'] && (int)$priorEvent['operator_id']===(int)$operatorId
                    && $priorEvent['to_status']===$payload['status'] && $priorEvent['assessment']===$payload['assessment']
                    && $priorEvent['reason']===$payload['reason'] && $priorEvent['priority']===$payload['priority'];
                if (!$same) throw new DomainException('Besluit-ID is al gebruikt.');
                $this->db->commit();
                return ['ok'=>true,'idea_id'=>$payload['idea_uuid'],'status'=>$priorEvent['to_status'],
                    'revision'=>(int)$priorEvent['revision'],'idempotent'=>true];
            }
            $q=$this->db->prepare('SELECT id,status,revision FROM office_innovation_ideas WHERE idea_uuid=? FOR UPDATE');
            $q->execute([$payload['idea_uuid']]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException('Idee niet gevonden.');
            if ((int)$row['revision']!==$payload['expected_revision']) throw new DomainException('Idee is intussen gewijzigd. Vernieuw het overzicht.');
            $from=(string)$row['status'];$to=(string)$payload['status'];
            if ($from!==$to && !in_array($to,OfficeInnovationIdea::TRANSITIONS[$from]??[],true)) {
                throw new DomainException('Deze statusovergang is niet toegestaan.');
            }
            if (in_array($to,['decision','approved','deferred','rejected'],true)&&strlen(trim($payload['reason']))<5) {
                throw new DomainException('Leg de beoordeling of besluitreden vast.');
            }
            $revision=(int)$row['revision']+1;
            $update=$this->db->prepare('UPDATE office_innovation_ideas SET status=?,priority=?,assessment=?,
                decision_reason=?,revision=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND revision=?');
            $update->execute([$to,$payload['priority'],$payload['assessment'],$payload['reason'],
                $revision,(int)$row['id'],(int)$row['revision']]);
            if ($update->rowCount()!==1) throw new DomainException('Revisieconflict.');
            $event=$this->db->prepare('INSERT INTO office_innovation_idea_events
                (event_uuid,idea_id,revision,action,from_status,to_status,assessment,reason,priority,operator_id)
                VALUES (?,?,?,?,?,?,?,?,?,?)');
            $event->execute([$payload['event_uuid'],(int)$row['id'],$revision,'review',$from,$to,
                $payload['assessment'],$payload['reason'],$payload['priority'],(int)$operatorId]);
            $this->db->commit();
            return ['ok'=>true,'idea_id'=>$payload['idea_uuid'],'status'=>$to,'revision'=>$revision];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
