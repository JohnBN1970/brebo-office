<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use DomainException;

require_once __DIR__.'/OfficeFtdHoursSnapshot.php';
require_once __DIR__.'/OfficeInzetCalendar.php';
require_once __DIR__.'/OfficeInzetStandardTime.php';

/** Read-only projection of stored FTD evidence and authorized native OnSite evidence.
 * Caller must revalidate current identities, complete source scope and project/team ACLs.
 * Neither a matching comparison nor its totals authorize approval or booking.
 */
final class OfficeFtdWeekComparison
{
    private static function need(bool $ok):void
    {
        if(!$ok)throw new DomainException('Weekvergelijking vereist gecontroleerde brongegevens.');
    }

    private static function id(mixed $v):int
    {
        if(is_string($v)&&preg_match('/^[1-9][0-9]*$/D',$v)&&((string)(int)$v)===$v)$v=(int)$v;
        self::need(is_int($v)&&$v>0);return $v;
    }

    private static function key(int $project,int $person,string $date):string
    {
        return $project.':'.$person.':'.$date;
    }

    private static function sum(array $rows,string $field):?int
    {
        if($rows===[])return null;
        $total=0;
        foreach($rows as $row){
            if($row[$field]===null)return null;
            $total+=$row[$field];
        }
        return $total;
    }

    private static function totals(array $rows):array
    {
        return ['row_count'=>count($rows),'written_seconds'=>self::sum($rows,'written_seconds'),
            'onsite_net_seconds'=>self::sum($rows,'onsite_net_seconds'),
            'difference_seconds'=>self::sum($rows,'difference_seconds')];
    }

    /** @param array<int,list<int>> $authorizedPairs exact active mapped people by project
     * @param array<int,array> $evidence native results from OfficeInzetHoursOverview::forProject
     * @param array|null $snapshot result of OfficeFtdHoursSnapshotStore::current, not browser input
     */
    public static function project(?array $snapshot,array $evidence,array $authorizedPairs,
        int $year,int $week,int $now,?int $toleranceSeconds):array
    {
        self::need($now>0&&($toleranceSeconds===null||($toleranceSeconds>=0&&$toleranceSeconds<=86400)));
        $monday=OfficeInzetCalendar::monday($year,$week);$days=[];
        for($i=0;$i<7;$i++){
            $d=$monday->modify('+'.$i.' days');
            $days[$d->format('Y-m-d')]=[$d->getTimestamp(),$d->modify('+1 day')->getTimestamp()];
        }
        $start=$monday->getTimestamp();$end=$monday->modify('+7 days')->getTimestamp();
        $pairs=[];
        foreach($authorizedPairs as $project=>$people){
            $p=self::id($project);self::need(is_array($people)&&array_is_list($people)&&!isset($pairs[$p]));
            $pairs[$p]=[];
            foreach($people as $person){
                $u=self::id($person);self::need(!isset($pairs[$p][$u]));$pairs[$p][$u]=true;
            }
        }
        foreach($evidence as $project=>$unused)self::need(array_key_exists(self::id($project),$pairs));
        $fresh=false;$sourceReview=false;$revision=null;$watermark=null;$written=[];
        if($snapshot!==null){
            self::need(($snapshot['year']??null)===$year&&($snapshot['week']??null)===$week
                &&($snapshot['mapping_complete']??null)===true&&is_bool($snapshot['fresh']??null)
                &&is_bool($snapshot['source_review_required']??null)
                &&is_int($snapshot['revision']??null)&&$snapshot['revision']>0
                &&is_string($snapshot['source_watermark']??null)&&is_array($snapshot['rows']??null)
                &&array_is_list($snapshot['rows']));
            $fresh=$snapshot['fresh'];$sourceReview=$snapshot['source_review_required'];
            $revision=$snapshot['revision'];$watermark=$snapshot['source_watermark'];
            foreach($snapshot['rows'] as $row){
                $p=self::id($row['office_project_id']??null);$u=self::id($row['office_person_id']??null);
                $date=$row['work_date']??null;
                self::need(isset($pairs[$p][$u])&&is_string($date)&&isset($days[$date])
                    &&is_string($row['written_hours_decimal']??null)&&array_key_exists('written_seconds',$row)
                    &&OfficeFtdHoursSnapshot::seconds($row['written_hours_decimal'])===$row['written_seconds']);
                $key=self::key($p,$u,$date);self::need(!isset($written[$key]));$written[$key]=$row;
            }
        }
        $clock=[];$bad=[];$projectReview=[];$intervals=[];$eventIds=[];
        $add=static function(int $p,int $u,string $date)use(&$clock):string{
            $key=self::key($p,$u,$date);
            if(!isset($clock[$key]))$clock[$key]=['net'=>0,'closed'=>false];
            return $key;
        };
        foreach($pairs as $p=>$people){
            $e=$evidence[$p]??null;
            if(!is_array($e)||($e['available']??null)!==true||!is_array($e['sessions']??null)
                ||!is_array($e['active']??null)||!is_array($e['exceptions']??null)){
                $projectReview[$p]=true;continue;
            }
            // Unattributed projector exceptions cannot safely be assigned to a day.
            // Conservatively block complete clock evidence for this project until resolved.
            $openIds=[];
            foreach($e['active'] as $active){
                self::need(self::id($active['project_id']??null)===$p);
                $u=self::id($active['person_id']??null);
                self::need(is_string($active['arrival_event_id']??null)&&$active['arrival_event_id']!==''
                    &&is_string($active['entered_at']??null));
                $openIds[$active['arrival_event_id']]=true;
                if(!isset($people[$u]))continue;
                $a=OfficeInzetCalendar::timestamp($active['entered_at']);
                if($a>$now){$projectReview[$p]=true;continue;}
                foreach($days as $date=>[$ds,$de]){
                    if($a<$de&&$now>=$ds){$key=$add($p,$u,$date);$bad[$key]=true;}
                }
            }
            foreach($e['exceptions'] as $exception){
                if(($exception['reason']??null)==='open_session'&&isset($openIds[$exception['event_id']??'']))continue;
                $projectReview[$p]=true;
            }
            foreach($e['sessions'] as $session){
                self::need(self::id($session['project_id']??null)===$p);
                $u=self::id($session['person_id']??null);
                if(!isset($people[$u]))continue;
                self::need(is_string($session['started_at']??null)&&is_string($session['ended_at']??null)
                    &&is_string($session['in_event_id']??null)&&$session['in_event_id']!==''
                    &&is_string($session['out_event_id']??null)&&$session['out_event_id']!=='');
                $a=OfficeInzetCalendar::timestamp($session['started_at']);
                $b=OfficeInzetCalendar::timestamp($session['ended_at']);
                if($b<=$a){$projectReview[$p]=true;continue;}
                if($a>=$end||$b<=$start)continue;
                $valid=$b<=$now&&$b-$a<=86400&&($session['duration_seconds']??null)===$b-$a
                    &&$session['in_event_id']!==$session['out_event_id'];
                $keys=[];
                foreach($days as $date=>[$ds,$de]){
                    $from=max($a,$ds);$to=min($b,$de);
                    if($to<=$from)continue;
                    $key=$add($p,$u,$date);$keys[]=$key;
                    if(!$valid){$bad[$key]=true;continue;}
                    $clock[$key]['net']+=OfficeInzetStandardTime::measure($from,$to)['net_seconds'];
                    $clock[$key]['closed']=true;
                    $intervals[$u][]=[$from,$to,$key];
                }
                foreach([$session['in_event_id'],$session['out_event_id']] as $id){
                    if(isset($eventIds[$id])){
                        foreach(array_merge($keys,$eventIds[$id]) as $key)$bad[$key]=true;
                    }
                    $eventIds[$id]=array_merge($eventIds[$id]??[],$keys);
                }
            }
        }
        // A person cannot have simultaneous time on two projects. Mark every
        // overlapping interval, including nested intervals, without merging hours.
        foreach($intervals as $list){
            usort($list,static fn($a,$b)=>$a[0]<=>$b[0]?:$a[1]<=>$b[1]);
            $furthest=null;
            foreach($list as $part){
                if($furthest!==null&&$part[0]<$furthest[1]){
                    $bad[$part[2]]=true;$bad[$furthest[2]]=true;
                }
                if($furthest===null||$part[1]>$furthest[1])$furthest=$part;
            }
        }
        // An open interval or a clock anomaly on a mapped project must also
        // block that person's comparable day on the other mapped projects.
        $uncertainDays=[];
        foreach(array_keys($bad) as $key){
            [, $u,$date]=explode(':',$key);$uncertainDays[$u.':'.$date]=true;
        }
        $keys=array_unique(array_merge(array_keys($written),array_keys($clock)));sort($keys,SORT_STRING);
        $rows=[];$byProject=[];$byPerson=[];$byDay=[];$counts=[];
        foreach($keys as $key){
            [$p,$u,$date]=explode(':',$key);$p=(int)$p;$u=(int)$u;
            $claim=$written[$key]??null;$entry=$clock[$key]??null;
            $uncertain=isset($uncertainDays[$u.':'.$date]);
            foreach($projectReview as $project=>$_)if(isset($pairs[$project][$u]))$uncertain=true;
            $net=(!$uncertain&&$entry!==null&&$entry['closed']&&$entry['net']<=86400)?$entry['net']:null;
            $complete=$net!==null&&$days[$date][1]<=$now;
            $comparison=$claim===null?['written_seconds'=>null,'onsite_net_seconds'=>$net,
                'difference_seconds'=>null,'state'=>$snapshot===null?'source_missing':'claim_missing']:
                OfficeFtdHoursSnapshot::compare($claim,$net,$complete,$fresh,true,$toleranceSeconds);
            if($snapshot!==null&&$comparison['state']==='inside_margin'&&$sourceReview)$comparison['state']='source_review';
            $row=['project_id'=>$p,'person_id'=>$u,'work_date'=>$date,
                'written_hours_decimal'=>$claim['written_hours_decimal']??null,
                'clock_complete'=>$complete,'source_revision'=>$revision]+$comparison;
            $row['office_approval_allowed']=false;$row['posting_allowed']=false;
            $rows[]=$row;$byProject[$p][]=$row;$byPerson[$u][]=$row;$byDay[$date][]=$row;
            $counts[$row['state']]=($counts[$row['state']]??0)+1;
        }
        // Totals intentionally null when even one participating row lacks that
        // source. Unknown is never a zero. Partial comparisons are not clearance.
        return ['year'=>$year,'week'=>$week,'source_revision'=>$revision,'source_watermark'=>$watermark,
            'source_fresh'=>$fresh,'source_review_required'=>$sourceReview,'rows'=>$rows,'counts'=>$counts,
            'totals'=>self::totals($rows),'by_project'=>array_map([self::class,'totals'],$byProject),
            'by_person'=>array_map([self::class,'totals'],$byPerson),'by_day'=>array_map([self::class,'totals'],$byDay),
            'office_approval_allowed'=>false,'posting_allowed'=>false];
    }
}
