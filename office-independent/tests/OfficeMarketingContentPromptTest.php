<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingContentDraft.php';
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingContentPrompt.php';

use Brebo\Office\Marketing\OfficeMarketingContentDraft as Draft;
use Brebo\Office\Marketing\OfficeMarketingContentPrompt as Prompt;

$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); };
$input=['content_type'=>'website_project','project_id'=>'42','title'=>'Fictief projectverhaal','campaign'=>'Zomer ',
    'source_facts'=>'Alleen deze fictieve feiten zijn aangeleverd.','source_reference'=>'fixture:source',
    'instruction'=>'Maak het duidelijk voor een lezer.','body'=>'Bestaand concept zonder externe vrijgave.',
    'api_key'=>'must-never-enter-the-prompt'];
$prompt=Prompt::build($input);
$assert(strlen($prompt)<=12000 && !str_contains($prompt,'must-never-enter-the-prompt'), 'Prompt bounds or content whitelist failed.');
$marker="Aangeleverde redactievelden (JSON):\n";
$position=strpos($prompt,$marker);
$assert($position!==false,'The supplied facts must remain inspectable.');
$payload=json_decode(substr($prompt,$position+strlen($marker)),true,512,JSON_THROW_ON_ERROR);
$assert($payload['source_facts']===$input['source_facts'] && $payload['source_reference']===$input['source_reference']
    && $payload['campaign']==='Zomer ' && $payload['project_id']===42, 'Prompt changed source evidence or project/campaign context.');
$assert(str_contains($prompt,'menselijke beoordeling') && str_contains($prompt,'uitsluitend planning'), 'Prompt must distinguish an editorial proposal from execution.');
foreach (['website','website_project','google_ads','social'] as $type) {
    $copy=$input; $copy['content_type']=$type;
    $assert(strlen(Prompt::build($copy))<=12000,'Content type cannot produce a bounded proposal prompt: '.$type);
}
$blank=Draft::validate([]);
$available=Prompt::MAX_BYTES-strlen(Prompt::build($blank));
$atLimit=$blank; $atLimit['source_facts']=str_repeat('x',$available);
$assert(strlen(Prompt::build($atLimit))===12000,'The documented prompt byte limit is not exact.');
$atLimit['source_facts'].='x';
try { Prompt::build($atLimit); throw new RuntimeException('An oversized prompt was accepted.'); }
catch (InvalidArgumentException $expected) { $assert($atLimit['source_facts']===str_repeat('x',$available+1),'Prompt generation mutated or truncated source facts.'); }
$multi=$blank; $multi['body']=str_repeat('é',6000);
$assert(Draft::validate($multi)['body']===$multi['body'],'A legal stored draft was rejected because of the provider byte budget.');
try { Prompt::build($multi); throw new RuntimeException('UTF-8 prompt bytes were counted as characters.'); }
catch (InvalidArgumentException $expected) {}

echo "OfficeMarketingContentPromptTest: PASS\n";
