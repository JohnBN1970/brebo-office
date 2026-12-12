<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Versioned BREBO standard workday. Preserve this V1 rule for reproducible
 * historical calculations; a future Resources policy must have an effective
 * date and its own version. No observed break events or payroll writes.
 */
final class OfficeInzetStandardTime
{
    public const POLICY='BREBO_STANDARD_V1';
    public const DAY_SECONDS=28800;
    private const BREAKS=[['09:30','09:45'],['12:00','12:30'],['14:30','14:45']];

    public static function local(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('Europe/Brussels'));
    }

    /** Unclipped, local-date-specific standard break windows, as UTC timestamps. */
    public static function windows(int $start,int $end): array
    {
        if($end<$start||$end-$start>172800)throw new \DomainException('Ongeldige klokperiode');
        if($end===$start)return [];
        $out=[];
        for($day=self::local($start)->setTime(0,0);$day->getTimestamp()<$end;$day=$day->modify('+1 day')){
            foreach(self::BREAKS as [$from,$to]){
                [$fh,$fm]=array_map('intval',explode(':',$from));
                [$th,$tm]=array_map('intval',explode(':',$to));
                $a=$day->setTime($fh,$fm)->getTimestamp();
                $b=$day->setTime($th,$tm)->getTimestamp();
                if($a<$end&&$b>$start)$out[]=[$a,$b];
            }
        }
        return $out;
    }

    /** Gross evidence remains unchanged; only elapsed standard break overlap is deducted. */
    public static function measure(int $start,int $end): array
    {
        if($end<$start||$end-$start>86400)throw new \DomainException('Ongeldige aanwezigheidsduur');
        $pause=0;
        foreach(self::windows($start,$end) as [$a,$b])$pause+=max(0,min($end,$b)-max($start,$a));
        $gross=$end-$start;
        return ['policy'=>self::POLICY,'gross_seconds'=>$gross,'pause_seconds'=>$pause,'net_seconds'=>$gross-$pause];
    }

    /**
     * Default approved administration, not the actual time used for productivity.
     * Allocate at most one 8-hour day across sessions/projects. Shorter days
     * retain their net duration; explicit manager corrections remain possible.
     * Cross-midnight work must be reviewed explicitly, not assigned to a guessed day.
     */
    public static function standardApproval(int $start,int $end,int $alreadyApproved): int
    {
        if($end<=$start||$alreadyApproved<0||self::local($start)->format('Y-m-d')!==self::local($end-1)->format('Y-m-d')) {
            throw new \DomainException('Afwijkende dienst vereist afzonderlijke beoordeling');
        }
        $net=self::measure($start,$end)['net_seconds'];
        $seconds=min($net,max(0,self::DAY_SECONDS-$alreadyApproved));
        if($seconds<1)throw new \DomainException('Normdag is gevuld of netto tijd ontbreekt; beoordeel de afwijking');
        return $seconds;
    }
}
