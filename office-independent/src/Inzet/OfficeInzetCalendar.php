<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;

/** Dutch calendar reference; a holiday is not necessarily a company closure. */
final class OfficeInzetCalendar
{
    public static function monday(int $year,int $week): DateTimeImmutable
    {
        if ($year<2020 || $year>2100 || $week<1 || $week>53) throw new \InvalidArgumentException('Ongeldige ISO-week');
        $day=(new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels')))->setISODate($year,$week,1)->setTime(0,0);
        if ((int)$day->format('o')!==$year || (int)$day->format('W')!==$week) throw new \InvalidArgumentException('Ongeldige ISO-week');
        return $day;
    }

    /** Gregorian Easter, independent of the optional PHP calendar extension. */
    public static function holidays(int $year): array
    {
        if ($year<2019 || $year>2101) throw new \InvalidArgumentException('Ongeldig kalenderjaar');
        $a=$year%19; $b=intdiv($year,100); $c=$year%100;
        $d=intdiv($b,4); $e=$b%4; $f=intdiv($b+8,25);
        $g=intdiv($b-$f+1,3); $h=(19*$a+$b-$d-$g+15)%30;
        $i=intdiv($c,4); $k=$c%4; $l=(32+2*$e+2*$i-$h-$k)%7;
        $m=intdiv($a+11*$h+22*$l,451);
        $n=$h+$l-7*$m+114;
        $tz=new DateTimeZone('Europe/Brussels');
        $easter=new DateTimeImmutable(sprintf('%04d-%02d-%02d',$year,intdiv($n,31),$n%31+1),$tz);
        $king=new DateTimeImmutable($year.'-04-27',$tz);
        if ($king->format('N')==='7') $king=$king->modify('-1 day');
        $result=[];
        foreach ([
            [$year.'-01-01','new_year','Nieuwjaarsdag'],
            [$easter->modify('-2 days')->format('Y-m-d'),'good_friday','Goede Vrijdag'],
            [$easter->format('Y-m-d'),'easter_1','Eerste paasdag'],
            [$easter->modify('+1 day')->format('Y-m-d'),'easter_2','Tweede paasdag'],
            [$king->format('Y-m-d'),'kings_day','Koningsdag'],
            [$year.'-05-05','liberation_day','Bevrijdingsdag'],
            [$easter->modify('+39 days')->format('Y-m-d'),'ascension','Hemelvaartsdag'],
            [$easter->modify('+49 days')->format('Y-m-d'),'pentecost_1','Eerste pinksterdag'],
            [$easter->modify('+50 days')->format('Y-m-d'),'pentecost_2','Tweede pinksterdag'],
            [$year.'-12-25','christmas_1','Eerste kerstdag'],
            [$year.'-12-26','christmas_2','Tweede kerstdag'],
        ] as [$date,$code,$label]) {
            $result[$date]['codes'][]=$code;
            $result[$date]['labels'][]=$label;
        }
        ksort($result);
        return $result;
    }

    public static function closedCodes(string $config): array
    {
        $allowed=['new_year','good_friday','easter_1','easter_2','kings_day','liberation_day','ascension','pentecost_1','pentecost_2','christmas_1','christmas_2'];
        $codes=array_values(array_unique(array_filter(array_map('trim',explode(',',$config)),static fn($v)=>$v!=='')));
        if (array_diff($codes,$allowed)!==[]) throw new \InvalidArgumentException('Onbekende sluitingsdag');
        return $codes;
    }

    /** Full-day absences reduce the day reference; partial absences are shown separately.
     * Actual contractual hours and paid leave balances are not inferred.
     */
    public static function day(DateTimeImmutable $day,array $periods,?array $closedCodes): array
    {
        $day=$day->setTimezone(new DateTimeZone('Europe/Brussels'))->setTime(0,0);
        $start=$day->getTimestamp(); $end=$day->modify('+1 day')->getTimestamp();
        $holiday=self::holidays((int)$day->format('Y'))[$day->format('Y-m-d')]??['codes'=>[],'labels'=>[]];
        $weekend=(int)$day->format('N')>=6;
        $closed=$closedCodes===null?null:($weekend || array_intersect($holiday['codes'],$closedCodes)!==[]);
        $reserved=[];$pieces=[];$labels=[];
        foreach ($periods as $period) {
            $label=self::absenceLabel((string)($period['availability_kind']??''));
            if ($label===null) continue;
            $a=self::timestamp((string)$period['starts_at']); $b=self::timestamp((string)$period['ends_at']);
            if ($a>=$b || $a>=$end || $b<=$start) continue;
            if (($period['availability_kind']??'')==='appointment')$reserved[]=[max($a,$start),min($b,$end)];
            $pieces[]=[max($a,$start),min($b,$end)];$labels[$label]=true;
        }
        usort($pieces,static fn($a,$b)=>$a[0]<=>$b[0]);
        $covered=$start;
        foreach ($pieces as [$a,$b]) {
            if ($a>$covered) break;
            $covered=max($covered,$b);
        }
        $full=$covered>=$end;
        sort($reserved);
        $until=$start;$seconds=0;
        foreach($reserved as [$a,$b]){
            $seconds+=max(0,$b-max($a,$until));
            $until=max($until,$b);
        }
        return ['capacity'=>$closed===null?null:($closed||$full?0:max(0,480-(int)ceil($seconds/60))),'closed'=>$closed,'full_absence'=>$full,
            'holiday'=>implode(' / ',$holiday['labels']),'absence'=>implode(' / ',array_keys($labels)),'weekend'=>$weekend];
    }
    public static function absenceLabel(string $kind): ?string
    {
        return match(strtolower(trim($kind))) {
            'appointment'=>'Afspraak',
            'leave','vacation','verlof','vakantie'=>'Vakantie / verlof',
            'unavailable','niet beschikbaar','holiday'=>'Niet beschikbaar',
            default=>null,
        };
    }
    public static function timestamp(string $value): int
    {
        if ($value==='') throw new \InvalidArgumentException('Ontbrekende tijd');
        return (new DateTimeImmutable($value,new DateTimeZone('UTC')))->getTimestamp();
    }
    public static function conflicts(array $shifts,array $periods,DateTimeImmutable $day): bool
    {
        $start=$day->setTime(0,0)->getTimestamp();$end=$day->modify('+1 day')->setTime(0,0)->getTimestamp();
        foreach ($shifts as $shift) {
            if (in_array($shift['status']??'',['cancelled','canceled'],true)) continue;
            $a=max($start,self::timestamp((string)$shift['starts_at']));
            $b=min($end,self::timestamp((string)$shift['ends_at']));
            if ($b<=$a) continue;
            foreach ($periods as $period) {
                if (self::absenceLabel((string)($period['availability_kind']??''))===null) continue;
                if ($a<self::timestamp((string)$period['ends_at']) && $b>self::timestamp((string)$period['starts_at'])) return true;
            }
        }
        return false;
    }
}
