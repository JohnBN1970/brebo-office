<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Inzet/OfficeFtdWeekComparison.php';

use Brebo\Office\Inzet\OfficeFtdWeekComparison as Week;

function checkWeek(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);}
function rejectWeek(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException $e){return;}throw new RuntimeException('Unsafe week accepted');}
$now=strtotime('2026-12-13T23:59:59+00:00');
$pairs=[51=>[61],52=>[61]];
$claim=['office_project_id'=>51,'office_person_id'=>61,'work_date'=>'2026-12-07',
    'written_hours_decimal'=>'8.0','written_seconds'=>28800,'ftd_status'=>'submitted','person_archived'=>false,'project_archived'=>false];
$snapshot=static fn(array $rows,bool $fresh=true,bool $review=false)=>['year'=>2026,'week'=>50,'mapping_complete'=>true,
    'fresh'=>$fresh,'source_review_required'=>$review,'revision'=>1,'source_watermark'=>'2026-12-13T12:00:00.000000+00:00','rows'=>$rows];
$session=static function(string $a,string $b,int $project=51,string $id='a'):array {
    return ['project_id'=>$project,'person_id'=>61,'in_event_id'=>$id.'-in','out_event_id'=>$id.'-out',
        'started_at'=>$a,'ended_at'=>$b,'duration_seconds'=>strtotime($b)-strtotime($a)];
};
$evidence=static fn(array $sessions=[],array $active=[],array $exceptions=[])=>['available'=>true,'sessions'=>$sessions,'active'=>$active,'exceptions'=>$exceptions];
$read=static fn(?array $snap,array $clock,?int $margin=0,?int $at=null)=>Week::project($snap,$clock+[52=>$evidence()],$pairs,2026,50,$at??$now,$margin);
$five=$session('2026-12-07T06:00:00+00:00','2026-12-07T11:45:00+00:00');
$eight=$session('2026-12-07T06:00:00+00:00','2026-12-07T15:00:00+00:00');
$ten=$session('2026-12-07T06:00:00+00:00','2026-12-07T17:00:00+00:00');
foreach([[$five,18000,10800,'outside_margin'],[$eight,28800,0,'inside_margin'],[$ten,36000,-7200,'outside_margin']] as [$s,$net,$diff,$state]){
    $r=$read($snapshot([$claim]),[51=>$evidence([$s])]);$row=$r['rows'][0];
    checkWeek($row['onsite_net_seconds']===$net&&$row['difference_seconds']===$diff&&$row['state']===$state,'Comparison failed');
    checkWeek(!$row['office_approval_allowed']&&!$r['posting_allowed'],'Read model grants authority');
}
checkWeek($read($snapshot([$claim]),[51=>$evidence([$eight])],null)['rows'][0]['state']==='tolerance_missing','Tolerance invented');
checkWeek($read($snapshot([$claim],false),[51=>$evidence([$eight])])['rows'][0]['state']==='source_stale','Stale green');
checkWeek($read($snapshot([$claim],true,true),[51=>$evidence([$eight])])['rows'][0]['state']==='source_review','Review lost');
checkWeek($read($snapshot([array_replace($claim,['ftd_status'=>'open'])]),[51=>$evidence([$eight])])['rows'][0]['state']==='source_review','Open claim green');
checkWeek($read($snapshot([$claim]),[51=>$evidence()])['rows'][0]['onsite_net_seconds']===null,'Missing clock zero');
checkWeek($read($snapshot([]),[51=>$evidence([$eight])])['rows'][0]['state']==='claim_missing','Absent claim invented');
checkWeek($read(null,[51=>$evidence([$eight])])['rows'][0]['state']==='source_missing','Absent snapshot invented');
$active=['project_id'=>51,'person_id'=>61,'arrival_event_id'=>'open','entered_at'=>'2026-12-07T16:00:00+00:00'];
checkWeek($read($snapshot([$claim]),[51=>$evidence([$eight],[$active],[['reason'=>'open_session','event_id'=>'open']])])['rows'][0]['state']==='clock_review','Active day green');
checkWeek($read($snapshot([$claim]),[51=>$evidence([$eight],[],[['reason'=>'zone_mismatch']])])['rows'][0]['onsite_net_seconds']===null,'Unattributed clock error ignored');
$other=$session('2026-12-07T08:00:00+00:00','2026-12-07T09:00:00+00:00',52,'b');
$r=$read($snapshot([$claim]),[51=>$evidence([$eight]),52=>$evidence([$other])]);
checkWeek(count($r['rows'])===2&&$r['totals']['onsite_net_seconds']===null&&$r['rows'][0]['state']==='clock_review','Double-counted overlapping projects');
$r=$read($snapshot([$claim]),[51=>$evidence([$eight])],0,strtotime('2026-12-07T16:00:00+00:00'));
checkWeek($r['rows'][0]['state']==='clock_review','Same day marked closed');
$second=array_replace($claim,['office_project_id'=>52,'written_hours_decimal'=>'1','written_seconds'=>3600]);
$late=$session('2026-12-07T15:00:00+00:00','2026-12-07T16:00:00+00:00',52,'b');
$r=$read($snapshot([$claim,$second]),[51=>$evidence([$eight]),52=>$evidence([$late])]);
checkWeek($r['totals']['written_seconds']===32400&&$r['totals']['onsite_net_seconds']===32400
    &&$r['by_person'][61]['difference_seconds']===0&&count($r['by_project'])===2,'Exact cross-project totals');
$r=$read($snapshot([$claim]),[51=>$evidence([$eight]),52=>$evidence([$late])]);
checkWeek($r['totals']['written_seconds']===null&&$r['totals']['difference_seconds']===null,'Incomplete week totals masquerade as complete');
rejectWeek(fn()=>$read($snapshot([$claim,$claim]),[51=>$evidence([$eight])]));
rejectWeek(fn()=>$read($snapshot([array_replace($claim,['office_person_id'=>62])]),[51=>$evidence([$eight])]));
rejectWeek(fn()=>$read($snapshot([array_replace($claim,['written_seconds'=>18000])]),[51=>$evidence([$eight])]));
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetPlanningWorkbench.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeFtdWeekSource.php';
use Brebo\Office\Inzet\OfficeInzetPlanningWorkbench;
use Brebo\Office\Inzet\OfficeFtdWeekSource;
$r=$read($snapshot([$claim]),[51=>$evidence([$five])]);
$render=OfficeInzetPlanningWorkbench::renderWeek([], [51,52],2026,50,[51=>'Project A',52=>'Project B'],
    [],null,false,null,null,[61=>'Testmedewerker'],['availability'=>[],'closed_holidays'=>[],
    'actual_net'=>[],'ftd_comparison'=>$r]);
checkWeek(str_contains($render,'FTD geschreven: 8,0 u')&&str_contains($render,'ROOD · Buiten ingestelde marge')
    &&str_contains($render,'+3:00:00')&&str_contains($render,'geen Office-goedkeuring'),'Week display missing comparison');
$render=OfficeInzetPlanningWorkbench::renderWeek([], [52],2026,50,[51=>'Verborgen',52=>'Project B'],
    [],null,false,null,null,[61=>'Testmedewerker'],['availability'=>[],'closed_holidays'=>[],
    'actual_net'=>[],'ftd_comparison'=>$r]);
checkWeek(!str_contains($render,'FTD geschreven:')&&!str_contains($render,'Verborgen'),'Hidden project displayed');
checkWeek(OfficeFtdWeekSource::inventoryFresh('2026-12-13T23:59:00+00:00',$now,60),'Fresh inventory rejected');
checkWeek(!OfficeFtdWeekSource::inventoryFresh('2026-12-13T23:58:00+00:00',$now,60),'Expired inventory accepted');
checkWeek(!OfficeFtdWeekSource::inventoryFresh('2026-02-31T12:00:00+00:00',$now,604800),'Invalid date accepted');
checkWeek(!OfficeFtdWeekSource::inventoryFresh('2026-12-14T00:00:01+00:00',$now,60),'Future inventory accepted');
$fingerprint=str_repeat('a',64);
$secret=str_repeat('s',32);
$token=OfficeFtdWeekSource::refreshToken($secret,'session-a',2026,50,$fingerprint);
checkWeek($token!==OfficeFtdWeekSource::refreshToken($secret,'session-b',2026,50,$fingerprint)
    &&$token!==OfficeFtdWeekSource::refreshToken($secret,'session-a',2026,51,$fingerprint)
    &&$token!==OfficeFtdWeekSource::refreshToken($secret,'session-a',2026,50,str_repeat('b',64)),'Refresh token not bound');
rejectWeek(fn()=>OfficeFtdWeekSource::refreshToken('short','session-a',2026,50,$fingerprint));
rejectWeek(fn()=>OfficeFtdWeekSource::refreshToken($secret,'session-a',2026,50,'invalid'));
echo "FTD_WEEK_COMPARISON_PASS\n";
