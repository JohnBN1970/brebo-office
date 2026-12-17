<?php
declare(strict_types=1);

namespace Brebo\Office\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Brebo\Office\Inzet\OfficeInzetCalendar;
use Brebo\Office\Inzet\OfficeInzetActualTime;
use Brebo\Office\Inzet\OfficeInzetHoursOverview;
use Brebo\Office\Inzet\OfficeApprovedHoursWeekRepository;
use Brebo\Office\Project\OfficeProjectPortfolioPlannedHours;

/** Week figures share the existing project ACL, planning, OnSite and approved ledger.
 * Closed net evidence is not an approval, and FTD claims are not additive time. */
final class OfficeLabourWeeks
{
    private static function readValue(callable $fn): mixed
    {
        try { return $fn(); } catch (\Throwable) { return null; }
    }

    /** @return list<array> ISO Monday and six bounded weekly read-side totals */
    public static function read(PDO $db,string $actor,?int $project=null,?DateTimeImmutable $selected=null,
        int $count=6,?DateTimeImmutable $now=null): array
    {
        if(!ctype_digit($actor)||(int)$actor<1||$count<1||$count>6||($project!==null&&$project<1))
            throw new \InvalidArgumentException('Ongeldige urencontext');
        require_once dirname(__DIR__).'/Inzet/OfficeInzetCalendar.php';
        require_once dirname(__DIR__).'/Inzet/OfficeInzetActualTime.php';
        require_once dirname(__DIR__).'/Inzet/OfficeApprovedHoursWeekRepository.php';
        require_once dirname(__DIR__).'/Project/OfficeProjectPortfolioPlannedHours.php';
        $now=($now??new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('Europe/Brussels'));
        $selected=($selected??$now)->setTimezone($now->getTimezone());
        $monday=OfficeInzetCalendar::monday((int)$selected->format('o'),(int)$selected->format('W'));
        $first=$monday->modify('-'.($count-1).' weeks');
        $q=$db->prepare("SELECT DISTINCT p.id FROM office_projects p
            JOIN office_project_memberships m ON m.project_id=p.id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.operator_id=? AND m.permission IN ('read','manage')"
            .($project===null?'':' AND p.id=?').' ORDER BY p.id');
        $q->execute($project===null?[$actor]:[$actor,$project]);
        $ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        if($ids===[]) return [];

        // Read each native project stream once; never silently truncate a portfolio.
        $evidence=null;
        if(getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled'&&count($ids)<=100) {
            $evidence=self::readValue(static function()use($db,$actor,$ids):array {
                $repo=new OfficeInzetHoursOverview($db);$out=[];
                foreach($ids as $id) {
                    $r=$repo->forProject($actor,$id);
                    if(!$r['available']||!array_key_exists('active',$r))throw new \DomainException('Geen native klokbron');
                    $out[$id]=$r;
                }
                return $out;
            });
        }
        // Decisions are linked by the actual event pair, not inferred from totals.
        $decisions=null;
        if($evidence!==null&&getenv('OFFICE_TEST_ONSITE_HOURS_APPROVAL_ENABLED')==='enabled') {
            $decisions=self::readValue(static function()use($db,$actor,$ids,$first,$monday):array {
                $placeholders=implode(',',array_fill(0,count($ids),'?'));
                $q=$db->prepare("SELECT d.project_id,d.person_id,d.in_event_id,d.out_event_id,d.status
                    FROM office_onsite_hours_decisions d WHERE d.project_id IN ($placeholders)
                    AND d.work_date>=? AND d.work_date<?
                    AND EXISTS(SELECT 1 FROM office_project_memberships m
                       JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                       WHERE m.project_id=d.project_id AND m.operator_id=? AND m.permission IN ('read','manage'))
                    LIMIT 30001");
                $q->execute(array_merge($ids,[$first->modify('-1 day')->format('Y-m-d'),$monday->modify('+7 days')->format('Y-m-d'),$actor]));
                $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                if(count($rows)>30000)throw new \DomainException('Beoordelingsbron onvolledig');
                $out=[];
                foreach($rows as $d) {
                    $key=self::pair($d);
                    if(isset($out[$key])||!in_array($d['status'],['approved','rejected'],true))throw new \DomainException('Ongeldige beoordelingsbron');
                    $out[$key]=$d['status'];
                }
                return $out;
            });
        }
        $approved=new OfficeApprovedHoursWeekRepository($db);
        $rows=[];
        for($i=0;$i<$count;$i++) {
            $day=$first->modify('+'.$i.' weeks');$year=(int)$day->format('o');$week=(int)$day->format('W');
            $planned=self::readValue(fn()=>OfficeProjectPortfolioPlannedHours::forWeek($db,$actor,$year,$week,$project));
            $accepted=self::readValue(fn()=>$approved->forOperatorWeek($actor,$year,$week,$project,true));
            $clock=$evidence===null?null:self::readValue(fn()=>self::clock($evidence,$day,$now,$decisions));
            $ftd=null;
            // The existing FTD reader checks its complete configured scope and stricter grants.
            // A project's subset may not be the entire configured FTD scope: never bypass it.
            if($project===null&&$evidence!==null&&getenv('OFFICE_TEST_FTD_WEEK_READ_ENABLED')==='enabled') {
                require_once dirname(__DIR__).'/Inzet/OfficeFtdWeekSource.php';
                $ftd=self::readValue(fn()=>\Brebo\Office\Inzet\OfficeFtdWeekSource::read($db,$actor,$ids,$year,$week,$evidence,$now->getTimestamp()));
            }
            $rows[]=['monday'=>$day,'year'=>$year,'week'=>$week,'planned'=>$planned,
                'actual'=>$clock['actual']??null,'incomplete'=>$clock['incomplete']??null,
                'active'=>$clock['active']??null,'anomalies'=>$clock['anomalies']??null,
                'pending'=>$clock['pending']??null,'rejected'=>$clock['rejected']??null,'approved'=>$accepted,
                'written'=>($ftd['source_fresh']??false)===true?($ftd['totals']['written_seconds']??null):null,
                'ftd_mismatch'=>($ftd['source_fresh']??false)===true?(int)($ftd['counts']['outside_margin']??0):null,
                'ftd_review'=>($ftd['source_review_required']??false)===true,
                'ongoing'=>$day->modify('+7 days')>$now];
        }
        return $rows;
    }

    private static function pair(array $row): string
    {
        return hash('sha256',implode('|',[$row['project_id'],$row['person_id'],$row['in_event_id'],$row['out_event_id']]));
    }

    /** Exact closed net seconds. Partial days are never substituted by zero.
     * An open registration today is not automatically an erroneous hour. */
    public static function clock(array $evidence,DateTimeImmutable $monday,DateTimeImmutable $now,?array $decisions=null): array
    {
        require_once dirname(__DIR__).'/Inzet/OfficeInzetActualTime.php';
        $start=$monday->getTimestamp();$end=$monday->modify('+7 days')->getTimestamp();
        $today=$now->setTime(0,0)->getTimestamp();$asOf=$now->getTimestamp();
        $days=OfficeInzetActualTime::closedWeekNetSeconds($evidence,$monday,$asOf);
        $known=0;$seconds=0;$incomplete=0;$priorUnknown=0;
        foreach($days as $person=>$dates)foreach($dates as $date=>$value) {
            if($value===null){++$incomplete;if($date<$now->format('Y-m-d'))++$priorUnknown;continue;}
            if(!is_int($value)||$value<0||$value>PHP_INT_MAX-$seconds)throw new \DomainException('Ongeldige netto kloktijd');
            ++$known;$seconds+=$value;
        }
        $active=0;$activePeople=[];$exceptions=0;$pending=$decisions===null?null:0;$rejected=$decisions===null?null:0;
        foreach($evidence as $result) {
            foreach($result['exceptions'] as $x) {
                if(($x['reason']??'')==='open_session')continue;
                // Undated exceptions cannot safely be assigned to any week.
                if(!isset($x['occurred_at']))continue;
                $at=OfficeInzetCalendar::timestamp((string)$x['occurred_at']);
                if($at>=$start&&$at<$end)++$exceptions;
            }
            foreach($result['active'] as $a) {
                $at=OfficeInzetCalendar::timestamp((string)$a['entered_at']);
                if($at>=$start&&$at<$end&&$at>=$today&&$at<=$asOf){++$active;$person=(int)$a['person_id'];$activePeople[$person]=($activePeople[$person]??0)+1;}
            }
            foreach($result['sessions'] as $s) {
                $a=OfficeInzetCalendar::timestamp((string)$s['started_at']);
                $b=OfficeInzetCalendar::timestamp((string)$s['ended_at']);
                if($a<$end&&$b>$start&&($b<=$a||$b>$asOf||$b-$a>86400))++$exceptions;
                // Review follows the departure week; a cross-boundary interval is counted once.
                if($decisions===null||$b<$start||$b>=$end||$b>$asOf||$b<=$a)continue;
                $state=$decisions[self::pair($s)]??null;
                if($state===null)++$pending;
                elseif($state==='rejected')++$rejected;
            }
        }
        $todayUnknown=0;
        foreach($days as $person=>$dates){
            $date=$now->format('Y-m-d');
            if(array_key_exists($date,$dates)&&$dates[$date]===null&&($activePeople[$person]??0)!==1)++$todayUnknown;
        }
        return ['actual'=>$incomplete>0&&$known===0?null:$seconds,'incomplete'=>$incomplete,
            'active'=>$active,'anomalies'=>$priorUnknown+$todayUnknown+$exceptions,'pending'=>$pending,'rejected'=>$rejected];
    }
}
