<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DateTimeImmutable;

/** Shared read-only week snapshot; missing sources are null, not invented zeros. */
final class OfficeInzetWeekSnapshot
{
    public static function read(PDO $db,string $actor,array $projects,int $year,int $week,?array $shifts=null): array
    {
        require_once __DIR__.'/OfficeInzetCalendar.php';
        $monday=OfficeInzetCalendar::monday($year,$week);
        $ids=array_values(array_unique(array_filter(array_map(static fn($p)=>(int)($p['id']??0),$projects),static fn($id)=>$id>0)));
        $data=['year'=>$year,'week'=>$week,'monday'=>$monday,'planned'=>null,'registered'=>null,'actual_net'=>null,'actual_net_seconds'=>null,'approved'=>null,'ftd_comparison'=>null,
            'names'=>[],'team'=>null,'availability'=>null,'closed_holidays'=>null,'warnings'=>[]];
        $read=static function(string $label,callable $fn) use (&$data) {
            try { return $fn(); }
            catch (\Throwable $e) {
                error_log('[Inzet weekbron '.$label.'] '.get_class($e));
                $data['warnings'][]=$label.' tijdelijk niet beschikbaar.';
                return null;
            }
        };
        $registered=null;
        $codes=$read('Bedrijfskalender',static fn()=>OfficeInzetCalendar::closedCodes((string)getenv('OFFICE_TEST_INZET_CLOSED_HOLIDAYS')));
        $data['closed_holidays']=$codes;
        if ($shifts!==null || (getenv('OFFICE_TEST_INZET_SHIFTS_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED')==='enabled')) {
            $data['planned']=$read('Geplande uren',static function()use($db,$actor,$ids,$year,$week,$shifts,$monday){
                require_once __DIR__.'/OfficeInzetWeekShiftReadRepository.php';
                require_once __DIR__.'/OfficeInzetWeekPlanning.php';
                $rows=$shifts??(new OfficeInzetWeekShiftReadRepository($db))->listWeek($actor,$ids,$year,$week);
                if (count($rows)>=500) throw new \RuntimeException('Planning scope mogelijk onvolledig');
                $rows=OfficeInzetWeekPlanning::rows($rows,$ids,$year,$week);
                return self::minutes(array_filter($rows,static fn($r)=>!in_array($r['status'],['cancelled','canceled'],true)),$monday,'starts_at','ends_at',true);
            });
        }
        if (getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled') {
            $registered=$read('OnSite-registraties',static function()use($db,$actor,$ids,$monday){
                require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
                require_once __DIR__.'/OfficeInzetHoursOverview.php';
                $check=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='office_onsite_event_inbox'");
                if ((int)$check->fetchColumn()!==1) throw new \RuntimeException('OnSite inbox ontbreekt');
                $sessions=[];$netAvailable=true;$nativeEvidence=[];
                require_once __DIR__.'/OfficeInzetActualTime.php';
                $repo=new OfficeInzetHoursOverview($db);
                foreach ($ids as $id) {
                    $result=$repo->forProject($actor,$id);
                    if (!$result['available']) throw new \RuntimeException('OnSite-bron onbeschikbaar');
                    $nativeEvidence[$id]=$result;
                    $ambiguous=OfficeInzetActualTime::disputed($result);
                    foreach ($result['sessions'] as $s) {
                        $sessions[]=$s;
                        $start=OfficeInzetCalendar::timestamp((string)$s['started_at']);
                        $end=OfficeInzetCalendar::timestamp((string)$s['ended_at']);
                        if($start<$monday->modify('+7 days')->getTimestamp()&&$end>$monday->getTimestamp()
                           &&(isset($ambiguous[(string)$s['in_event_id']])||$end-$start>86400||$end>time()))$netAvailable=false;
                    }
                }
                return ['gross'=>self::minutes($sessions,$monday,'started_at','ended_at'),
                    'net'=>$netAvailable?self::minutes($sessions,$monday,'started_at','ended_at',false,true):null,'evidence'=>$nativeEvidence];
            });
            $data['registered']=$registered['gross']??null;
            $data['actual_net']=$registered['net']??null;
            if($registered!==null) $data['actual_net_seconds']=$read('Exacte netto daguren',static fn()=>OfficeInzetActualTime::closedWeekNetSeconds($registered['evidence'],$monday,time()));
            if($registered!==null&&$data['actual_net']===null)$data['warnings'][]='Netto klokuren vereisen controle.';
            if (getenv('OFFICE_TEST_INZET_ONSITE_WEEK_ACTUALS_ENABLED')==='enabled') {
                $data['approved']=$read('Goedgekeurde OnSite-uren',static function()use($db,$actor,$ids,$year,$week){
                    require_once __DIR__.'/OfficeInzetApprovedWeekReadRepository.php';
                    return (new OfficeInzetApprovedWeekReadRepository($db))->listWeek($actor,$ids,$year,$week);
                });
            } else $data['warnings'][]='Goedgekeurde weekuren nog niet vrijgegeven.';
        } else $data['warnings'][]='OnSite-urenbron nog niet geverifieerd.';
        if (getenv('OFFICE_TEST_FTD_WEEK_READ_ENABLED')==='enabled') {
            $data['ftd_comparison']=$read('FTD geschreven uren',static function()use($db,$actor,$ids,$year,$week,$registered){
                require_once __DIR__.'/OfficeFtdWeekSource.php';
                return OfficeFtdWeekSource::read($db,$actor,$ids,$year,$week,$registered['evidence']??[],time());
            });
        }
        if ($data['planned']===null) $data['warnings'][]='Geen bevestigde planningbron.';
        if ($ids===[]) return $data;
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        // Absence data is restricted to active, authorized project-team members.
        $team=$read('Medewerkers',static function()use($db,$actor,$ids,$placeholders){
            $q=$db->prepare("SELECT DISTINCT p.id,p.display_name,p.personnel_number
                FROM office_inzet_people p JOIN office_inzet_project_team t ON t.person_id=p.id
                WHERE p.active=1 AND t.project_id IN ($placeholders)
                AND EXISTS (SELECT 1 FROM office_project_memberships m
                  JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                  WHERE m.project_id=t.project_id AND m.operator_id=? AND m.permission IN ('read','manage'))
                ORDER BY p.id LIMIT 501");
            $q->execute(array_merge($ids,[$actor]));
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)>500)throw new \RuntimeException('Te brede personeelsscope');
            return array_column($rows,null,'id');
        });
        $data['team']=$team===null?null:array_map('intval',array_keys($team));
        $names=$team??[];
        $missing=[];
        foreach (['planned','registered','approved'] as $key) {
            foreach (array_keys($data[$key]??[]) as $id) {
                if ((int)$id>0 && !isset($names[$id])) $missing[(int)$id]=true;
            }
        }
        // Historical names are looked up only from already authorized week evidence.
        if ($missing!==[]) {
            $extra=$read('Medewerkernamen',static function()use($db,$missing){
                $keys=array_keys($missing);
                $q=$db->prepare('SELECT id,display_name,personnel_number FROM office_inzet_people WHERE id IN ('.implode(',',array_fill(0,count($keys),'?')).')');
                $q->execute($keys);
                return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'id');
            });
            $names+=($extra??[]);
        }
        foreach($names as $id=>$row)$data['names'][(int)$id]=(string)$row['display_name'].(!empty($row['personnel_number'])?' · '.$row['personnel_number']:'');
        if ($team!==null) {
            $data['availability']=$read('Vakantie en verlof',static function()use($db,$actor,$ids,$placeholders,$monday){
                $q=$db->prepare("SELECT v.person_id,v.starts_at,v.ends_at,v.availability_kind
                  FROM office_inzet_availability v
                  WHERE v.starts_at<? AND v.ends_at>?
                  AND EXISTS (SELECT 1 FROM office_inzet_project_team t
                    JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1
                    JOIN office_project_memberships m ON m.project_id=t.project_id
                    JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                    WHERE t.person_id=v.person_id AND t.project_id IN ($placeholders)
                    AND m.operator_id=? AND m.permission IN ('read','manage'))
                  ORDER BY v.person_id,v.starts_at LIMIT 10001");
                $utc=new \DateTimeZone('UTC');
                $q->execute(array_merge([$monday->modify('+7 days')->setTimezone($utc)->format('Y-m-d H:i:s'),$monday->setTimezone($utc)->format('Y-m-d H:i:s')],$ids,[$actor]));
                $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows)>10000) throw new \RuntimeException('Verlofbron onvolledig');
                $result=[];
                foreach ($rows as $row) {
                    $kind=(string)$row['availability_kind'];
                    if(OfficeInzetCalendar::absenceLabel($kind)===null) {
                        if(strtolower(trim($kind))==='available')continue;
                        throw new \RuntimeException('Onbekend beschikbaarheidstype');
                    }
                    if(OfficeInzetCalendar::timestamp((string)$row['ends_at'])<=OfficeInzetCalendar::timestamp((string)$row['starts_at']))throw new \RuntimeException('Ongeldige verlofperiode');
                    $result[(int)$row['person_id']][]=$row;
                }
                return $result;
            });
        }
        if($data['team'] && is_array($data['availability']) && getenv('OFFICE_BASE_PATH')==='/office-test'){
            try{
                require_once __DIR__.'/../Dashboard/OfficeAgenda.php';
                \Brebo\Office\Dashboard\OfficeAgenda::reserve($db,$monday,$data['team'],$data['availability']);
            }catch(\Throwable $error){
                $data['availability']=null;
                $data['warnings'][]='Agenda niet beschikbaar. Capaciteit onbekend.';
            }
        }
        return $data;
    }

    /** UTC timestamps; split by local day and round only after summing seconds. */
    public static function minutes(array $rows,DateTimeImmutable $monday,string $startKey,string $endKey,bool $includeUnassigned=false,bool $deductStandardBreaks=false): array
    {
        require_once __DIR__.'/OfficeInzetCalendar.php';
        if($deductStandardBreaks)require_once __DIR__.'/OfficeInzetStandardTime.php';
        $totals=[];
        foreach ($rows as $row) {
            $person=(int)($row['person_id']??0);
            if ($person<1&&!$includeUnassigned) continue;
            $start=OfficeInzetCalendar::timestamp((string)($row[$startKey]??''));
            $end=OfficeInzetCalendar::timestamp((string)($row[$endKey]??''));
            if ($end<=$start) continue;
            for ($offset=0;$offset<7;$offset++) {
                $day=$monday->modify('+'.$offset.' days');
                $partStart=max($start,$day->getTimestamp());
                $partEnd=min($end,$day->modify('+1 day')->getTimestamp());
                $seconds=max(0,$partEnd-$partStart);
                if($seconds>0&&$deductStandardBreaks)$seconds=OfficeInzetStandardTime::measure($partStart,$partEnd)['net_seconds'];
                if($seconds>0) {
                    $date=$day->format('Y-m-d');
                    $totals[$person][$date]=($totals[$person][$date]??0)+$seconds;
                }
            }
        }
        ksort($totals,SORT_NUMERIC);
        foreach($totals as &$dates) {
            ksort($dates);
            foreach($dates as &$seconds)$seconds=(int)round($seconds/60);
            unset($seconds);
        }
        unset($dates);
        return $totals;
    }
    public static function total(?array $source): ?int
    {
        if($source===null)return null;
        return array_sum(array_map('array_sum',$source));
    }
}
