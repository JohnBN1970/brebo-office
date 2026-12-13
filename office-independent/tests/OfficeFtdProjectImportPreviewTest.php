<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Project/OfficeFtdProjectImportPreview.php';

use Brebo\Office\Project\OfficeFtdProjectImportPreview as Preview;

function checkFtd(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function rejectFtd(callable $fn): void {
    try { $fn(); } catch (InvalidArgumentException | RuntimeException | JsonException $e) { return; }
    throw new RuntimeException('Unsafe FTD project inventory accepted');
}
$instance = 'ftd-test';
$row = static fn(int $id,int $generation,string $name,bool $archived=false,?array $customer=null): array =>
    ['id'=>$id,'generation'=>$generation,'name'=>$name,'archived'=>$archived,'customer'=>$customer];
$encode = static fn(array $projects,bool $customerSource=true): string => json_encode([
    'schema'=>Preview::SCHEMA,'source_instance'=>'ftd-test','exported_at'=>'2026-12-12T12:00:00.000000+00:00',
    'customer_source_available'=>$customerSource,'project_count'=>count($projects),'projects'=>$projects,
], JSON_THROW_ON_ERROR);
$office = [
    ['id'=>11,'code'=>'P001','title'=>'Project A','status'=>'active'],
    ['id'=>12,'code'=>'P002','title'=>'Project A','status'=>'active'],
    ['id'=>13,'code'=>'P003','title'=>'Oud werk','status'=>'closed'],
];
$mapping = static fn(int $id,int $generation,int $officeId): array =>
    ['source_instance'=>'ftd-test','id'=>$id,'generation'=>$generation,'office_project_id'=>$officeId];
$customer = ['id'=>5,'name'=>'Klant A','archived'=>false];
$rows = [$row(1,21,'Project A',false,$customer),$row(2,22,'Nieuw werk'),$row(3,23,'Oud werk',true)];
$preview = Preview::inspect($encode($rows),$instance,$office,[]);
checkFtd($preview['write_allowed']===false && $preview['project_count']===3,'Preview is not read-only/complete');
checkFtd($preview['projects'][0]['state']==='candidate_review' && count($preview['projects'][0]['candidates'])===2,'Name match must be reviewed');
checkFtd($preview['projects'][0]['office_project']===null && $preview['projects'][0]['customer']===$customer,'Candidate/customer semantics failed');
checkFtd($preview['projects'][1]['state']==='new_project_review','New project must be reviewed');
checkFtd($preview['projects'][2]['state']==='historical_review','Archived source must not auto-create');
$linked = Preview::inspect($encode($rows),$instance,$office,[$mapping(1,21,11),$mapping(3,23,13)]);
checkFtd($linked['projects'][0]['state']==='linked' && $linked['projects'][0]['office_project']['id']===11,'Verified mapping lost');
checkFtd($linked['projects'][2]['state']==='linked_historical','Historic mapping lost');
checkFtd($linked===Preview::inspect($encode($rows),$instance,$office,[$mapping(1,21,11),$mapping(3,23,13)]),'Preview is not deterministic');
$reused = Preview::inspect($encode([$row(1,24,'Project A')]),$instance,$office,[$mapping(1,21,11)]);
checkFtd($reused['projects'][0]['state']==='identity_reused_review' && $reused['projects'][0]['office_project']===null,'Reused FTD ID linked automatically');
checkFtd(Preview::sourceKey($instance,1,21)!==Preview::sourceKey($instance,1,24),'Generation not part of identity');
checkFtd(Preview::sourceKey($instance,1,21)!==Preview::sourceKey('other',1,21),'Source instance not part of identity');
$missing = Preview::inspect($encode([$row(1,21,'Project A')]),$instance,$office,[$mapping(1,21,999)]);
checkFtd($missing['projects'][0]['state']==='mapping_target_unavailable' && $missing['projects'][0]['office_project']===null,'Unavailable target exposed');
$noCustomer = Preview::inspect($encode([$row(1,21,'Project A')],false),$instance,$office,[]);
checkFtd($noCustomer['customer_source_available']===false,'Unknown customer source lost');
rejectFtd(fn()=>Preview::inspect($encode($rows),'different-source',$office,[]));
rejectFtd(fn()=>Preview::inspect('{"schema":"ftd-project-export/v1"}',$instance,$office,[]));
rejectFtd(fn()=>Preview::inspect($encode([$row(1,21,'A'),$row(1,22,'B')]),$instance,$office,[]));
rejectFtd(fn()=>Preview::inspect($encode([$row(1,21,'A'),$row(2,21,'B')]),$instance,$office,[]));
rejectFtd(fn()=>Preview::inspect($encode([$row(1,21,'A',false,$customer)],false),$instance,$office,[]));
rejectFtd(fn()=>Preview::inspect($encode($rows),$instance,$office,[$mapping(1,21,11),$mapping(2,22,11)]));
rejectFtd(fn()=>Preview::inspect($encode($rows),$instance,$office,[$mapping(1,21,11),$mapping(1,21,12)]));
$bad = json_decode($encode($rows),true,32,JSON_THROW_ON_ERROR);
$bad['project_count'] = 1;
rejectFtd(fn()=>Preview::inspect(json_encode($bad,JSON_THROW_ON_ERROR),$instance,$office,[]));
$withoutCode=$office;
$withoutCode[0]['code']=null;
$linkedNoCode=Preview::inspect($encode($rows),$instance,$withoutCode,[$mapping(1,21,11)]);
checkFtd($linkedNoCode['projects'][0]['office_project']['code']===null,'Missing project code invented');
$badCode=$withoutCode;
$badCode[0]['code']=false;
rejectFtd(fn()=>Preview::inspect($encode($rows),$instance,$badCode,[]));
echo "FTD_PROJECT_IMPORT_PREVIEW_PASS\n";
