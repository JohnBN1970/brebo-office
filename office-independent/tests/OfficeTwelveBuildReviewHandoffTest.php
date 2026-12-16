<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Integrations/TwelveBuild/OfficeTwelveBuildReviewHandoff.php';

use Brebo\Office\Integrations\TwelveBuild\OfficeTwelveBuildReviewHandoff;

$expect=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$row=['external_id'=>'11','collection'=>'recent','source_status'=>'open','source_last_updated'=>'1760000000',
    'project_name'=>'Fictief project','contractor_name'=>'Fictieve aannemer','contractor_coc'=>'00123456'];
$hash=OfficeTwelveBuildReviewHandoff::fingerprint($row);
$envelope=OfficeTwelveBuildReviewHandoff::reviewEnvelope($row,$hash,['bouw'],true);
$expect($envelope===['source'=>'twelvebuild','request_id'=>'twelvebuild:'.hash('sha256','12build:11'),'disciplines'=>['bouw'],'relation_id'=>null,'building_id'=>null],'Canonical request or identity boundary changed.');
$expect(OfficeTwelveBuildReviewHandoff::reviewEnvelope($row,$hash,['bouw'],true)===$envelope,'Review replay changed durable identity.');
foreach([
    [array_replace($row,['source_last_updated'=>'1760000001']),$hash,['bouw'],true],
    [array_replace($row,['project_name'=>'Fictief gewijzigd']),$hash,['bouw'],true],
    [array_replace($row,['contractor_coc'=>'99999999']),$hash,['bouw'],true],
    [array_replace($row,['collection'=>'archive']),$hash,['bouw'],true],
    [$row,$hash,['bouw'],false],
    [$row,$hash,[],true],
    [$row,$hash,['marketing'],true],
] as [$candidate,$expected,$disciplines,$confirmed]){
    $rejected=false;
    try{OfficeTwelveBuildReviewHandoff::reviewEnvelope($candidate,$expected,$disciplines,$confirmed);}
    catch(DomainException|InvalidArgumentException){$rejected=true;}
    $expect($rejected,'Unsafe or stale review accepted.');
}
$updated=array_replace($row,['project_name'=>'Fictief nieuw','source_last_updated'=>'1760000002']);
$expect(OfficeTwelveBuildReviewHandoff::reviewEnvelope($updated,OfficeTwelveBuildReviewHandoff::fingerprint($updated),['bouw'],true)['request_id']===$envelope['request_id'],'Provider revision created a second intake identity.');
echo "12Build explicit reviewed canonical intake contract fixtures passed\n";
