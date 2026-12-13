<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require_once $root.'/src/Approval/OfficeInnovationIdea.php';
use Brebo\Office\Approval\OfficeInnovationIdea as Idea;
function ideaVerify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function ideaDenied(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException $e){return;}throw new RuntimeException($label);}
$session=str_repeat('a',64);$id=str_repeat('b',32);$event=str_repeat('c',32);
$origin='https://office-test.brebobv.nl';
$base=['request_id'=>$id,'csrf'=>Idea::csrf($session,$id),'category'=>'material','title'=>'Circulair stelkozijn',
    'problem'=>'Reststromen worden nog niet hoogwaardig toegepast.',
    'proposal'=>'Onderzoek een composietprofiel met gerecyclede vezels.',
    'benefit'=>'Minder primaire grondstoffen.'];
$payload=Idea::submitPayload($base,'19',$session,$origin);
ideaVerify($payload===['action'=>'idea_submit','id'=>$id,'actor'=>'19','category'=>'material',
    'title'=>'Circulair stelkozijn','problem'=>'Reststromen worden nog niet hoogwaardig toegepast.',
    'proposal'=>'Onderzoek een composietprofiel met gerecyclede vezels.','benefit'=>'Minder primaire grondstoffen.'],
    'normalized internal idea payload');
ideaVerify(!isset($payload['delivery'],$payload['release'],$payload['sessionId'],$payload['csrf']),
    'no external dispatch or session data');
ideaVerify(Idea::listPayload('19',false)===['action'=>'idea_list','actor'=>'19','admin'=>false],
    'owner-scoped list payload');
ideaDenied(fn()=>Idea::submitPayload($base,'19',$session,'https://office.brebobv.nl'),'production origin denied');
ideaDenied(fn()=>Idea::submitPayload($base,'0',$session,$origin),'invalid actor denied');
ideaDenied(fn()=>Idea::submitPayload(array_replace($base,['category'=>'unknown']),'19',$session,$origin),'unknown category denied');
ideaDenied(fn()=>Idea::submitPayload(array_replace($base,['title'=>"Injected\x01line"]),'19',$session,$origin),'control characters denied');
ideaDenied(fn()=>Idea::submitPayload(array_replace($base,['csrf'=>str_repeat('0',64)]),'19',$session,$origin),'csrf mismatch denied');
ideaVerify(Idea::submitPayload($base+['allow_duplicate'=>'yes'],'19',$session,$origin)['allow_duplicate']===true,
    'explicit duplicate confirmation');
$transition=['event_id'=>$event,'csrf'=>Idea::csrf($session,$event),'idea_id'=>$id,'status'=>'screening',
    'priority'=>'high','expected_revision'=>'1','assessment'=>'Eerste screening.','reason'=>''];
$review=Idea::transitionPayload($transition,'19',$session,$origin,true);
ideaVerify($review['admin']===true&&$review['expected_revision']===1&&$review['status']==='screening',
    'admin review payload');
ideaDenied(fn()=>Idea::transitionPayload($transition,'19',$session,$origin,false),'non-admin cannot decide');
ideaDenied(fn()=>Idea::transitionPayload($transition,'19',$session,'https://office.brebobv.nl',true),
    'production origin denied');
ideaDenied(fn()=>Idea::transitionPayload(array_replace($transition,['status'=>'approved']),'19',$session,$origin,true),
    'decision requires reason');
ideaDenied(fn()=>Idea::transitionPayload(array_replace($transition,['event_id'=>'../bad']),'19',$session,$origin,true),
    'invalid event identifier denied');

$handler=file_get_contents($root.'/public/office-innovation-ideas.php');
foreach (['OfficeMount::isTest()', 'office-test.brebobv.nl', 'brebo_office_test',
    'OFFICE_TEST_INNOVATION_IDEAS_ENABLED', 'OfficeTestSiteAdministratorAccess',
    'HTTP_ORIGIN', 'Cache-Control: no-store', 'htmlspecialchars'] as $gate) {
    ideaVerify(str_contains($handler,$gate),'route security gate '.$gate);
}
ideaVerify(str_contains($handler,'OfficeInnovationIdea::listPayload($operator->operatorId,$admin)'),
    'non-admin users receive owner-scoped list');
ideaVerify(str_contains($handler,'Geen automatische ontwikkeling, externe verzending of investering'),
    'no automatic execution or public dispatch');
ideaVerify(!preg_match('/\\b(?:exec|shell_exec|system|proc_open|passthru)\\s*\\(/',$handler),
    'no shell execution in idea route');
$index=file_get_contents($root.'/public/index.php');
ideaVerify(str_contains($index,"'/office-test/ideeenbus' => 'office-innovation-ideas.php'") &&
    str_contains($index,"OFFICE_TEST_INNOVATION_IDEAS_ENABLED"),'feature-gated route registration');
$navigation=file_get_contents($root.'/src/Intake/OfficeNavigation.php');
ideaVerify(str_contains($navigation,'innovationVisible') && str_contains($navigation,"['Ideeënbus','/office-test/ideeenbus']"),
    'gated innovation navigation');

echo "OFFICE_INNOVATION_IDEA_PASS\n";
