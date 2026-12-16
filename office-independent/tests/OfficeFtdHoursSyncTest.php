<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Inzet/OfficeFtdHoursSync.php';

use Brebo\Office\Inzet\OfficeFtdHoursSnapshot as Snapshot;
use Brebo\Office\Inzet\OfficeFtdHoursSync as Sync;
use Brebo\Office\Inzet\OfficeFtdHoursHttpClient as Client;

function checkSync(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);}
function rejectSync(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException|RuntimeException|JsonException $e){return;}throw new RuntimeException('Unsafe FTD sync accepted');}
checkSync(Client::url('https://ftd.example.test',2026,53)==='https://ftd.example.test/integrations/companycontrol/v1/hours/2026/53','Fixed endpoint changed');
foreach(['http://ftd.example.test','https://ftd.example.test/path','https://ftd.example.test:443','https://user@ftd.example.test',
    'https://ftd.example.test?x=1','https://127.0.0.1','https://ftd.example.test#x','https://ftd.example.test/','https://localhost'] as $origin)
    rejectSync(fn()=>Client::url($origin,2026,50));
rejectSync(fn()=>Client::url('https://ftd.example.test',2027,53));
putenv('OFFICE_BASE_PATH=/office');
putenv('OFFICE_TEST_FTD_HOURS_FEED_ENABLED=enabled');
rejectSync(fn()=>Client::fetch(2026,50));
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_FTD_HOURS_FEED_ENABLED=disabled');
rejectSync(fn()=>Client::fetch(2026,50));
$scope=['source_instance'=>'ftd-test','works'=>[[11,101],[12,102]],'people'=>[[21,201]],'first_week'=>[2026,50],'last_week'=>[2027,1]];
$row=['source_id'=>31,'source_generation'=>301,'person_id'=>21,'person_generation'=>201,'project_id'=>11,'project_generation'=>101,
    'person_archived'=>false,'project_archived'=>false,'work_date'=>'2026-12-07','written_hours_decimal'=>'8.0','ftd_status'=>'submitted','ftd_invoiced'=>false];
$projects=[['source_instance'=>'ftd-test','id'=>11,'generation'=>101,'office_project_id'=>51],['source_instance'=>'ftd-test','id'=>12,'generation'=>102,'office_project_id'=>52]];
$people=[['source_instance'=>'ftd-test','id'=>21,'generation'=>201,'office_person_id'=>61]];
$envelope=static function(array $rows,string $stamp)use($scope):string {
    foreach($rows as &$row){$row['content_sha256']=Snapshot::digest($row);}unset($row);
    $v=['schema'=>'ftd-written-hours/v1','source_instance'=>'ftd-test','scope_sha256'=>Snapshot::digest($scope),'scope'=>$scope,
        'year'=>2026,'week'=>50,'start_date'=>'2026-12-07','end_date'=>'2026-12-13','ftd_week_status'=>'open','complete'=>true,
        'row_count'=>count($rows),'records'=>$rows];
    $v['snapshot_sha256']=Snapshot::digest($v);$v['snapshot_started_at']=$stamp;
    return json_encode($v,JSON_THROW_ON_ERROR);
};
$t0='2026-12-12T12:00:00.100000+00:00';$t1='2026-12-12T12:00:00.200000+00:00';$now=strtotime('2026-12-12T12:01:00+00:00');
$old=$envelope([$row],$t0);
$read=static fn(string $current,?string $previous=null)=>Sync::reconcile($current,$previous,$scope,2026,50,$projects,$people,$now,120);
$r=$read($old);
checkSync(count($r['added'])===1&&$r['previous_sha256']===null&&!$r['financial_write_allowed'],'Initial source wrong');
$r=$read($old,$old);checkSync($r['replay']&&$r['unchanged']===1&&$r['changed']===[],'Replay counted twice');
$r=$read($envelope([$row],$t1),$old);checkSync($r['replay']&&$r['unchanged']===1,'Identical refresh counted twice');
$corrected=$envelope([array_replace($row,['written_hours_decimal'=>'5.0'])],$t1);
$r=$read($corrected,$old);
checkSync(count($r['changed'])===1&&$r['changed'][0]['after']['written_seconds']===18000&&$r['added']===[],'Correction double-counted');
$r=$read($envelope([],$t1),$old);
checkSync(count($r['withdrawal_candidates'])===1&&!$r['withdrawal_write_allowed']&&$r['added']===[],'Withdrawal applied');
$r=$read($envelope([array_replace($row,['source_generation'=>302])],$t1),$old);
checkSync(count($r['replacement_candidates'])===1&&count($r['withdrawal_candidates'])===1&&$r['added']===[],'Reused source ID not reviewed');
$r=$read($envelope([array_replace($row,['source_id'=>32,'source_generation'=>303])],$t1),$old);
checkSync(count($r['replacement_candidates'])===1,'Replacement with new ID and same natural key missed');
rejectSync(fn()=>$read($envelope([array_replace($row,['source_id'=>33])],$t1),$old));
rejectSync(fn()=>$read($envelope([array_replace($row,['work_date'=>'2026-12-08'])],$t1),$old));
rejectSync(fn()=>$read($old,$corrected));
rejectSync(fn()=>$read($envelope([array_replace($row,['written_hours_decimal'=>'5'])],$t0),$old));
rejectSync(fn()=>$read($envelope([$row],'2026-12-12T11:00:00+00:00'),$old));
rejectSync(fn()=>Sync::reconcile($old,null,$scope,2026,50,$projects,[],$now,120));
$invoiced=$envelope([array_replace($row,['ftd_status'=>'approved','ftd_invoiced'=>true])],$t0);
$r=$read($envelope([],$t1),$invoiced);
checkSync($r['withdrawal_candidates'][0]['previously_invoiced']&&!$r['withdrawal_write_allowed'],'Invoiced history not protected');
$bad=json_decode($old,true,32,JSON_THROW_ON_ERROR);$bad['complete']=false;
rejectSync(fn()=>$read(json_encode($bad,JSON_THROW_ON_ERROR),$old));
echo "FTD_HOURS_TRANSPORT_AND_SYNC_PASS\n";
