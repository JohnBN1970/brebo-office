<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use Brebo\Office\Project\OfficeFtdProjectImportPreview;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

require_once dirname(__DIR__).'/Project/OfficeFtdProjectImportPreview.php';
require_once __DIR__.'/OfficeInzetIdentityMappingGuard.php';
require_once __DIR__.'/OfficeInzetProjectIdentityGuard.php';
require_once __DIR__.'/OfficeExternalHoursReconciliationPolicy.php';

/** Read-only adapter for an independently authenticated FTD snapshot.
 * No transport, persistence, approval, posting or employee provisioning.
 * Caller owns authorization and supplies verified mappings and expected scope.
 */
final class OfficeFtdHoursSnapshot
{
    private static function need(bool $ok): void
    {
        if (!$ok) throw new DomainException('Ongeldige of onvolledige FTD-urenbron.');
    }

    private static function positive(mixed $v): bool { return is_int($v)&&$v>0; }

    private static function keys(array $v,array $keys): bool
    {
        $actual=array_keys($v);sort($actual);sort($keys);return $actual===$keys;
    }

    private static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        if (!array_is_list($v)) ksort($v,SORT_STRING);
        foreach ($v as &$item) $item=self::canonical($item);
        unset($item);
        return $v;
    }

    public static function digest(array $v): string
    {
        return hash('sha256',json_encode(self::canonical($v),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    }

    private static function monday(int $year,int $week): DateTimeImmutable
    {
        self::need($year>=2020&&$year<=2100&&$week>=1&&$week<=53);
        $d=(new DateTimeImmutable('2000-01-03',new DateTimeZone('UTC')))->setISODate($year,$week);
        self::need((int)$d->format('o')===$year&&(int)$d->format('W')===$week);
        return $d;
    }

    private static function scope(array $v): array
    {
        self::need(self::keys($v,['source_instance','works','people','first_week','last_week'])
            &&is_string($v['source_instance'])&&preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D',$v['source_instance'])===1);
        $seen=[];
        foreach (['works','people'] as $kind) {
            $pairs=$v[$kind];
            self::need(is_array($pairs)&&array_is_list($pairs)&&count($pairs)>=1&&count($pairs)<=400);
            $ids=[];
            foreach ($pairs as $pair) {
                self::need(is_array($pair)&&array_is_list($pair)&&count($pair)===2
                    &&self::positive($pair[0])&&self::positive($pair[1])
                    &&!isset($ids[$pair[0]])&&!isset($seen[$pair[1]]));
                $ids[$pair[0]]=true;$seen[$pair[1]]=true;
            }
            usort($pairs,static fn($a,$b)=>$a[0]<=>$b[0]);$v[$kind]=$pairs;
        }
        foreach (['first_week','last_week'] as $kind) {
            $pair=$v[$kind];
            self::need(is_array($pair)&&array_is_list($pair)&&count($pair)===2&&is_int($pair[0])&&is_int($pair[1]));
            self::monday($pair[0],$pair[1]);
        }
        self::need($v['first_week']<=$v['last_week']);
        return $v;
    }

    /** Validate and normalize the independently configured feed scope, without a source response. */
    public static function validatedScope(array $scope):array { return self::scope($scope); }

    /** Exact integer seconds, or null if the stored decimal requires subsecond precision.
     * Retain original decimal; never round silently to turn a difference green.
     */
    public static function seconds(string $value): ?int
    {
        self::need(strlen($value)<=350&&preg_match('/^(0|[1-9][0-9]?)(?:\.([0-9]+))?$/D',$value,$m)===1);
        $whole=(int)$m[1];$fraction=rtrim($m[2]??'','0');
        self::need($whole<24||($whole===24&&$fraction===''));
        if ($fraction==='') return $whole*3600;
        // Exact base-10 multiplication by 3600, independent of floats/extensions.
        $carry=0;$product='';
        for ($i=strlen($fraction)-1;$i>=0;$i--) {
            $n=(ord($fraction[$i])-48)*3600+$carry;
            $product=($n%10).$product;$carry=intdiv($n,10);
        }
        $product=str_pad((string)$carry.$product,strlen($fraction)+1,'0',STR_PAD_LEFT);
        $scale=strlen($fraction);
        if (trim(substr($product,-$scale),'0')!=='') return null;
        return $whole*3600+(int)substr($product,0,-$scale);
    }

    /** Accumulate all source decimals exactly, including fractional seconds.
     * Each input has already passed seconds()' decimal/range validation.
     * Keep the whole hours and fractional digits separate to avoid float or
     * extension-dependent arithmetic and reject a total over 24 immediately.
     * @param array{0:int,1:string} $total
     * @return array{0:int,1:string}
     */
    private static function addDayHours(array $total,string $decimal): array
    {
        [$whole,$fraction]=array_pad(explode('.',$decimal,2),2,'');
        $fraction=rtrim($fraction,'0');
        $width=max(strlen($total[1]),strlen($fraction));
        $left=str_pad($total[1],$width,'0');
        $right=str_pad($fraction,$width,'0');
        $carry=0;$digits='';
        for ($i=$width-1;$i>=0;$i--) {
            $sum=(ord($left[$i])-48)+(ord($right[$i])-48)+$carry;
            $digits=($sum%10).$digits;$carry=intdiv($sum,10);
        }
        $hours=$total[0]+(int)$whole+$carry;
        $digits=rtrim($digits,'0');
        self::need($hours<24||($hours===24&&$digits===''));
        return [$hours,$digits];
    }

    private static function map(array $rows,string $kind,string $instance): array
    {
        $normalized=[];
        foreach ($rows as $row) {
            self::need(is_array($row)&&($row['source_instance']??null)===$instance
                &&self::positive($row['id']??null)&&self::positive($row['generation']??null)
                &&self::positive($row['office_'.$kind.'_id']??null));
            $normalized[]=['source_system'=>'ftd',
                'source_'.$kind.'_id'=>OfficeFtdProjectImportPreview::sourceKey($instance,$row['id'],$row['generation']),
                'office_'.$kind.'_id'=>$row['office_'.$kind.'_id']];
        }
        return $kind==='project'?OfficeInzetProjectIdentityGuard::validate($normalized):
            OfficeInzetIdentityMappingGuard::validate($normalized);
    }

    public static function inspect(string $json,array $expectedScope,int $year,int $week,
        array $verifiedProjects,array $verifiedPeople,int $now,int $maxAgeSeconds): array
    {
        self::need(strlen($json)<=64*1024*1024&&$now>0&&$maxAgeSeconds>0);
        $v=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        self::need(is_array($v)&&self::keys($v,['schema','source_instance','scope_sha256','scope',
            'year','week','start_date','end_date','ftd_week_status','complete','row_count','records',
            'snapshot_sha256','snapshot_started_at']));
        $expected=self::scope($expectedScope);
        self::need(is_array($v['scope']));
        $scope=self::scope($v['scope']);
        self::need(self::canonical($v['scope'])===self::canonical($scope)
            &&self::canonical($scope)===self::canonical($expected));
        $instance=$scope['source_instance'];
        $monday=self::monday($year,$week);
        $start=$monday->format('Y-m-d');$end=$monday->modify('+6 days')->format('Y-m-d');
        self::need($v['schema']==='ftd-written-hours/v1'&&$v['source_instance']===$instance
            &&$v['year']===$year&&$v['week']===$week&&[$year,$week]>=$scope['first_week']&&[$year,$week]<=$scope['last_week']
            &&$v['start_date']===$start&&$v['end_date']===$end&&$v['complete']===true
            &&in_array($v['ftd_week_status'],['open','closed'],true)
            &&is_string($v['scope_sha256'])&&hash_equals(self::digest($scope),$v['scope_sha256'])
            &&is_array($v['records'])&&array_is_list($v['records'])&&count($v['records'])<=100000
            &&$v['row_count']===count($v['records']));
        $body=$v;unset($body['snapshot_sha256'],$body['snapshot_started_at']);
        self::need(is_string($v['snapshot_sha256'])&&hash_equals(self::digest($body),$v['snapshot_sha256']));
        $stamp=$v['snapshot_started_at'];
        self::need(is_string($stamp)&&preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d{1,6}))?\+00:00$/D',$stamp,$sm)===1);
        $normalized=$sm[1].'.'.str_pad($sm[2]??'',6,'0').'+00:00';
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP',$normalized);
        self::need($parsed!==false&&$parsed->format('Y-m-d\TH:i:s.uP')===$normalized&&$parsed->getTimestamp()<=$now);
        $fresh=$now-$parsed->getTimestamp()<=$maxAgeSeconds;
        $maps=['project'=>self::map($verifiedProjects,'project',$instance),'person'=>self::map($verifiedPeople,'person',$instance)];
        $missing=[];
        foreach (['works'=>'project','people'=>'person'] as $list=>$kind) {
            foreach ($scope[$list] as [$id,$generation]) {
                $key="ftd\0".OfficeFtdProjectImportPreview::sourceKey($instance,$id,$generation);
                if (!isset($maps[$kind][$key])) $missing[]=['kind'=>$kind,'id'=>$id,'generation'=>$generation];
            }
        }
        $works=array_column($scope['works'],1,0);$people=array_column($scope['people'],1,0);
        $ids=[];$generations=[];$natural=[];$dayTotals=[];$rows=[];
        foreach ($v['records'] as $row) {
            self::need(is_array($row)&&self::keys($row,['source_id','source_generation','person_id','person_generation',
                'project_id','project_generation','person_archived','project_archived','work_date',
                'written_hours_decimal','ftd_status','ftd_invoiced','content_sha256']));
            foreach (['source_id','source_generation','person_id','person_generation','project_id','project_generation'] as $key)
                self::need(self::positive($row[$key]));
            $id=$row['source_id'];$gen=$row['source_generation'];$person=$row['person_id'];$work=$row['project_id'];$day=$row['work_date'];
            self::need(($works[$work]??null)===$row['project_generation']&&($people[$person]??null)===$row['person_generation']
                &&!isset($ids[$id])&&!isset($generations[$gen])&&is_string($day)
                &&preg_match('/^\d{4}-\d\d-\d\d$/D',$day)===1&&$day>=$start&&$day<=$end
                &&checkdate((int)substr($day,5,2),(int)substr($day,8,2),(int)substr($day,0,4))
                &&is_string($row['written_hours_decimal'])&&is_bool($row['person_archived'])&&is_bool($row['project_archived'])
                &&is_bool($row['ftd_invoiced'])&&in_array($row['ftd_status'],['open','submitted','approved'],true)
                &&(!($row['ftd_invoiced']||$v['ftd_week_status']==='closed')||$row['ftd_status']==='approved'));
            $key=$person.':'.$work.':'.$day;self::need(!isset($natural[$key]));
            $content=$row;unset($content['content_sha256']);
            self::need(is_string($row['content_sha256'])&&hash_equals(self::digest($content),$row['content_sha256']));
            $ids[$id]=$generations[$gen]=$natural[$key]=true;
            $seconds=self::seconds($row['written_hours_decimal']);
            $dk=$person.':'.$day;
            $dayTotals[$dk]=self::addDayHours($dayTotals[$dk]??[0,''],$row['written_hours_decimal']);
            $projectKey="ftd\0".OfficeFtdProjectImportPreview::sourceKey($instance,$work,$row['project_generation']);
            $personKey="ftd\0".OfficeFtdProjectImportPreview::sourceKey($instance,$person,$row['person_generation']);
            $rows[]=$row+['source_instance'=>$instance,'office_project_id'=>$maps['project'][$projectKey]??null,
                'office_person_id'=>$maps['person'][$personKey]??null,'written_seconds'=>$seconds];
        }
        return ['source_instance'=>$instance,'year'=>$year,'week'=>$week,'scope_sha256'=>$v['scope_sha256'],
            'snapshot_sha256'=>$v['snapshot_sha256'],'snapshot_started_at'=>$stamp,'fresh'=>$fresh,
            'mapping_complete'=>$missing===[],'missing_mappings'=>$missing,'rows'=>$rows,'write_allowed'=>false];
    }

    /** Presentation-only variance for one verified person/project/day.
     * The caller must supply closed, complete OnSite net evidence of that same tuple.
     * Never infer Office approval from an FTD status or allow financial writes here.
     */
    public static function compare(array $row,?int $onsiteNetSeconds,bool $evidenceClosedAndComplete,
        bool $snapshotFresh,bool $scopeMapped,?int $toleranceSeconds): array
    {
        if ($toleranceSeconds!==null) self::need($toleranceSeconds>=0&&$toleranceSeconds<=86400);
        if ($onsiteNetSeconds!==null) self::need($onsiteNetSeconds>=0&&$onsiteNetSeconds<=86400);
        $written=$row['written_seconds']??null;$difference=null;
        if ($written!==null) self::need(is_int($written)&&$written>=0&&$written<=86400);
        if (!$snapshotFresh) $state='source_stale';
        elseif (!$scopeMapped||!self::positive($row['office_project_id']??null)||!self::positive($row['office_person_id']??null)) $state='mapping_missing';
        elseif ($written===null) $state='precision_review';
        elseif (!$evidenceClosedAndComplete||$onsiteNetSeconds===null) $state='clock_review';
        else {
            $difference=OfficeExternalHoursReconciliationPolicy::compare($onsiteNetSeconds,$written,null)['presence_variance_seconds'];
            if ($toleranceSeconds===null) $state='tolerance_missing';
            elseif (abs($difference)>$toleranceSeconds) $state='outside_margin';
            elseif (($row['ftd_status']??null)==='open'||($row['person_archived']??true)||($row['project_archived']??true)) $state='source_review';
            else $state='inside_margin';
        }
        return ['written_seconds'=>$written,'onsite_net_seconds'=>$onsiteNetSeconds,'difference_seconds'=>$difference,
            'state'=>$state,'office_approval_allowed'=>false,'posting_allowed'=>false];
    }
}
