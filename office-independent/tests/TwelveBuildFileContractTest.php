<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Integrations/TwelveBuild/TwelveBuildDocumentSelection.php';
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildFileGateway.php';
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection as Selection;
use Brebo\Office\Marketing\OfficeMarketingTwelveBuildFileGateway as Gateway;

$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$bytes='%PDF-fixture';
$doc=['id'=>'7','type'=>'project','name'=>"Fictief/tekening\\naam",'extension'=>'pdf','size'=>(string)strlen($bytes)];
$payload=['documents'=>[$doc],'communication'=>[['attachments'=>[array_replace($doc,['id'=>'8','type'=>'attachment'])]]]];
$expect(Selection::find($payload,'project','7')===$doc && Selection::find($payload,'attachment','8')['id']==='8','Document membership not resolved.');
$expect(Selection::find($payload,'attachment','7')===null&&Selection::find($payload,'project','8')===null
    &&Selection::find($payload,'../../file','7')===null&&Selection::find($payload,'project','07')===null,'Unsafe or cross-type identity accepted.');
$expect(!Selection::eligible(array_replace($doc,['size'=>'67108865']))&&!Selection::eligible(array_replace($doc,['size'=>'0']))
    &&!Selection::eligible(array_replace($doc,['size'=>'1e2'])),'Unbounded size accepted.');
$conflict=$payload;$conflict['communication'][0]['attachments'][]=array_replace($doc,['name'=>'Other']);
$expect(Selection::find($conflict,'project','7')===null,'Conflicting document metadata accepted.');
$expect(Selection::filename($doc)==='Fictief_tekening_naam.pdf','Unsafe filename retained.');
$source=['external_id'=>'11','source_last_updated'=>'1760000000'];
$run=static function(string $response)use($source,$doc):array{
    [$a,$b]=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,STREAM_IPPROTO_IP);
    fwrite($b,$response);stream_socket_shutdown($b,STREAM_SHUT_WR);
    try{
        $result=(new Gateway(static fn()=>$a))->fetch($source,$doc);
        $request=json_decode((string)fgets($b),true,8,JSON_THROW_ON_ERROR);
        if($request!==['invitation'=>'11','revision'=>'1760000000','type'=>'project','document'=>'7'])
            throw new RuntimeException('Unexpected local file request contract.');
        return $result;
    }finally{fclose($b);}
};
$header=json_encode(['status'=>'ok','size'=>strlen($bytes),'pdf'=>true],JSON_THROW_ON_ERROR)."\n";
$result=$run($header.$bytes);
$expect($result['filename']==='Fictief_tekening_naam.pdf'&&stream_get_contents($result['stream'])===$bytes,'Complete local file protocol failed.');
fclose($result['stream']);
foreach([$header.substr($bytes,0,-1),$header.$bytes.'x',$header.str_repeat('x',strlen($bytes)),
    "{\"status\":\"unavailable\"}\n"] as $bad){
    try{$run($bad);throw new LogicException('Incomplete, invalid or denied response accepted.');}catch(RuntimeException $expected){}
}
echo "12Build private file membership, bounded protocol, PDF validation and filename fixtures passed\n";
