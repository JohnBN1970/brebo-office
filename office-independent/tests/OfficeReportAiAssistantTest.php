<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeReportAiAssistant.php';
use Brebo\Office\Documents\OfficeReportAiAssistant;
$draft=['title'=>'Inspectie','chapters'=>[['id'=>'a','title'=>'Gevel','blocks'=>[]],['id'=>'b','title'=>'PRIVATE_OTHER_CHAPTER','blocks'=>[]]]];
$called=0;
$assistant=new OfficeReportAiAssistant(static function($actor,$project,$domain,$task,$ids)use(&$called){
    ++$called;
    if($actor!=='1'||$project!=='2'||$domain!=='inspection'||str_contains($task,'PRIVATE_OTHER_CHAPTER')||!str_contains($task,'Gevel'))throw new RuntimeException('Scope mismatch');
    return ['text'=>'Conceptbevinding','humanReviewRequired'=>true,'knowledgeSources'=>[]];
});
$result=$assistant->propose('1','2',$draft,'a','write','',[]);
if($result['text']!=='Conceptbevinding'||$result['chapterId']!=='a'||$called!==1)throw new RuntimeException('Proposal mismatch');
foreach([['missing','write'],['a','execute']] as [$chapter,$action]){
    try{$assistant->propose('1','2',$draft,$chapter,$action,'',[]);throw new RuntimeException('Invalid request accepted');}catch(InvalidArgumentException){}
}
$bad=new OfficeReportAiAssistant(static fn()=>['text'=>'Unreviewed','humanReviewRequired'=>false]);
try{$bad->propose('1','2',$draft,'a','write','',[]);throw new LogicException('Unreviewed accepted');}catch(RuntimeException){}
echo "REPORT_AI_ASSISTANT_PASS\n";
