<?php
declare(strict_types=1);
use Brebo\Office\Approval\OfficeInnovationIdea as Idea;
use Brebo\Office\Approval\OfficeInnovationIdeaSchema as Schema;
use Brebo\Office\Approval\OfficeInnovationFeasibility as Feasibility;
$root=dirname(__DIR__);
require_once $root.'/src/Approval/OfficeInnovationIdea.php';
require_once $root.'/src/Approval/OfficeInnovationIdeaSchema.php';
require_once $root.'/src/Approval/OfficeInnovationFeasibility.php';
function ideaVerify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function ideaDenied(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException $e){return;}throw new RuntimeException($label);}
$session=str_repeat('a',64);$id=str_repeat('b',32);$event=str_repeat('c',32);
$origin='https://office-test.brebobv.nl';
$base=['request_id'=>$id,'csrf'=>Idea::csrf($session,$id),'category'=>'material','title'=>'Circulair stelkozijn',
    'problem'=>'Reststromen worden nog niet hoogwaardig toegepast.',
    'proposal'=>'Onderzoek een composietprofiel met gerecyclede vezels.','benefit'=>'Minder primaire grondstoffen.'];
$payload=Idea::submitPayload($base,'19',$session,$origin);
ideaVerify($payload['idea_uuid']===$id&&$payload['created_by_operator_id']===19
    &&$payload['category']==='material'&&$payload['allow_duplicate']===false,'normalized Office idea payload');
ideaVerify(!isset($payload['delivery'],$payload['release'],$payload['sessionId'],$payload['csrf']),
    'no external dispatch or session data');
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
ideaVerify($review['actor_operator_id']===19&&$review['expected_revision']===1
    &&$review['status']==='screening'&&$review['idea_uuid']===$id,'admin review payload');
ideaDenied(fn()=>Idea::transitionPayload($transition,'19',$session,$origin,false),'non-admin cannot decide');
ideaDenied(fn()=>Idea::transitionPayload($transition,'19',$session,'https://office.brebobv.nl',true),'production origin denied');
ideaDenied(fn()=>Idea::transitionPayload(array_replace($transition,['status'=>'approved']),'19',$session,$origin,true),
    'decision requires reason');
ideaDenied(fn()=>Idea::transitionPayload(array_replace($transition,['event_id'=>'../bad']),'19',$session,$origin,true),
    'invalid event identifier denied');
$statements=Schema::statements();
ideaVerify(count($statements)===2,'two additive Office-owned tables');
ideaVerify(array_keys(Schema::COLUMNS)===['office_innovation_ideas','office_innovation_idea_events'],'canonical schema tables');
foreach($statements as $statement) ideaVerify(str_starts_with($statement,'CREATE TABLE IF NOT EXISTS office_innovation_')
    &&str_contains($statement,'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'),'InnoDB additive schema');
ideaVerify(str_contains($statements[1],'uq_innovation_event_uuid')
    &&str_contains($statements[1],'uq_innovation_idea_revision')
    &&str_contains($statements[1],'ON DELETE RESTRICT'),'append-only event integrity');

$handler=file_get_contents($root.'/public/office-innovation-ideas.php');
ideaVerify(str_contains($handler,'use Brebo\\Office\\Approval\\OfficeInnovationIdeaRepository;'),
    'global web handler imports the actual namespaced repository');
foreach(['OfficeMount::isTest()','office-test.brebobv.nl','brebo_office_test',
    'OFFICE_TEST_INNOVATION_IDEAS_ENABLED','OfficeTestSiteAdministratorAccess','HTTP_ORIGIN',
    'Cache-Control: no-store','htmlspecialchars','OfficeInnovationIdeaRepository'] as $gate) {
    ideaVerify(str_contains($handler,$gate),'route security gate '.$gate);
}
ideaVerify(str_contains($handler,'->listForOperator($operator->operatorId,$requestedPage)'),'owner-scoped Office repository list');
ideaVerify(str_contains($handler,'->create($operator->operatorId,$payload)'),'native Office DB create');
ideaVerify(str_contains($handler,'->transition($operator->operatorId,$payload)'),'native Office DB decision');
ideaVerify(!str_contains($handler,'OfficeDevelopmentRequest::call'),'no broker as business-data store');
ideaVerify(!preg_match('/\b(?:exec|shell_exec|system|proc_open|passthru)\s*\(/',$handler),
    'no shell execution in idea route');
$repository=file_get_contents($root.'/src/Approval/OfficeInnovationIdeaRepository.php');
foreach(['OfficeTestSiteAdministratorAccess','beginTransaction','FOR UPDATE','office_innovation_ideas',
    'office_innovation_idea_events','expected_revision','event_uuid=?','OfficeInnovationIdeaSchema::ready'] as $gate) {
    ideaVerify(str_contains($repository,$gate),'repository contract '.$gate);
}
ideaVerify(!str_contains($handler,'<style>')&&str_contains($handler,'/office-test/assets/office-development-panel.css'),'central scoped stylesheet');
ideaVerify(str_contains(file_get_contents($root.'/resources/office-development-panel.css'),'.office-innovation-page .idea-board'),'central board stylesheet present');
ideaVerify(!preg_match('/(?:^|[{},])\s*\.idea-/m',file_get_contents($root.'/resources/office-development-panel.css')),'idea styles scoped to their page');
ideaVerify(str_contains($repository,'PAGE_SIZE = 20')&&str_contains($repository,'GROUP BY status')&&str_contains($repository,'OFFSET '),'bounded paginated list with complete scoped counts');
ideaVerify(str_contains($handler,'Volgende pagina')&&str_contains($handler,'Vorige pagina'),'list navigation');
$index=file_get_contents($root.'/public/index.php');
ideaVerify(str_contains($index,"'/office-test/ideeenbus' => 'office-innovation-ideas.php'")
    &&str_contains($index,'OFFICE_TEST_INNOVATION_IDEAS_ENABLED'),'feature-gated route registration');
$navigation=file_get_contents($root.'/src/Intake/OfficeNavigation.php');
ideaVerify(str_contains($navigation,'innovationVisible')
    &&str_contains($navigation,"['Ideeënbus','/office-test/ideeenbus']"),'gated innovation navigation');
$migration=file_get_contents(dirname(__DIR__,2).'/scripts/deployment/office_test_migrate.php');
ideaVerify(str_contains($migration,'OFFICE_TEST_INNOVATION_IDEAS_SCHEMA_INSTALL')
    &&str_contains($migration,'OfficeInnovationIdeaSchema::ready'),'central schema migration and verification');
$deployment=dirname(__DIR__,2).'/scripts/deployment';
$acceptance=file_get_contents($deployment.'/office_test_acceptance.php');
$helper=file_get_contents($deployment.'/office_test_innovation_idea_acceptance.php');
ideaVerify(str_contains($acceptance,"require_once __DIR__.'/office_test_innovation_idea_acceptance.php';")
    &&str_contains($acceptance,'officeTestInnovationIdeaAcceptance($db,$active,$fixture)')
    &&!str_contains($acceptance,'/scripts/deployment/office_test_innovation_idea_acceptance.php'),
    'acceptance helper loaded from deployment package, not the active release');
foreach(['OfficeInnovationIdea','OfficeInnovationIdeaSchema','OfficeInnovationIdeaRepository'] as $class){
    ideaVerify(str_contains($helper,'$active.\'/src/Approval/'.$class.'.php\''),
        'acceptance uses active installed class '.$class);
}
require_once $deployment.'/office_test_innovation_idea_acceptance.php';
$parameters=(new ReflectionFunction('officeTestInnovationIdeaAcceptance'))->getParameters();
ideaVerify(array_map(static fn(ReflectionParameter $p):string=>$p->getName(),$parameters)===['db','active','fixture'],
    'helper can load and receives verified active release root');
// Local research is independent of the provider, and has no verified-fact claim.
$researchNonce=str_repeat('d',32);
$research=['idea_id'=>$id,'expected_revision'=>'2','research_id'=>$researchNonce,
    'research_csrf'=>Feasibility::csrf($session,$id,2,$researchNonce),'mode'=>'local'];
ideaVerify(Feasibility::request($research+['question'=>'Do not send this.'],'19',$session,$origin)['question']===null,'internal research never sends a question');
ideaDenied(fn()=>Feasibility::request(array_replace($research,['expected_revision'=>'3']),'19',$session,$origin),'research revision bound CSRF');
ideaDenied(fn()=>Feasibility::request(array_replace($research,['idea_id'=>str_repeat('e',32)]),'19',$session,$origin),'research idea bound CSRF');
ideaDenied(fn()=>Feasibility::request($research,'19',$session,'https://office.brebobv.nl'),'production research denied');
foreach(Feasibility::CRITERIA as [$label,$question])ideaVerify(str_contains(Feasibility::localNote('process',2),$label),'complete local criterion '.$label);
ideaVerify(strlen(Feasibility::localNote('process',2))<=4000&&str_contains(Feasibility::localNote('software',2),'Sandbox-proef'),'bounded category-specific worksheet');
$flags=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_TEST_INNOVATION_IDEAS_ENABLED'=>'enabled','OFFICE_TEST_AI_PROPOSALS_ENABLED'=>'enabled',
    'OFFICE_TEST_AI_INNOVATION_ENABLED'=>'enabled','OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED'=>'enabled',
    'OFFICE_TEST_AI_INNOVATION_WEB_ENABLED'=>'enabled','OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED'=>'enabled','OFFICE_INTEGRATION_SHARED_SECRET'=>str_repeat('z',32)];
$old=[];foreach($flags as $key=>$value){$old[$key]=getenv($key);putenv($key.'='.$value);}
try{
    $question='Fictieve algemene onderzoeksvraag';
    $ai=array_replace($research,['mode'=>'ai','question'=>$question]);
    ideaDenied(fn()=>Feasibility::request($ai,'19',$session,$origin),'AI requires explicit public scope');
    $ai['public_scope_confirmed']='yes';
    ideaVerify(Feasibility::request($ai,'19',$session,$origin)['question']===$question,'exact cleared question');
    $web=array_replace($ai,['mode'=>'web','criterion'=>'technical']);
    ideaDenied(fn()=>Feasibility::request($web,'19',$session,$origin),'separate web consent');
    $web['web_scope_confirmed']='yes';
    ideaVerify(Feasibility::request($web,'19',$session,$origin)['criterion']==='technical','web criterion and consent');
    ideaDenied(fn()=>Feasibility::request(array_replace($web,['criterion'=>'unknown']),'19',$session,$origin),'unknown research criterion');
    putenv('OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED=disabled');
    ideaDenied(fn()=>Feasibility::request($web,'19',$session,$origin),'separate web privacy gate');
    putenv('OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED=enabled');
    $webProposal=['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['category'=>'process','questionSha256'=>hash('sha256',$question),'criterion'=>'technical'],
        'innovationWebResearch'=>['status'=>'sources_found','segments'=>[['text'=>'Fictieve bronbevinding.','citations'=>[1]]],
            'sources'=>[['url'=>'https://example.org/research','title'=>'Fictieve bron']]]];
    $webResult=Feasibility::webNote($webProposal,'process',$question,'technical',2);
    ideaVerify(str_contains($webResult['note'],'[bron 1]')&&str_contains($webResult['note'],'nog niet onafhankelijk gecontroleerd')
        &&Feasibility::savedSourceUrls($webResult['note'])===[1=>'https://example.org/research'],'web preview and saved URLs');
    $parts=[['text'=>'Brontekst (https://example.','citations'=>[1]],
        ['text'=>'org/research) en https://example.net/onbekend.','citations'=>[2]],
        ['text'=>' Niet onderzocht.','citations'=>[]]];
    $compact=Feasibility::compactWebSegments($parts);
    ideaVerify(!str_contains(implode('',array_column($compact,'text')),'https://')
        &&array_column($compact,'citations')===array_column($parts,'citations'),'compact URLs across segment boundaries without losing citation IDs');
    foreach(['javascript:alert(1)','https://user@example.org/path','https://localhost/path','https://example.org\\path'] as $badUrl){
        ideaVerify(!Feasibility::isSourceUrl($badUrl),'unsafe external source denied');
        $bad=$webProposal;$bad['innovationWebResearch']['sources'][0]['url']=$badUrl;
        $denied=false;try{Feasibility::webNote($bad,'process',$question,'technical',2);}catch(RuntimeException){$denied=true;}
        ideaVerify($denied,'invalid source rejected before display');
    }
    $bad=$webProposal;$bad['innovationWebResearch']['segments'][0]['citations']=[2];
    $denied=false;try{Feasibility::webNote($bad,'process',$question,'technical',2);}catch(RuntimeException){$denied=true;}
    ideaVerify($denied,'unlinked source rejected');
    $denied=false;try{Feasibility::webNote($webProposal,'process',$question,'pilot',2);}catch(RuntimeException){$denied=true;}
    ideaVerify($denied,'wrong web criterion rejected');
    $empty=$webProposal;$empty['innovationWebResearch']=['status'=>'no_sources','segments'=>[['text'=>'Niet onderbouwde fictieve tekst','citations'=>[]]],'sources'=>[]];
    $emptyResult=Feasibility::webNote($empty,'process',$question,'technical',2);
    ideaVerify(!str_contains($emptyResult['note'],'Niet onderbouwde fictieve tekst')&&str_contains($emptyResult['note'],'Geen bruikbare bronverwijzing'),'no uncited findings');
    putenv('OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED=disabled');
    ideaDenied(fn()=>Feasibility::request($ai,'19',$session,$origin),'privacy gate');
    $criteria=array_fill_keys(array_keys(Feasibility::CRITERIA),['hypothesis'=>'Fictieve aanname.','counterpoint'=>'Fictief tegenbewijs.','verification'=>'Fictieve proef met meetgrens.']);
    $proposal=['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['category'=>'process','questionSha256'=>hash('sha256',$question)],
        'innovationFeasibility'=>['criteria'=>$criteria,'human_review_required'=>true]];
    $note=Feasibility::aiNote($proposal,'process',$question,2);
    ideaVerify(str_contains($note,'geen bronnen geverifieerd')&&str_contains($note,$question)&&strlen($note)<=4000,'AI draft is explicit and bounded');
    $bad=$proposal;unset($bad['innovationFeasibility']['criteria']['pilot']);
    $denied=false;try{Feasibility::aiNote($bad,'process',$question,2);}catch(RuntimeException){$denied=true;}
    ideaVerify($denied,'incomplete AI proposal denied');
    $denied=false;try{Feasibility::aiNote($proposal,'process','Andere fictieve vraag',2);}catch(RuntimeException){$denied=true;}
    ideaVerify($denied,'wrong AI source denied');
}finally{foreach($old as $key=>$value){if($value===false)putenv($key);else putenv($key.'='.$value);}}

// Read-only activation preflight: deliberately no live Worker or provider call in CI.
require_once $root.'/deployment/vps/innovation-ai-preflight.php';
$preflightClass=\Brebo\Office\Deployment\InnovationAiPreflight::class;
$pool="[brebo-office-test]\n";
foreach($preflightClass::FLAGS as $flag)$pool.="env[".$flag."] = enabled\n";
$pool.="env[OFFICE_INTEGRATION_SHARED_SECRET] = \"".str_repeat('x',32)."\"\n";
$parsed=$preflightClass::pool($pool);
ideaVerify(count(array_filter($parsed['flags'],static fn($v)=>$v==='enabled'))===6
    &&$parsed['secret_status']==='LITERAL_PRESENT','all six explicit test flags recognized');
$parsed=$preflightClass::pool(str_replace(str_repeat('x',32),'$INHERITED_SECRET',$pool));
ideaVerify($parsed['secret']===null&&$parsed['secret_status']==='MANUAL_RUNTIME_VERIFICATION_REQUIRED','never resolve inherited secret');
$parsed=$preflightClass::pool(str_replace('env[OFFICE_TEST_AI_INNOVATION_WEB_ENABLED] = enabled','env[OFFICE_TEST_AI_INNOVATION_WEB_ENABLED] = disabled',$pool));
ideaVerify($parsed['flags']['OFFICE_TEST_AI_INNOVATION_WEB_ENABLED']==='disabled','explicit disabled preserved');
foreach([$pool."\n[www]\n",$pool."\ninclude=/tmp/other.conf\n",$pool."\nenv[OFFICE_TEST_AI_INNOVATION_WEB_ENABLED] = disabled\n"] as $bad){
    $denied=false;try{$preflightClass::pool($bad);}catch(RuntimeException){$denied=true;}
    ideaVerify($denied,'ambiguous pool rejected');
}
$probeId='12345678-1234-4234-8234-123456789abc';
$probe=['status'=>'error','request_id'=>$probeId,'error'=>['code'=>'invalid_request','message'=>'Invalid public research request.']];
ideaVerify($preflightClass::classify(400,$probe,$probeId)==='ROUTE_AND_WORKER_FLAGS_CONFIRMED','exact signed web route error');
$probe['error']['message']='Invalid agent request.';
ideaVerify($preflightClass::classify(400,$probe,$probeId)==='WEB_CONTRACT_NOT_CONFIRMED','old generic agent is not false positive');
ideaVerify($preflightClass::classify(400,$probe,'different')==='UNCONFIRMED_RESPONSE','wrong response correlation');
ideaVerify(json_decode($preflightClass::PROBE_BODY,true)===['kind'=>'innovation_web_research'],'probe has no research question or consent');

// Manual scenario arithmetic, with explicit missing/zero and negative-flow behavior.
require_once $root.'/src/Approval/OfficeInnovationBusinessCase.php';
require_once $root.'/src/Documents/OfficeInnovationReport.php';
$businessClass=\Brebo\Office\Approval\OfficeInnovationBusinessCase::class;
$scenarioInput=['investment'=>'12000,00','annual_benefit'=>'8000','annual_cost'=>'2000.00','horizon'=>'5','assumptions'=>'Fictieve volumes en prijzen, nog te toetsen.'];
$scenario=$businessClass::calculate($scenarioInput);
ideaVerify($scenario['annual_net']===600000&&$scenario['net_over_horizon']===1800000&&$scenario['payback_years']===2,'manual scenario exact cents and payback');
foreach(["\r\n","\r","\n"] as $lineEnding){
    $multiline=$businessClass::calculate(array_replace($scenarioInput,['assumptions'=>"Fictieve volumes.".$lineEnding."Prijzen nog te toetsen."]));
    ideaVerify($multiline['assumptions']==="Fictieve volumes.\nPrijzen nog te toetsen."&&$multiline['annual_net']===600000,'normalize browser textarea line endings without changing calculation');
}
ideaDenied(fn()=>$businessClass::calculate(array_replace($scenarioInput,['assumptions'=>"Fictieve grondslag\x00 met verboden teken."])),'other control characters remain denied');
$scenario=$businessClass::calculate(array_replace($scenarioInput,['annual_benefit'=>'1000']));
ideaVerify($scenario['annual_net']===-100000&&$scenario['net_over_horizon']===-1700000&&$scenario['payback_years']===null,'negative flow no payback');
ideaVerify($businessClass::calculate(array_replace($scenarioInput,['investment'=>'0']))['payback_years']===null,'zero investment no payback ratio');
foreach([['annual_cost'=>''],['investment'=>'-1'],['investment'=>'1e5'],['investment'=>'100000000'],['annual_benefit'=>'1,234'],['horizon'=>'21'],['assumptions'=>null],['assumptions'=>[]],['assumptions'=>str_repeat('a',1001)]] as $bad){
    ideaDenied(fn()=>$businessClass::calculate(array_replace($scenarioInput,$bad)),'invalid scenario input denied');
}
foreach([''," \r\n ",'OK'] as $optional){
    $optionalInput=array_replace($scenarioInput,['assumptions'=>$optional]);
    $optionalResult=$businessClass::calculate($optionalInput);
    ideaVerify($optionalResult['assumptions']===trim($optional)&&$optionalResult['net_over_horizon']===1800000,'optional short or empty note does not block arithmetic');
    if(trim($optional)==='')ideaVerify(str_contains($businessClass::note($optionalInput,4),'Nog niet onderbouwd: geen grondslag of bronnen opgegeven.'),'empty note explicitly unsubstantiated');
}
$missingNote=$scenarioInput;unset($missingNote['assumptions']);
ideaVerify($businessClass::calculate($missingNote)['annual_net']===600000&&str_contains($businessClass::note($missingNote,4),'Nog niet onderbouwd:'),'omitted optional note accepted');
$scenarioNote=$businessClass::note($scenarioInput,4);
ideaVerify(str_starts_with($scenarioNote,Idea::BUSINESSCASE_HEADER."\n")&&str_contains($scenarioNote,'EUR 18.000,00')&&strlen($scenarioNote)<=4000,'scenario note uses existing bounded review contract');
$sharedClass=\Brebo\Office\Finance\OfficeInvestmentScenario::class;
ideaVerify($sharedClass::calculate($scenarioInput)===$businessClass::calculate($scenarioInput),'innovation delegates to shared investment calculator');

$plannedRows=[
    ['month'=>'2027-01','investment'=>'100','benefit'=>'0','cost'=>'0'],
    ['month'=>'2027-02','investment'=>'0','benefit'=>'120','cost'=>'0'],
    ['month'=>'2027-03','investment'=>'100','benefit'=>'0','cost'=>'0'],
    ['month'=>'2027-04','investment'=>'0','benefit'=>'90','cost'=>'10'],
];
$plannedInput=['start_month'=>'2027-01','months'=>4,'cash_flows'=>$plannedRows];
$planned=$sharedClass::calculateTimeline($plannedInput);
ideaVerify($planned['investment']===20000&&$planned['net_over_horizon']===0&&$planned['peak_funding']===10000&&$planned['payback_date']==='2027-04-30','dated staged investment and sustained break-even');
ideaVerify($planned['timeline'][1]['cumulative']===2000&&$planned['timeline'][2]['cumulative']===-8000,'temporary crossing is not final payback');
$short=$sharedClass::calculateTimeline(['start_month'=>'2027-01','months'=>3,'cash_flows'=>array_slice($plannedRows,0,3)]);
ideaVerify($short['payback_date']===null,'unrecovered investment has no date');
$zero=$sharedClass::calculateTimeline(['start_month'=>'2028-02','months'=>1,'cash_flows'=>[['month'=>'2028-02','investment'=>'0','benefit'=>'10','cost'=>'0']]]);
ideaVerify($zero['payback_date']===null&&$zero['timeline'][0]['month_end']==='2028-02-29','zero investment and leap month');
ideaDenied(fn()=>$sharedClass::calculateTimeline(array_replace($plannedInput,['months'=>5])),'missing month rejected');
$badRows=$plannedRows;$badRows[1]['month']='2027-01';
ideaDenied(fn()=>$sharedClass::calculateTimeline(array_replace($plannedInput,['cash_flows'=>$badRows])),'duplicate month rejected');
$badRows=$plannedRows;$badRows[0]['investment']='-1';
ideaDenied(fn()=>$sharedClass::calculateTimeline(array_replace($plannedInput,['cash_flows'=>$badRows])),'negative input rejected');

$cards=$sharedClass::cards($sharedClass::calculate($scenarioInput));
ideaVerify(array_column($cards,'value')===['€ 6.000,00','2,00 jaar','€ 18.000,00'],'shared exact KPI values');
$negativeCards=$sharedClass::cards($sharedClass::calculate(array_replace($scenarioInput,['annual_benefit'=>'1000'])));
ideaVerify($negativeCards[1]['value']==='Geen'&&$negativeCards[0]['tone']==='negative'&&$negativeCards[2]['tone']==='negative','negative scenario not shown as a successful payback');
$zeroCards=$sharedClass::cards($sharedClass::calculate(array_replace($scenarioInput,['investment'=>'0'])));
ideaVerify($zeroCards[1]['value']==='N.v.t.','zero initial investment does not fabricate payback');
$longCards=$sharedClass::cards($sharedClass::calculate(array_replace($scenarioInput,['horizon'=>'1'])));
ideaVerify($longCards[1]['tone']==='negative'&&str_contains($longCards[1]['detail'],'buiten'),'payback outside horizon flagged');
$restored=$businessClass::fromSavedNote($scenarioNote);
ideaVerify($restored!==null&&$restored['annual_net']===600000&&$restored['net_over_horizon']===1800000,'saved note amounts are independently recalculated');
ideaVerify($businessClass::fromSavedNote(str_replace('EUR 18.000,00','EUR 999.000,00',$scenarioNote))===null,'inconsistent saved totals never become KPI cards');
ideaVerify($businessClass::fromSavedNote(str_replace('Initiële investering: EUR 12.000,00','Initiële investering: EUR 2.000,00',$scenarioNote))===null,'edited input with stale total denied');
ideaVerify($businessClass::fromSavedNote(Idea::BUSINESSCASE_HEADER."\nFictieve onvolledige notitie")===null,'incomplete note denied');
$sample=['revision'=>5,'title'=>'Fictief haalbaarheidsidee','category'=>'process','status'=>'feasibility','priority'=>'normal',
    'problem'=>'Fictief probleem','proposal'=>'Fictieve oplossing','benefit'=>'Mogelijke besparing','assessment'=>'','decision_reason'=>''];
$reportClass=\Brebo\Office\Documents\OfficeInnovationReport::class;
$report=$reportClass::build($sample,[],null);
$json=json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
ideaVerify(str_contains($json,'0 van 10 criteria opgeslagen')&&str_contains($json,'Nog niet berekend')&&str_contains($json,'Geen technische vrijgave, investering of automatisch GO/NO-GO-besluit.'),'empty report explicitly incomplete');
foreach(Feasibility::CRITERIA as [$label])ideaVerify(str_contains($json,$label),'all ten criteria in report');
$report=$reportClass::build($sample,[],['revision'=>5,'created'=>'2026-12-13 18:00:00','assessment'=>$scenarioNote]);
ideaVerify(str_contains(json_encode($report,JSON_UNESCAPED_UNICODE),'EUR 18.000,00'),'saved scenario included without inventing new inputs');
ideaDenied(fn()=>$reportClass::build($sample,[],['revision'=>6,'created'=>'2026-12-13 18:00:00','assessment'=>$scenarioNote]),'future scenario rejected');
echo "OFFICE_INNOVATION_IDEA_PASS\n";
