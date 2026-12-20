<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Crm/OfficeCrmFunnel.php';
require_once dirname(__DIR__).'/src/Crm/OfficeCrmFunnelViews.php';
require_once dirname(__DIR__).'/src/Crm/OfficeCrmOpportunityProgress.php';
use Brebo\Office\Crm\OfficeCrmFunnel;
use Brebo\Office\Crm\OfficeCrmFunnelViews;
$assert = static function(bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); };
$assert(OfficeCrmFunnel::canTransition('lead','prospect'), 'lead qualification');
$assert(!OfficeCrmFunnel::canTransition('lead','won'), 'cannot skip qualification');
$assert(!OfficeCrmFunnel::canTransition('won','lead'), 'closed cannot reopen as lead');
$items = [['name'=>'<script>alert(1)</script>','stage'=>'prospect','next_action'=>'Opname plannen','due_date'=>'2026-11-12']];
foreach (['kanban','list','calendar'] as $view) {
    $html=OfficeCrmFunnelViews::render($items,$view);
    $assert(str_contains($html,'&lt;script&gt;'), 'escaping '.$view);
    $assert(!str_contains($html,'<script>'), 'raw injection '.$view);
    $assert(str_contains($html,'Opname plannen'), 'optional opname '.$view);
    $assert(str_contains($html,'?view=kanban') && str_contains($html,'?view=list') && str_contains($html,'?view=calendar'), 'view switch '.$view);
}
$assert(OfficeCrmFunnel::normalizeView('invalid')==='kanban','invalid view fallback');

$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'prospect']);
$assert($progress['stage']==='prospect' && $progress['status']==='Intake · calculatie nog niet gestart','Deal without calculation remains Intake');
$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'prospect','calc_draft_id'=>8,'calc_revision'=>2,'calc_version_status'=>'draft']);
$assert($progress['stage']==='opportunity' && str_contains($progress['status'],'Calculatieconcept'),'First calculation automatically moves Deal to Calculatie');
$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'opportunity','calc_draft_id'=>8,'calc_revision'=>2,'calc_version_status'=>'draft','quotation_id'=>14,'quotation_status'=>'draft','quotation_calculation_version'=>2,'quotation_version'=>1]);
$assert($progress['stage']==='proposal' && str_contains($progress['status'],'Offerteconcept') && $progress['quotation_version']===1,'Current quotation automatically moves Deal to Offerte and retains its exact version');
$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'proposal','calc_draft_id'=>8,'calc_revision'=>3,'quotation_id'=>14,'quotation_status'=>'draft','quotation_calculation_version'=>2]);
$assert($progress['stage']==='proposal' && str_contains($progress['status'],'calculatie gewijzigd'),'Calculation changes after quotation keep Deal in Offerte with a stale-quote substatus');
$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'proposal','calc_draft_id'=>8,'calc_revision'=>2,'quotation_id'=>14,'quotation_status'=>'sent','quotation_calculation_version'=>2]);
$assert($progress['stage']==='negotiation' && str_contains($progress['status'],'verzonden'),'Sent quotation moves Deal to negotiation');
$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'onhold','calc_draft_id'=>8,'onhold_resume_stage'=>'negotiation']);
$assert($progress['stage']==='onhold' && !$progress['automatic'] && $progress['resume_stage']==='negotiation','On hold preserves its recorded resume phase');
$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'negotiation','calc_draft_id'=>8,'calc_revision'=>3,'quotation_id'=>14,'quotation_status'=>'draft','quotation_calculation_version'=>2,'quotation_ever_sent'=>true]);
$assert($progress['stage']==='negotiation' && str_contains($progress['status'],'herziening'),'Changes after sending keep Deal in Onderhandeling');
$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'onhold','onhold_resume_stage'=>'negotiation','calc_draft_id'=>8,'calc_revision'=>3,'quotation_id'=>14,'quotation_status'=>'draft','quotation_calculation_version'=>2,'quotation_ever_sent'=>true]);
$assert($progress['stage']==='onhold' && $progress['resume_stage']==='negotiation' && str_contains($progress['status'],'hervatten in Onderhandeling'),'On hold is an exception and resumes at the prior negotiation phase');

$progress=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::resolve(['stage'=>'onhold','calc_draft_id'=>8]);
$assert($progress['stage']==='onhold' && $progress['resume_stage']===null && str_contains($progress['status'],'beheercontrole'),'On hold without history cannot guess a resume phase');
echo "CRM_FUNNEL_VIEWS_OK\n";
