<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Inzet/OfficeFtdHoursSnapshot.php';
use Brebo\Office\Inzet\OfficeFtdHoursSnapshot as Ftd;

function check(bool $ok,string $label):void {if(!$ok) throw new RuntimeException($label);}
function reject(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException|JsonException|RuntimeException $e){return;}throw new RuntimeException('Invalid FTD feed accepted');}
$scope=['source_instance'=>'ftd-test','works'=>[[11,101],[12,102]],'people'=>[[21,201]],'first_week'=>[2026,50],'last_week'=>[2027,1]];
$row=['source_id'=>31,'source_generation'=>301,'person_id'=>21,'person_generation'=>201,'project_id'=>11,'project_generation'=>101,
    'person_archived'=>false,'project_archived'=>false,'work_date'=>'2026-12-07','written_hours_decimal'=>'8.0','ftd_status'=>'submitted','ftd_invoiced'=>false];
check(Ftd::digest($scope)==='56591ce634cd9d6492dc04707af46836919498a427291bf47e11bc63d9bda204','Python scope digest mismatch');
check(Ftd::digest($row)==='c878f03a57bb80a0ea5d145e55e98932b154a4605391251f3229b564686eb4cc','Python row digest mismatch');
$sign=static function(array $rows)use($scope):array {
    foreach($rows as &$r){unset($r['content_sha256']);$r['content_sha256']=Ftd::digest($r);}unset($r);
    $v=['schema'=>'ftd-written-hours/v1','source_instance'=>'ftd-test','scope_sha256'=>Ftd::digest($scope),'scope'=>$scope,
        'year'=>2026,'week'=>50,'start_date'=>'2026-12-07','end_date'=>'2026-12-13','ftd_week_status'=>'open','complete'=>true,
        'row_count'=>count($rows),'records'=>$rows];
    $v['snapshot_sha256']=Ftd::digest($v);$v['snapshot_started_at']='2026-12-12T12:00:00.123456+00:00';return $v;
};
$v=$sign([$row]);
check($v['snapshot_sha256']==='6f3a1fb2c8fd34a92151d9e2f5eef4c8346a2d1bc4d655d774f55b13befb3152','Python snapshot digest mismatch');
$projects=[['source_instance'=>'ftd-test','id'=>11,'generation'=>101,'office_project_id'=>51],
    ['source_instance'=>'ftd-test','id'=>12,'generation'=>102,'office_project_id'=>52]];
$people=[['source_instance'=>'ftd-test','id'=>21,'generation'=>201,'office_person_id'=>61]];
$now=strtotime('2026-12-12T12:01:00+00:00');
$read=static fn(array $v,?array $p=null,?array $u=null,?int $t=null)=>Ftd::inspect(json_encode($v,JSON_THROW_ON_ERROR),$scope,2026,50,$p??$projects,$u??$people,$t??$now,120);
$r=$read($v);$line=$r['rows'][0];
check($r['fresh']&&$r['mapping_complete']&&!$r['write_allowed']&&$line['office_project_id']===51&&$line['office_person_id']===61,'Mapping failed');
check($line['written_seconds']===28800&&$line['source_generation']===301,'Written hours lost');
foreach([[18000,10800,'outside_margin'],[28800,0,'inside_margin'],[36000,-7200,'outside_margin']] as [$net,$diff,$state]) {
    $c=Ftd::compare($line,$net,true,true,true,0);
    check($c['difference_seconds']===$diff&&$c['state']===$state&&!$c['posting_allowed']&&!$c['office_approval_allowed'],'Variance failed');
}
check(Ftd::compare($line,28500,true,true,true,300)['state']==='inside_margin','Margin boundary');
check(Ftd::compare($line,29101,true,true,true,300)['state']==='outside_margin','Margin outside');
check(Ftd::compare($line,28800,true,true,true,null)['state']==='tolerance_missing','Tolerance invented');
check(Ftd::compare($line,null,false,true,true,0)['state']==='clock_review','Missing clock treated as zero');
check(Ftd::compare($line,28800,true,false,true,0)['state']==='source_stale','Stale source green');
check(Ftd::compare(array_replace($line,['ftd_status'=>'open']),28800,true,true,true,0)['state']==='source_review','Open claim green');
check(Ftd::seconds('5.125')===18450&&Ftd::seconds('0.0001')===null&&Ftd::seconds('24.0')===86400,'Precision lost');
reject(fn()=>Ftd::seconds('24.01'));
$precise=$read($sign([array_replace($row,['written_hours_decimal'=>'0.3333333333333333'])]));
check($precise['rows'][0]['written_seconds']===null,'Subsecond rounded');
$dayPair=static fn(string $a,string $b)=>[
    array_replace($row,['written_hours_decimal'=>$a]),
    array_replace($row,['source_id'=>32,'source_generation'=>302,'project_id'=>12,'project_generation'=>102,'written_hours_decimal'=>$b])
];
reject(fn()=>$read($sign($dayPair('23.9999','8.0'))));
reject(fn()=>$read($sign(array_reverse($dayPair('23.9999','8.0')))));
$boundary=$read($sign($dayPair('23.9999','0.0001')));
check(count($boundary['rows'])===2,'Exact 24-hour boundary rejected');
check(Ftd::compare($boundary['rows'][0],86400,true,true,true,0)['state']==='precision_review','Fractional second incorrectly green');
$longFraction='0.'.str_repeat('0',80).'1';
reject(fn()=>$read($sign($dayPair('24.0',$longFraction))));
$almost24='23.'.str_repeat('9',81);
check(count($read($sign($dayPair($almost24,$longFraction)))['rows'])===2,'Long decimal carry failed');
reject(fn()=>$read($sign($dayPair($almost24,'0.'.str_repeat('0',80).'2'))));
check(count($read($sign($dayPair('8.0','16.0')))['rows'])===2,'Integer boundary rejected');
reject(fn()=>$read($sign($dayPair('8.0','16.0001'))));
check(!$read($v,$projects,[])['mapping_complete'],'Unmapped employee silently accepted');
check(!$read($v,[$projects[0]],$people)['mapping_complete'],'Partial scope silently accepted');
check(!$read($v,$projects,$people,$now+1000)['fresh'],'Stale snapshot marked fresh');
check($read($sign([]))['rows']===[],'Complete zero-row snapshot failed');
$bad=$v;$bad['records'][0]['written_hours_decimal']='5';reject(fn()=>$read($bad));
$bad=$v;$bad['complete']=false;reject(fn()=>$read($bad));
reject(fn()=>$read($sign([array_replace($row,['project_generation'=>999])])));
reject(fn()=>$read($sign([$row,array_replace($row,['source_id'=>32,'source_generation'=>302])])));
reject(fn()=>$read($sign([array_replace($row,['work_date'=>'20261207'])])));
reject(fn()=>$read($sign([array_replace($row,['ftd_invoiced'=>true])])));
reject(fn()=>$read($v,[...$projects,array_replace($projects[0],['office_project_id'=>99])]));
$replaced=$read($sign([array_replace($row,['source_generation'=>302])]));
check($replaced['rows'][0]['source_generation']!==$line['source_generation'],'Replacement identity lost');
echo "FTD_HOURS_SNAPSHOT_PASS\n";
