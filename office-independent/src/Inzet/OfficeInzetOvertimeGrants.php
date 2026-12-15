<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use RuntimeException;

/**
 * Persist planner-authorized overtime decisions; never approves hours.
 * Caller MUST enforce Office ACL, CSRF and manageable project scope.
 * Schema is deployed separately, never from a request.
 */
final class OfficeInzetOvertimeGrants
{
    public static function save(PDO $db, int $project, string $date, array $personIds, string $end, string $scope, string $actor, string $reason, array $manageableProjects, int $expectedRevision = 0): void
    {
        self::validate($project,$date,$personIds,$end,$scope,$actor,$reason,$manageableProjects);
        $db->beginTransaction();
        try {
            foreach(array_unique($personIds) as $person) {
                $member=$db->prepare('SELECT 1 FROM office_inzet_project_team t JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1 WHERE t.project_id=? AND t.person_id=?');
                $member->execute([$project,$person]);
                if(!$member->fetchColumn())throw new DomainException('Medewerker niet actief in projectploeg');
                $q=$db->prepare('SELECT revision FROM office_inzet_overtime_grants WHERE project_id=? AND work_date=? AND person_id=? FOR UPDATE');
                $q->execute([$project,$date,$person]);
                $existing=$q->fetchColumn();
                $revision=$existing===false?0:(int)$existing;
                if($revision!==$expectedRevision)throw new RuntimeException('Overwerkvrijgave gewijzigd; ververs de planning');
                $write=$db->prepare('INSERT INTO office_inzet_overtime_grants(project_id,work_date,person_id,end_time,scope,reason,actor,revision,revoked_at) VALUES(?,?,?,?,?,?,?,1,NULL) ON DUPLICATE KEY UPDATE end_time=VALUES(end_time),scope=VALUES(scope),reason=VALUES(reason),actor=VALUES(actor),revision=revision+1,revoked_at=NULL');
                $write->execute([$project,$date,$person,$end.':00',$scope,$reason,$actor]);
                $audit=$db->prepare('INSERT INTO office_inzet_overtime_audit(project_id,work_date,person_id,action,end_time,scope,actor,reason,revision) VALUES(?,?,?,?,?,?,?,?,?)');
                $audit->execute([$project,$date,$person,'grant',$end.':00',$scope,$actor,$reason,$revision+1]);
            }
            $db->commit();
        } catch (\Throwable $error) {
            if($db->inTransaction())$db->rollBack();
            throw $error;
        }
    }

    public static function revoke(PDO $db,int $project,string $date,int $person,string $actor,string $reason,array $manageableProjects,int $expectedRevision): void
    {
        self::validate($project,$date,[$person],'18:01','individual',$actor,$reason,$manageableProjects);
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT revision,end_time,scope,revoked_at FROM office_inzet_overtime_grants WHERE project_id=? AND work_date=? AND person_id=? FOR UPDATE');
            $q->execute([$project,$date,$person]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row || (int)$row['revision']!==$expectedRevision)throw new RuntimeException('Overwerkvrijgave gewijzigd; ververs de planning');
            if($row['revoked_at']!==null)throw new DomainException('Overwerkvrijgave is al ingetrokken');
            $db->prepare('UPDATE office_inzet_overtime_grants SET revoked_at=NOW(),actor=?,reason=?,revision=revision+1 WHERE project_id=? AND work_date=? AND person_id=?')->execute([$actor,$reason,$project,$date,$person]);
            $db->prepare('INSERT INTO office_inzet_overtime_audit(project_id,work_date,person_id,action,end_time,scope,actor,reason,revision) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$project,$date,$person,'revoke',$row['end_time'],$row['scope'],$actor,$reason,$expectedRevision+1]);
            $db->commit();
        } catch (\Throwable $error) {
            if($db->inTransaction())$db->rollBack();
            throw $error;
        }
    }

    /**
     * Read planner decisions only for projects the caller is authorized to manage.
     * Includes revoked entries so the weekplanning can show their audit state.
     * Caller must enforce Office session and read authorization.
     * @return list<array<string,mixed>>
     */
    public static function listForPlanning(PDO $db, int $project, string $from, string $until, array $manageableProjects): array
    {
        if ($project < 1 || !in_array($project, $manageableProjects, true)) {
            throw new DomainException('Geen projectbeheerrecht');
        }
        $zone = new DateTimeZone('Europe/Brussels');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $until, $zone);
        if (!$start || $start->format('Y-m-d') !== $from ||
            !$end || $end->format('Y-m-d') !== $until ||
            $end < $start || $end > $start->modify('+6 days')) {
            throw new DomainException('Ongeldige planningsperiode');
        }
        $query = $db->prepare(
            'SELECT project_id,work_date,person_id,TIME_FORMAT(end_time,\'%H:%i\') AS end_time,scope,reason,actor,revision,revoked_at '
            .'FROM office_inzet_overtime_grants WHERE project_id=? AND work_date BETWEEN ? AND ? '
            .'ORDER BY work_date,person_id'
        );
        $query->execute([$project,$from,$until]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,list<array{scope:string,end:string}>> */
    public static function authorizedForDay(PDO $db,string $date,array $projectIds): array
    {
        if(!$projectIds)return [];
        if(count($projectIds)>100)throw new DomainException('Te brede projectscope');
        $q=$db->prepare('SELECT project_id,person_id,scope,TIME_FORMAT(end_time,\'%H:%i\') AS end_label FROM office_inzet_overtime_grants WHERE work_date=? AND revoked_at IS NULL AND project_id IN ('.implode(',',array_fill(0,count($projectIds),'?')).')');
        $q->execute(array_merge([$date],$projectIds));
        $result=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$result[(int)$row['project_id'].':'.(int)$row['person_id']][]=['scope'=>$row['scope'],'end'=>$row['end_label']];
        return $result;
    }

    private static function validate(int $project,string $date,array $persons,string $end,string $scope,string $actor,string $reason,array $manageable): void
    {
        if($project<1 || !in_array($project,$manageable,true))throw new DomainException('Geen projectbeheerrecht');
        if(!$persons || count($persons)>100 || count(array_filter($persons,static fn($v)=>is_int($v)&&$v>0))!==count($persons))throw new DomainException('Ongeldige medewerkerselectie');
        $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Brussels'));
        if(!$day || $day->format('Y-m-d')!==$date)throw new DomainException('Ongeldige werkdatum');
        if(!preg_match('/^(?:1[89]|2[0-3]):[0-5][0-9]$/D',$end)||$end<='18:00')throw new DomainException('Ongeldige overwerkeindtijd');
        if(!in_array($scope,['team','individual'],true)||trim($actor)===''||trim($reason)==='')throw new DomainException('Verantwoordelijke en reden vereist');
        if(strlen(trim($actor))>200 || strlen(trim($reason))>500)throw new DomainException('Verantwoordelijke of reden te lang');
        if($scope==='individual' && count(array_unique($persons))!==1)throw new DomainException('Individuele vrijgave vereist precies een medewerker');
    }
}
