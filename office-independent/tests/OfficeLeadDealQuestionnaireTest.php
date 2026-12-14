<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Process/OfficeLeadQualification.php';
require_once dirname(__DIR__).'/src/Process/OfficeFr201FormView.php';
require_once dirname(__DIR__).'/src/Crm/OfficeDealQuestionnaire.php';
use Brebo\Office\Process\OfficeLeadQualification as Lead;
use Brebo\Office\Process\OfficeFr201FormView as View;
use Brebo\Office\Crm\OfficeDealQuestionnaire as Deal;

$assert=static function(bool $ok,string $label):void {if (!$ok) throw new RuntimeException($label);};
$reject=static function(callable $fn,string $label) use ($assert):void {
    try {$fn();} catch (InvalidArgumentException|DomainException $e) {return;}
    $assert(false,$label);
};

$services=Lead::encodeServices(['mjop','kozijnen','mjop','']);
$assert($services==='kozijnen,mjop','canonical multi-service order');
$reject(static fn()=>Lead::encodeServices(['invented']),'unknown service accepted');
$reject(static fn()=>Lead::normalize('qual_credit','maybe'),'unknown credit answer accepted');
$reject(static fn()=>Lead::normalize('qual_followup_date','2026-02-31'),'invalid follow-up date accepted');
$lead=['qual_services'=>$services,'qual_company'=>'yes','qual_scope'=>'yes','qual_credit'=>'no','qual_budget'=>'unknown'];
$actions=Lead::actions($lead);
$assert(!isset($actions['credit_check'])&&isset($actions['budget'])&&!isset($actions['service']),'credit no / unknown budget policy');
$assert(isset(Lead::actions(array_replace($lead,['qual_credit'=>'yes']))['credit_check']),'required credit check');
$assert(isset(Lead::actions(array_replace($lead,['qual_credit'=>'yes','qual_credit_result'=>'positive']))['credit_check']),'positive check without evidence');
$assert(!isset(Lead::actions(array_replace($lead,['qual_credit'=>'yes','qual_credit_result'=>'positive','qual_credit_ref'=>'reference']))['credit_check']),'reference recorded, no automatic commercial release');
$html=View::render(10,$lead,1,'/office-test/crm/aanvragen/detail?id=10','csrf',true);
$assert(str_contains($html,'Lead kwalificeren')&&str_contains($html,'name="fr201[qual_services][]"')&&str_contains($html,'<details><summary>Reeds ontvangen technische gegevens'),'short lead view');
$assert(!str_contains($html,'name="intake[q_mjop_depth]"'),'technical Deal question leaked into lead');
$readOnly=View::render(10,$lead,1,'/office-test/crm/aanvragen/detail?id=10','csrf',false);
$assert(!str_contains($readOnly,'<form')&&!str_contains($readOnly,'name="fr201['),'read-only lead control');

$mjop=Deal::fields(['mjop']);
$assert(isset($mjop['q_mjop_existing'],$mjop['q_mjop_depth'],$mjop['q_mjop_sustainability'],$mjop['q_mjop_horizon'],$mjop['q_depreciation']),'MJOP fields');
$assert(!isset($mjop['q_window_schedule'],$mjop['q_measurements'],$mjop['q_energy_docs']),'irrelevant questions shown');
$assert(isset(Deal::fields(['mjop'],['q_mjop_sustainability'=>'yes'])['q_energy_docs']),'DMJOP follow-up');
$window=Deal::fields(['kozijnen']);
$assert(isset($window['q_drawings'],$window['q_spec'],$window['q_workdesc'],$window['q_photos'],$window['q_otherdocs'],$window['q_window_schedule'],$window['q_measurements']),'technical documents and measurements');
$assert(!isset($window['q_mjop_depth']),'MJOP in window questionnaire');
$combined=Deal::fields(['kozijnen','mjop']);
$assert(count($combined)===count($mjop+$window),'service union without duplication');
$assert(Deal::surveyRequired(['kozijnen'],['q_drawings'=>'no','q_survey'=>'no']),'missing drawings require survey');
$assert(Deal::surveyRequired(['glas'],['q_measurements'=>'no']),'missing measurements require survey');
$assert(!Deal::surveyRequired(['mjop'],['q_drawings'=>'no','q_survey'=>'no']),'no blanket technical survey in MJOP');
$assert(Deal::surveyRequired(['mjop'],['q_survey'=>'yes']),'explicit MJOP survey');
$assert(isset(Deal::actions(['kozijnen'],['q_drawings'=>'yes'])['q_drawings']),'yes requires document reference');
$assert(!isset(Deal::actions(['kozijnen'],['q_drawings'=>'yes','q_drawings_ref'=>'document:1'])['q_drawings']),'reference recorded');
$reject(static fn()=>Deal::validate(['kozijnen'],[],['q_mjop_depth'=>'detailed']),'irrelevant field accepted');
$reject(static fn()=>Deal::validate(['mjop'],[],['q_credit'=>'yes']),'private field accepted');
$reject(static fn()=>Deal::validate(['kozijnen'],[],['q_drawings'=>'maybe']),'invalid choice accepted');
Deal::validate(['mjop'],[],['q_mjop_sustainability'=>'yes','q_energy_docs'=>'yes']);
Deal::validate(['mjop'],['q_mjop_sustainability'=>'yes'],['q_mjop_sustainability'=>'no','q_energy_docs'=>'yes']);
$customer=Deal::customerQuestions(['mjop'],['qual_credit_ref'=>'INTERNAL_ONLY','q_mjop_goal'=>'INTERNAL_ONLY','q_mjop_existing'=>'yes','q_mjop_existing_ref'=>'PRIVATE_DOCUMENT']);
$encoded=json_encode($customer,JSON_THROW_ON_ERROR);
$assert(!str_contains($encoded,'INTERNAL_ONLY')&&!str_contains($encoded,'PRIVATE_DOCUMENT')&&!str_contains($encoded,'credit'),'private text or reference exported');
$assert(!isset($customer['q_mjop_existing'],$customer['q_mjop_goal']),'answered questions asked again');
$customer=Deal::customerQuestions(['mjop'],['q_mjop_existing'=>'yes']);
$assert($customer['q_mjop_existing']['file_requested']===true,'customer requested missing document');
$html=Deal::render(['kozijnen'],['q_drawings'=>'yes','q_drawings_ref'=>'<script>bad</script>'],true);
$assert(str_contains($html,'&lt;script&gt;bad')&&!str_contains($html,'<script>'),'document reference escaping');
$assert(!str_contains(Deal::render(['kozijnen'],[],false),'name="intake['),'read-only Deal controls');
foreach (['public/crm-new-requests.php','public/office-crm-opportunity-create.php','src/Crm/OfficeCrmLeadConversion.php'] as $file) {
    $assert(str_contains(file_get_contents(dirname(__DIR__).'/'.$file),'OfficeLeadQualification::seedDealCategories'),'missing service transfer in '.$file);
}
echo "LEAD_DEAL_QUESTIONNAIRE_PASS\n";
