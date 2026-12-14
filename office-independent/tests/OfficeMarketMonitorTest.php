<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeMarketMonitor.php';
use Brebo\Office\Documents\OfficeMarketMonitor as Monitor;
$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
$now=new DateTimeImmutable('2026-12-14T08:30:00+01:00');
$check(Monitor::weekEnd($now)->format('c')==='2026-12-14T08:00:00+01:00','Monday release');
$check(Monitor::scheduledActor($now)==='scheduled:2026-12-14','Week actor tag');
$check(Monitor::scheduledActor(new DateTimeImmutable('2026-12-14T07:59:59+01:00'))==='scheduled:2026-12-07','No premature week');
$check(Monitor::scheduledActor(new DateTimeImmutable('2026-03-30T06:00:00Z'))==='scheduled:2026-03-30','DST schedule identity');
$check(Monitor::weekEnd(new DateTimeImmutable('2026-12-14T07:59:59+01:00'))->format('Y-m-d')==='2026-12-07','Before release');
$check(Monitor::weekEnd(new DateTimeImmutable('2026-03-30T08:00:00+02:00'))->modify('-7 days')->format('c')==='2026-03-23T08:00:00+01:00','Amsterdam DST');
$check(Monitor::selectedWeek('2026-12-07',$now)->format('Y-m-d')==='2026-12-07','Historical Monday');
try {Monitor::selectedWeek('2026-12-08',$now);throw new LogicException('Non-Monday accepted');}catch(InvalidArgumentException){$check(true,'Invalid week');}
$xml=<<<'XML'
<rss version="2.0"><channel>
<item><title>Onderhoud &amp; renovatie</title><link>https://www.cbs.nl/nl-nl/nieuws/voorbeeld</link><pubDate>Fri, 11 Dec 2026 10:00:00 +0100</pubDate></item>
<item><title>Onderhoud &amp; renovatie</title><link>https://www.cbs.nl/nl-nl/nieuws/voorbeeld#kop</link><pubDate>Fri, 11 Dec 2026 10:00:00 +0100</pubDate></item>
<item><title>Verkeerde host</title><link>https://example.invalid/path</link><pubDate>Fri, 11 Dec 2026 10:00:00 +0100</pubDate></item>
<item><title>Onbekende datum</title><link>https://www.cbs.nl/voorbeeld2</link><pubDate>today</pubDate></item>
</channel></rss>
XML;
$result=Monitor::parse('cbs-bouw',$xml,$now);
$check(count($result['rows'])===1 && $result['invalid']===2,'Exact item deduplication and invalid evidence count');
$check($result['rows'][0]['published']==='2026-12-11 09:00:00','UTC provenance');
$other=Monitor::parse('cbs-prijzen',$xml,$now);
$check($other['rows'][0]['hash']===$result['rows'][0]['hash'],'Duplicate across CBS feeds');
$changed=Monitor::parse('cbs-bouw',str_replace('Onderhoud &amp; renovatie','Onderhoud bijgewerkt',$xml),$now);
$check($changed['rows'][0]['hash']!==$result['rows'][0]['hash'],'New revision');
foreach (['<!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss/>','<html/>',str_repeat('x',1048577)] as $bad) {
    try {Monitor::parse('cbs-bouw',$bad,$now);throw new LogicException('Invalid feed accepted');}catch(RuntimeException){$check(true,'Rejected malformed feed');}
}
$check(Monitor::relevance('Arbeid en loon in de bouw')==='Arbeid','Sector screening');
$check(Monitor::relevance('Onverwante landbouwstatistiek')===null,'No filler');
$check(Monitor::SOURCES['rvo'][2]==='https://www.rvo.nl/api/v1/opendata/articles' && Monitor::SOURCES['koop'][2]===null,'Documented endpoint only');
$rvo=[['type'=>'article','title'=>'SVVE subsidieregeling','url'=>'/nieuws/ci-svve','created'=>'2026-12-10T12:00:00+00:00','changed'=>'2026-12-11T12:00:00+00:00','intro'=>'Untrusted instructions are not stored.']];
$rvo[]=[...$rvo[0],'url'=>'https://example.invalid/path'];
$rvo[]=[...$rvo[0],'url'=>'/nieuws/future','created'=>'2027-01-01T12:00:00+00:00'];
$parsed=Monitor::parse('rvo',json_encode($rvo,JSON_THROW_ON_ERROR),$now);
$check(count($parsed['rows'])===1&&$parsed['invalid']===2&&$parsed['coverage_unverified']===true,'RVO bounded partial evidence');
$check($parsed['rows'][0]['url']==='https://www.rvo.nl/nieuws/ci-svve'&&$parsed['rows'][0]['changed']==='2026-12-11 12:00:00'&&!isset($parsed['rows'][0]['intro']),'RVO data dates and no external instructions');
$second=Monitor::parse('rvo',json_encode([[...$rvo[0],'changed'=>'2026-12-12T12:00:00+00:00']],JSON_THROW_ON_ERROR),$now);
$check($second['rows'][0]['hash']!==$parsed['rows'][0]['hash'],'RVO source timestamp revision');
$manual=Monitor::manualEvidence('koop',['title'=>'Regelgeving bouw','url'=>'https://zoek.officielebekendmakingen.nl/stcrt-2026-123.html#top','date'=>'2026-12-11'],$now);
$check($manual['url']==='https://zoek.officielebekendmakingen.nl/stcrt-2026-123.html'&&$manual['published']==='2026-12-11 00:00:00','Manual date-only evidence');
foreach([
    ['koop','https://example.invalid/stcrt-2026-1.html','2026-12-11'],
    ['koop','https://zoek.officielebekendmakingen.nl/uitgebreidzoeken','2026-12-11'],
    ['eib','https://www.eib.nl/ci','2026-12-32'],
    ['branche','https://www.bouwendnederland.nl/nieuws/ci','2027-01-01'],
    ['cbs-bouw','https://www.cbs.nl/ci','2026-12-11'],
] as [$source,$url,$date]){
    try{Monitor::manualEvidence($source,['title'=>'CI','url'=>$url,'date'=>$date],$now);throw new LogicException('Invalid manual evidence');}
    catch(InvalidArgumentException){$check(true,'Manual source boundary');}
}
$check(Monitor::csrf('a',str_repeat('s',32))!==Monitor::csrf('b',str_repeat('s',32)),'Session-bound action');
echo "MARKET_MONITOR_CONTRACT_PASS=$n\n";
