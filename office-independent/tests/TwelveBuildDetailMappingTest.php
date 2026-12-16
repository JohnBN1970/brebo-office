<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Integrations/TwelveBuild/TwelveBuildDetailMapping.php';
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildDetailMapping;

$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$invitation=['id'=>1,'lastUpdated'=>1760000000,'deadlineDate'=>1761000000,'status'=>'open',
    'messageGroup'=>'Fictief werkpakket','phase'=>'Fictief','project'=>['name'=>'Fictief','number'=>'A-1','address'=>'Teststraat'],
    'contractor'=>['name'=>'Fictief bedrijf','cocNumber'=>'00123456'],'raw_token'=>'never-store'];
$doc=['id'=>5,'type'=>'project','name'=>'Fictieve tekening <script>','extension'=>'pdf','size'=>1234,'path'=>'private-path'];
$message=['id'=>7,'type'=>'request','subject'=>'Fictief','description'=>"Regel 1\n<script>Regel 2</script>",
    'sender'=>['contactName'=>'Fictieve afzender','email'=>'fixture@example.invalid'],
    'attachments'=>[array_replace($doc,['type'=>'attachment'])]];
$mapped=TwelveBuildDetailMapping::build($invitation,[$doc,$doc],[$message,$message]);
$expect(count($mapped['documents'])===1&&count($mapped['communication'])===1&&count($mapped['communication'][0]['attachments'])===1,'Duplicate provider entries not reconciled.');
$expect($mapped['invitation']['id']==='1'&&$mapped['invitation']['lastUpdated']==='1760000000'
    &&$mapped['documents'][0]['size']==='1234','Integer source fields not losslessly normalized.');
$json=TwelveBuildDetailMapping::encode($mapped);
$expect(TwelveBuildDetailMapping::decode($json)===$mapped&&!str_contains($json,'private-path')&&!str_contains($json,'never-store'),'Snapshot roundtrip or minimization failed.');
foreach([
    [array_replace($invitation,['id'=>0]),[$doc],[$message]],
    [$invitation,[array_replace($doc,['size'=>-1])],[$message]],
    [$invitation,[array_replace($doc,['id'=>false])],[$message]],
    [$invitation,[$doc,array_replace($doc,['name'=>'Conflict'])],[$message]],
    [$invitation,[$doc],[$message,array_replace($message,['subject'=>'Conflict'])]],
    [$invitation,['error'=>'not a list'],[$message]],
    [$invitation,[$doc],[array_replace($message,['attachments'=>'invalid'])]],
] as [$bad,$docs,$messages]){
    try{TwelveBuildDetailMapping::build($bad,$docs,$messages);throw new LogicException('Invalid details accepted.');}
    catch(UnexpectedValueException $expected){}
}
$bad=$mapped;$bad['documents'][0]['path']='unexpected';
try{TwelveBuildDetailMapping::decode(json_encode($bad,JSON_THROW_ON_ERROR));throw new LogicException('Unexpected stored field accepted.');}
catch(UnexpectedValueException $expected){}
echo "12Build verified live-shaped detail, document and correspondence mapping fixtures passed\n";
