<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__.'/OfficeInzetStandardTime.php';
require_once __DIR__.'/OfficeInzetCalendar.php';
require_once __DIR__.'/OfficeInzetHoursOverview.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';

/** Read-side productivity evidence. It does not change approvals or financial postings. */
final class OfficeInzetActualTime
{
    /** Identify disputed arrivals even when a later departure closed the interval. */
    public static function disputed(array $evidence): array
    {
        $ids=[];
        foreach($evidence['exceptions']??[] as $exception) {
            if(isset($exception['open_event_id']))$ids[(string)$exception['open_event_id']]=true;
        }
        return $ids;
    }

    /** Overlapping source intervals are not independent worked time. */
    public static function overlaps(array $intervals): bool
    {
        usort($intervals,static fn($a,$b)=>$a[0]<=>$b[0]?:$a[1]<=>$b[1]);
        $end=null;
        foreach($intervals as [$start,$finish]) {
            if($end!==null&&$start<$end)return true;
            $end=$finish;
        }
        return false;
    }

    /** Exact closed net seconds per employee/local day for the visible project scope.
     * Unknown, disputed, overlapping and still-open days remain null.
     * The existing rounded week/approval sources are not changed. */
    public static function closedWeekNetSeconds(array $evidence,DateTimeImmutable $monday,int $asOf): array
    {
        $intervals=[];$invalid=[];
        foreach($evidence as $project) {
            if(empty($project['available'])||!array_key_exists('active',$project))throw new \DomainException('Native OnSite bron ontbreekt');
            $disputed=self::disputed($project);
            foreach($project['sessions'] as $s) {
                $person=(int)$s['person_id'];
                if($person<1)continue;
                $start=OfficeInzetCalendar::timestamp((string)$s['started_at']);
                $end=OfficeInzetCalendar::timestamp((string)$s['ended_at']);
                for($i=0;$i<7;$i++) {
                    $day=$monday->modify('+'.$i.' days');$date=$day->format('Y-m-d');
                    $from=max($start,$day->getTimestamp());$to=min($end,$day->modify('+1 day')->getTimestamp());
                    if($to<=$from)continue;
                    if($end>$asOf||$end-$start>86400||isset($disputed[(string)$s['in_event_id']]))$invalid[$person][$date]=true;
                    else $intervals[$person][$date][]=[$from,$to];
                }
            }
            foreach($project['active'] as $a) {
                $person=(int)$a['person_id'];
                if($person<1)continue;
                $start=OfficeInzetCalendar::timestamp((string)$a['entered_at']);
                for($i=0;$i<7;$i++) {
                    $day=$monday->modify('+'.$i.' days');
                    if($start<$day->modify('+1 day')->getTimestamp()&&$asOf>=$day->getTimestamp())
                        $invalid[$person][$day->format('Y-m-d')]=true;
                }
            }
        }
        $result=[];
        foreach($intervals as $person=>$dates)foreach($dates as $date=>$ranges) {
            if(isset($invalid[$person][$date])||self::overlaps($ranges)){$result[$person][$date]=null;continue;}
            $result[$person][$date]=array_sum(array_map(static fn($r)=>OfficeInzetStandardTime::measure($r[0],$r[1])['net_seconds'],$ranges));
        }
        foreach($invalid as $person=>$dates)foreach($dates as $date=>$unused)$result[$person][$date]=null;
        return $result;
    }

    /** Approved, paired evidence only. No rounded approved duration is used as actual time. */
    public static function forProject(PDO $db,string $actor,int $project,string $today): array
    {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$today,new DateTimeZone('Europe/Brussels'));
        if(!$date||$date->format('Y-m-d')!==$today)throw new \InvalidArgumentException('Ongeldige peildatum');
        $evidence=(new OfficeInzetHoursOverview($db))->forProject($actor,$project);
        if(!$evidence['available']||!array_key_exists('active',$evidence))throw new \DomainException('Native OnSite bron ontbreekt');
        $byPair=[];
        $disputed=self::disputed($evidence);
        foreach($evidence['sessions'] as $s) {
            $byPair[hash('sha256',$s['in_event_id'].'|'.$s['out_event_id'])]=$s;
        }
        $q=$db->prepare("SELECT d.in_event_id,d.out_event_id,d.person_id,d.work_date,d.reviewed_seconds
            FROM office_onsite_hours_decisions d
            WHERE d.project_id=? AND d.work_date<=? AND d.status='approved'
              AND EXISTS(SELECT 1 FROM office_project_memberships m
                  JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                  WHERE m.project_id=d.project_id AND m.operator_id=? AND m.permission IN ('read','manage'))
            ORDER BY d.work_date,d.in_event_id LIMIT 10001");
        $q->execute([$project,$today,$actor]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000)throw new \DomainException('Nacalculatiebron onvolledig');
        $gross=0;$pause=0;$net=0;$norm=0;$months=[];$seen=[];
        // Bind the exact reviewed clock pairs, not just totals (which can remain equal after a correction).
        $proof=hash_init('sha256');
        hash_update($proof,json_encode(['office-reviewed-clock-v1',$project,$today,OfficeInzetStandardTime::POLICY],JSON_THROW_ON_ERROR)."\n");
        foreach($rows as $d) {
            $key=hash('sha256',$d['in_event_id'].'|'.$d['out_event_id']);
            $s=$byPair[$key]??null;
            if($s===null||isset($seen[$key])||isset($disputed[(string)$d['in_event_id']])
                ||(int)$s['person_id']!==(int)$d['person_id']||(int)$s['project_id']!==$project) {
                throw new \DomainException('Beoordeelde klokbron vereist controle');
            }
            $seen[$key]=true;
            $start=OfficeInzetCalendar::timestamp((string)$s['started_at']);
            $end=OfficeInzetCalendar::timestamp((string)$s['ended_at']);
            if($start>=$end||$end>time()||OfficeInzetStandardTime::local($start)->format('Y-m-d')!==$d['work_date']) {
                throw new \DomainException('Onjuiste klokbron of werkdatum');
            }
            $m=OfficeInzetStandardTime::measure($start,$end);
            $approved=(int)$d['reviewed_seconds'];
            if($approved<0||$approved>$m['gross_seconds'])throw new \DomainException('Ongeldige beoordeling');
            $gross+=$m['gross_seconds'];$pause+=$m['pause_seconds'];$net+=$m['net_seconds'];$norm+=$approved;
            hash_update($proof,json_encode([(string)$d['in_event_id'],(string)$d['out_event_id'],(string)$d['person_id'],
                (string)$d['work_date'],$start,$end,$approved,$m['gross_seconds'],$m['pause_seconds'],$m['net_seconds']],JSON_THROW_ON_ERROR)."\n");
            $period=substr($d['work_date'],0,7);
            $months[$period]=($months[$period]??0)+$m['net_seconds'];
        }
        $history=[];$cumulative=0;
        foreach($months as $period=>$seconds) {
            $cumulative+=$seconds;
            $history[]=['period'=>$period,'seconds'=>$seconds,'cumulative_seconds'=>$cumulative];
        }
        return ['as_of'=>$today,'policy'=>OfficeInzetStandardTime::POLICY,'entries'=>count($rows),
            'gross_seconds'=>$gross,'pause_seconds'=>$pause,'net_seconds'=>$net,'approved_seconds'=>$norm,
            'variance_seconds'=>$net-$norm,'months'=>array_slice($history,-12),'evidence_sha256'=>hash_final($proof)];
    }
}
