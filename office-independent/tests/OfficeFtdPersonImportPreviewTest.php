<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Inzet/OfficeFtdPersonImportPreview.php';
use Brebo\Office\Inzet\OfficeFtdPersonImportPreview as P;

function check(bool $ok,string $label):void {if(!$ok) throw new RuntimeException($label);}
function reject(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException|RuntimeException|JsonException $e){return;}throw new RuntimeException('Invalid personnel inventory accepted');}
$src='ftd-test';$now=strtotime('2026-12-12T12:01:00+00:00');
$rows=[
 ['id'=>1,'generation'=>101,'name'=>'Medewerker A','archived'=>false],
 ['id'=>2,'generation'=>102,'name'=>'Medewerker A','archived'=>false],
 ['id'=>3,'generation'=>103,'name'=>'Historisch','archived'=>true],
 ['id'=>4,'generation'=>104,'name'=>'Onbekend','archived'=>false],
];
$targets=[
 ['id'=>51,'display_name'=>'Medewerker A','active'=>true],
 ['id'=>52,'display_name'=>'Medewerker A','active'=>true],
 ['id'=>53,'display_name'=>'Historisch','active'=>false],
];
$m=static fn(int $id,int $generation,int $office)=>['source_instance'=>'ftd-test','id'=>$id,'generation'=>$generation,'office_person_id'=>$office];
$export=static fn(array $people)=>json_encode(['schema'=>'ftd-person-export/v1','source_instance'=>'ftd-test',
 'exported_at'=>'2026-12-12T12:00:00.123456+00:00','person_count'=>count($people),'people'=>$people],JSON_THROW_ON_ERROR);
$read=static fn(array $people,?array $p=null,?array $maps=null,?int $t=null)=>P::inspect($export($people),$src,$p??$targets,$maps??[],$t??$now,120);
$r=$read($rows);
check($r['fresh']&&!$r['write_allowed']&&$r['person_count']===4,'Preview invalid');
check($r['people'][0]['state']==='candidate_review'&&count($r['people'][0]['candidates'])===2,'Name match not reviewed');
check($r['people'][1]['office_person']===null&&!$r['people'][1]['eligible_for_active_scope'],'Name match linked automatically');
check($r['people'][2]['state']==='historical_review'&&$r['people'][3]['state']==='missing_mapping_review','Review classification failed');
$linked=$read($rows,$targets,[$m(1,101,51),$m(3,103,53)]);
check($linked['people'][0]['state']==='linked'&&$linked['people'][0]['eligible_for_active_scope'],'Verified mapping not eligible');
check($linked['people'][1]['candidates']===[$targets[1]],'Occupied target offered as candidate');
check($linked['people'][2]['state']==='linked_historical'&&!$linked['people'][2]['eligible_for_active_scope'],'Archived identity eligible');
$invisible=$read($rows,[$targets[1]],[$m(1,101,51)]);
check($invisible['people'][0]['state']==='mapping_target_unavailable'&&$invisible['people'][0]['office_person']===null,'Unauthorized target leaked');
$reused=$read([array_replace($rows[0],['generation'=>105])],$targets,[$m(1,101,51)]);
check($reused['people'][0]['state']==='identity_reused_review'&&!$reused['people'][0]['eligible_for_active_scope'],'Reused ID auto-linked');
$inactive=$read($rows,[array_replace($targets[0],['active'=>false]),$targets[1]],[$m(1,101,51)]);
check(!$inactive['people'][0]['eligible_for_active_scope'],'Inactive employee eligible');
check(!$read($rows,$targets,[$m(1,101,51)],$now+1000)['people'][0]['eligible_for_active_scope'],'Stale inventory eligible');
check($read([])['people']===[],'Empty inventory rejected');
reject(fn()=>$read([$rows[0],$rows[0]]));
reject(fn()=>$read([$rows[0],array_replace($rows[1],['generation'=>101])]));
reject(fn()=>$read([array_replace($rows[0],['rate'=>123])]));
reject(fn()=>$read($rows,$targets,[$m(1,101,51),$m(2,102,51)]));
reject(fn()=>$read($rows,$targets,[$m(1,101,51),$m(1,101,52)]));
reject(fn()=>P::inspect($export($rows),'other',$targets,[],$now,120));
reject(fn()=>$read($rows,$targets,[],$now-1000));
echo "FTD_PERSON_IMPORT_PREVIEW_PASS\n";
