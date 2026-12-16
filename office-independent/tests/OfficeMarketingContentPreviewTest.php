<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingContentDraft.php';
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingContentPreview.php';

use Brebo\Office\Marketing\OfficeMarketingContentDraft as Draft;
use Brebo\Office\Marketing\OfficeMarketingContentPreview as Preview;

$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); };
$dom=static function(string $html):DOMDocument {
    $doc=new DOMDocument(); $before=libxml_use_internal_errors(true);
    $doc->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>');
    libxml_clear_errors();libxml_use_internal_errors($before);return $doc;
};
$input=['content_type'=>'website_project','project_id'=>'42','title'=>'<script>Title</script>',
    'body'=>"<img src=x onerror=alert(1)>\n<script>alert(2)</script>\n\nZichtbare tekst.",
    'campaign'=>'0','source_facts'=>'Fictieve testfeiten','source_reference'=>'fixture:source',
    'seo_title'=>'<svg onload=alert(3)>','meta_description'=>'Een "omschrijving" & tekst.',
    'media_reference'=>'https://example.invalid/tracking-image','alt_text'=>'<iframe>Geen echt beeld</iframe>',
    'landing_url'=>'https://example.invalid/project?x=1&y=2','budget_daily_eur'=>'1234,50','budget_cap_eur'=>'2000',
    'scheduled_at'=>'2026-12-09T14:30'];
$html=Preview::render($input,['project_label'=>'<b>Fictief project</b>',
    'url'=>static fn(string $path,array $query):string=>'/office-test/'.$path.'?'.http_build_query($query)]);
$doc=$dom($html);$xpath=new DOMXPath($doc);
$assert($xpath->query('//script|//img|//svg|//iframe|//object|//embed|//style')->length===0,'Preview activated user content or loaded remote media.');
$assert($xpath->query('//*[@style or @onclick or @onerror or @onload]')->length===0,'Preview exposed inline executable/style attributes.');
$assert($xpath->query('//a')->length===1 && $xpath->query('//a')->item(0)->getAttribute('href')==='/office-test/projecten/detail?id=42','Canonical project navigation was lost.');
$text=$doc->textContent;
$assert(str_contains($text,'<script>alert(2)</script>') && str_contains($text,'<b>Fictief project</b>'),'Literal editor content should remain visible as text.');
$assert(str_contains($text,'€ 1.234,50') && str_contains($text,'geen werkelijke advertentiekosten')
    && str_contains($text,'Europe/Amsterdam'),'Planning was confused with actual spending or lost its timezone.');
$assert(str_contains($text,'SEO-voorbeeld') && str_contains($text,'Campagne: 0'),'SEO or exact campaign context is absent.');
$assert($xpath->query('//*[@data-content-type="website_project"]')->length===1,'The preview lost its channel.');

$unsafe=Preview::render($input,['url'=>static fn():string=>'javascript:alert(1)']);
$assert((new DOMXPath($dom($unsafe)))->query('//a')->length===0,'A route formatter could inject an executable URL.');
$ads=$input;$ads['content_type']='google_ads';$ads['headlines']=['<img src=x>','Tweede kop','Derde kop'];
$ads['descriptions']=['Eerste fictieve omschrijving','Tweede fictieve omschrijving'];
$adDoc=$dom(Preview::render($ads));$adPath=new DOMXPath($adDoc);
$assert($adPath->query('//img')->length===0 && str_contains($adDoc->textContent,'mogelijke combinatie')
    && str_contains($adDoc->textContent,'<img src=x> | Tweede kop | Derde kop'),'Ad combination preview is unsafe or incomplete.');
$social=$input;$social['content_type']='social';$social['social_platform']='instagram';
$assert(str_contains($dom(Preview::render($social))->textContent,'Instagram · berichtvoorstel'),'Social channel mock is missing.');

$invalid=Draft::formValues(['title'=>str_repeat('x',161),'body'=>'<script>must stay text</script>']);
$invalidDoc=$dom(Preview::render($invalid));
$assert(str_contains($invalidDoc->textContent,'Corrigeer de invoer') && $invalidDoc->getElementsByTagName('script')->length===0,'Retained validation errors must render safely without a server error.');

echo "OfficeMarketingContentPreviewTest: PASS\n";
