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

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildDetails.php';
$fixtureDoc=array_replace($doc,['id'=>6,'name'=>'Fictieve offerte','extension'=>'xlsx']);
$layoutPayload=TwelveBuildDetailMapping::build($invitation,[$doc,$fixtureDoc],[$message]);
$layoutData=['state'=>'available','fetched_at'=>'2026-12-16 18:02:25','payload'=>$layoutPayload];
$layout=\Brebo\Office\Marketing\OfficeMarketingTwelveBuildDetails::render($layoutData);
$expect(str_contains($layout,'data-document-group="PDF"')&&str_contains($layout,'data-document-group="XLSX"')
    &&str_contains($layout,'<table class="mk-provider-table"')&&str_contains($layout,'#mk-provider-documents')
    &&str_contains($layout,'Projectdocumenten (2)')&&str_contains($layout,'Bijlagen (1)'),'Compact grouped register incomplete.');
$expect(substr_count($layout,'data-provider-document-id=')===3
    &&str_contains($layout,'&lt;script&gt;')&&!str_contains($layout,'<script>')&&!str_contains($layout,'private-path')
    &&!str_contains($layout,'PDF openen')&&str_contains($layout,'Nog niet vrijgegeven'),'Read-only grouping leaks source path or download link.');
$layoutData['file_url']=static fn(array $item):string=>'?bestand='.$item['id'].'&type='.$item['type'];
$enabled=\Brebo\Office\Marketing\OfficeMarketingTwelveBuildDetails::render($layoutData);
$expect(str_contains($enabled,'PDF openen')&&str_contains($enabled,'bestand=5&amp;type=project')
    &&str_contains($enabled,'bestand=5&amp;type=attachment')&&str_contains($enabled,'Bestand downloaden'),
    'Grouped register lost authorized document/attachment actions.');
$dom=new DOMDocument();
$old=libxml_use_internal_errors(true);
$dom->loadHTML('<?xml encoding="UTF-8" ?>'.$enabled);
libxml_clear_errors();libxml_use_internal_errors($old);
$xpath=new DOMXPath($dom);
$expect($xpath->query('//details[@data-document-group]')->length===3
    &&$xpath->query('//details[@data-document-group][@open]')->length===0
    &&$xpath->query('//table//tr[@data-provider-document-id]')->length===3,
    'Documents are not contained in collapsed accessible groups.');
echo "12Build compact document register and gated links passed\n";
