<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use RuntimeException;

/**
 * Planner-authorized overtime decisions only. No presence, approval or finance
 * writes. A team decision is a snapshot of selected persons. Individual and
 * team decisions have independent revisions; the individual decision prevails.
 */
final class OfficeInzetOvertimeGrants
{
    public static function save(PDO $db,int $project,string $date,array $personIds,string $end,string $scope,string $actor,string $reason,array $manageableProjects,int|array $expectedRevision=0): void
    {
        self::validate($project,$date,$personIds,$end,$scope,$actor,$reason,$manageableProjects);
        $persons=array_values(array_unique($personIds));sort($persons,SORT_NUMERIC);
        $revisions=[];
        foreach($persons as $person) {
            $rev=is_array($expectedRevision)?($expectedRevision[$person]??null):$expectedRevision;
            if(!is_int($rev)||$rev<0)throw new DomainException('Ongeldige revisie');
            $revisions[$person]=$rev;
        }
        $db->beginTransaction();
        try {
            self::assertManage($db,$actor,$project,true);
            foreach($persons as $person) {
                $member=$db->prepare('SELECT p.id FROM office_inzet_project_team t JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1 WHERE t.project_id=? AND t.person_id=? FOR UPDATE');
                $member->execute([$project,$person]);
                if(!$member->fetchColumn())throw new DomainException('Medewerker niet actief in projectploeg');
                $q=$db->prepare('SELECT revision FROM office_inzet_overtime_grants WHERE project_id=? AND work_date=? AND person_id=? AND scope=? FOR UPDATE');
                $q->execute([$project,$date,$person,$scope]);
                $existing=$q->fetchColumn();
                $revision=$existing===false?0:(int)$existing;
                if($revision!==$revisions[$person])throw new RuntimeException('Overwerkvrijgave gewijzigd; ververs de planning');
                $write=$db->prepare('INSERT INTO office_inzet_overtime_grants(project_id,work_date,person_id,end_time,scope,reason,actor,revision,revoked_at) VALUES(?,?,?,?,?,?,?,1,NULL) ON DUPLICATE KEY UPDATE end_time=VALUES(end_time),reason=VALUES(reason),actor=VALUES(actor),revision=revision+1,revoked_at=NULL');
                $write->execute([$project,$date,$person,$end.':00',$scope,trim($reason),$actor]);
                self::audit($db,$project,$date,$person,'grant',$end.':00',$scope,$actor,trim($reason),$revision+1);
            }
            $db->commit();
        } catch (\Throwable $error) {
            if($db->inTransaction())$db->rollBack();
            throw $error;
        }
    }

    /** Revoke only the selected scope; the other active scope, if any, remains. */
    public static function revoke(PDO $db,int $project,string $date,int $person,string $actor,string $reason,array $manageableProjects,int $expectedRevision,string $scope='individual'): void
    {
        self::validateIdentity($project,$date,[$person],$scope,$actor,$reason,$manageableProjects);
        if($expectedRevision<1)throw new DomainException('Ongeldige revisie');
        $db->beginTransaction();
        try {
            self::assertManage($db,$actor,$project,true);
            $q=$db->prepare('SELECT revision,end_time,revoked_at FROM office_inzet_overtime_grants WHERE project_id=? AND work_date=? AND person_id=? AND scope=? FOR UPDATE');
            $q->execute([$project,$date,$person,$scope]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row || (int)$row['revision']!==$expectedRevision)throw new RuntimeException('Overwerkvrijgave gewijzigd; ververs de planning');
            if($row['revoked_at']!==null)throw new DomainException('Overwerkvrijgave is al ingetrokken');
            $db->prepare('UPDATE office_inzet_overtime_grants SET revoked_at=UTC_TIMESTAMP(),actor=?,reason=?,revision=revision+1 WHERE project_id=? AND work_date=? AND person_id=? AND scope=?')->execute([$actor,trim($reason),$project,$date,$person,$scope]);
            self::audit($db,$project,$date,$person,'revoke',(string)$row['end_time'],$scope,$actor,trim($reason),$expectedRevision+1);
            $db->commit();
        } catch (\Throwable $error) {
            if($db->inTransaction())$db->rollBack();
            throw $error;
        }
    }

    private static function audit(PDO $db,int $project,string $date,int $person,string $action,string $end,string $scope,string $actor,string $reason,int $revision): void
    {
        $db->prepare('INSERT INTO office_inzet_overtime_audit(project_id,work_date,person_id,action,end_time,scope,actor,reason,revision) VALUES(?,?,?,?,?,?,?,?,?)')
           ->execute([$project,$date,$person,$action,$end,$scope,$actor,$reason,$revision]);
    }

    /** Project row and membership locked during mutation; actual ACL rechecked. */
    private static function assertManage(PDO $db,string $actor,int $project,bool $lock=false): void
    {
        $q=$db->prepare("SELECT p.id FROM office_projects p JOIN office_project_memberships m ON m.project_id=p.id JOIN office_operator_accounts a ON a.id=m.operator_id WHERE p.id=? AND m.operator_id=? AND m.permission='manage' AND a.active=1".($lock?' FOR UPDATE':''));
        $q->execute([$project,$actor]);
        if(!$q->fetchColumn())throw new DomainException('Geen projectbeheerrecht');
    }

    /** Includes revoked rows for the manager's planning history. */
    public static function listForPlanning(PDO $db,int $project,string $from,string $until,array $manageableProjects,string $actor): array
    {
        if($project<1||!in_array($project,$manageableProjects,true))throw new DomainException('Geen projectbeheerrecht');
        self::assertManage($db,$actor,$project);
        $start=self::day($from);$end=self::day($until);
        if($end<$start||$end>$start->modify('+6 days'))throw new DomainException('Ongeldige planningsperiode');
        $q=$db->prepare("SELECT project_id,work_date,person_id,TIME_FORMAT(end_time,'%H:%i') AS end_time,scope,reason,actor,revision,revoked_at FROM office_inzet_overtime_grants WHERE project_id=? AND work_date BETWEEN ? AND ? ORDER BY work_date,person_id,scope");
        $q->execute([$project,$from,$until]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Bounded history, visible only to the current project manager. */
    public static function historyForPlanning(PDO $db,int $project,string $date,string $actor): array
    {
        self::day($date);
        self::assertManage($db,$actor,$project);
        $q=$db->prepare("SELECT person_id,action,scope,TIME_FORMAT(end_time,'%H:%i') AS end_time,actor,reason,revision,created_at FROM office_inzet_overtime_audit WHERE project_id=? AND work_date=? ORDER BY id DESC LIMIT 100");
        $q->execute([$project,$date]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caller supplies only its server-authorized project scope. */
    public static function authorizedForDay(PDO $db,string $date,array $projectIds): array
    {
        self::day($date);
        if(!$projectIds)return [];
        if(count($projectIds)>100||count(array_filter($projectIds,static fn($v)=>is_int($v)&&$v>0))!==count($projectIds))throw new DomainException('Ongeldige projectscope');
        $q=$db->prepare("SELECT g.project_id,g.person_id,g.scope,TIME_FORMAT(g.end_time,'%H:%i') AS end_label FROM office_inzet_overtime_grants g JOIN office_inzet_project_team t ON t.project_id=g.project_id AND t.person_id=g.person_id JOIN office_inzet_people p ON p.id=g.person_id AND p.active=1 WHERE g.work_date=? AND g.revoked_at IS NULL AND g.project_id IN (".implode(',',array_fill(0,count($projectIds),'?')).')');
        $q->execute(array_merge([$date],$projectIds));
        $result=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$result[(int)$row['project_id'].':'.(int)$row['person_id']][]=['scope'=>$row['scope'],'end'=>$row['end_label']];
        return $result;
    }

    private static function day(string $date): DateTimeImmutable
    {
        $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Brussels'));
        if(!$day||$day->format('Y-m-d')!==$date||$date<'2020-01-01'||$date>'2100-12-31')throw new DomainException('Ongeldige werkdatum');
        return $day;
    }

    private static function validateIdentity(int $project,string $date,array $persons,string $scope,string $actor,string $reason,array $manageable): void
    {
        if($project<1||!in_array($project,$manageable,true))throw new DomainException('Geen projectbeheerrecht');
        if(!$persons||count($persons)>100||count(array_filter($persons,static fn($v)=>is_int($v)&&$v>0))!==count($persons))throw new DomainException('Ongeldige medewerkerselectie');
        self::day($date);
        if(!in_array($scope,['team','individual'],true)||trim($actor)===''||trim($reason)===''||strlen($actor)>128||strlen(trim($reason))>500)throw new DomainException('Verantwoordelijke en reden vereist');
        if($scope==='individual'&&count(array_unique($persons))!==1)throw new DomainException('Individuele vrijgave vereist precies een medewerker');
    }

    private static function validate(int $project,string $date,array $persons,string $end,string $scope,string $actor,string $reason,array $manageable): void
    {
        self::validateIdentity($project,$date,$persons,$scope,$actor,$reason,$manageable);
        require_once __DIR__.'/OfficeInzetLiveClock.php';
        require_once __DIR__.'/OfficeInzetOvertimeWindow.php';
        $day=self::day($date);
        $window=OfficeInzetLiveClock::dayWindow($day);
        OfficeInzetOvertimeWindow::resolve($day,$window['end_label'],[['scope'=>$scope,'end'=>$end]]);
    }
}
