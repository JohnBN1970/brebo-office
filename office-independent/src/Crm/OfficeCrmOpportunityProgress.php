<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;

/** Derives the visible Deal phase from its latest real calculation and quotation artifacts. */
final class OfficeCrmOpportunityProgress
{
    public static function enrich(PDO $db,array $items,int $actorId=0): array
    {
        $ids=[];
        foreach($items as $item){$id=filter_var($item['id']??null,FILTER_VALIDATE_INT);if($id!==false&&$id>0)$ids[]=(int)$id;}
        $ids=array_values(array_unique($ids));
        if(!$ids)return $items;
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $latestDraft="(SELECT d2.id FROM office_calc_crm_drafts d2 WHERE d2.opportunity_id=o.id AND d2.project_id IS NULL ORDER BY d2.id DESC LIMIT 1)";
        $resumeSelect=getenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED')==='enabled'
            ? "(SELECT e.old_stage FROM office_crm_opportunity_stage_events e WHERE e.opportunity_id=o.id AND e.new_stage='onhold' ORDER BY e.id DESC LIMIT 1) AS onhold_resume_stage,"
            : "NULL AS onhold_resume_stage,";
        if (getenv('OFFICE_CRM_DEAL_MUTATION_HISTORY_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_BASE_PATH')==='/office-test') {
            $resumeSelect.="(SELECT m.new_value FROM office_crm_deal_mutation_history m WHERE m.opportunity_id=o.id AND m.field_code='manual_phase' ORDER BY m.data_version DESC LIMIT 1) AS chosen_phase,";
        }
        $sql="SELECT o.id,o.stage AS stored_stage,o.status AS deal_status,$resumeSelect
          $latestDraft AS calc_draft_id,
          (SELECT MAX(cv.version_no) FROM office_calc_crm_drafts d JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN calculation_versions cv ON cv.calculation_id=c.id AND cv.status<>'external_history' WHERE d.id=$latestDraft) AS calc_revision,
          (SELECT cv.status FROM office_calc_crm_drafts d JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN calculation_versions cv ON cv.calculation_id=c.id AND cv.status<>'external_history' WHERE d.id=$latestDraft ORDER BY cv.version_no DESC,cv.id DESC LIMIT 1) AS calc_version_status,
          (SELECT q.id FROM office_calc_crm_drafts d JOIN office_quotation_budget_bindings b ON b.draft_id=d.id JOIN office_quotations q ON q.id=b.quotation_id AND q.version=b.quotation_version WHERE d.id=$latestDraft ORDER BY (b.calculation_version=(SELECT MAX(cv2.version_no) FROM office_calc_crm_drafts d3 JOIN calculations c3 ON c3.office_calculation_id=d3.calculation_id JOIN calculation_versions cv2 ON cv2.calculation_id=c3.id AND cv2.status<>'external_history' WHERE d3.id=$latestDraft)) DESC,q.id DESC LIMIT 1) AS quotation_id,
          (SELECT q.status FROM office_calc_crm_drafts d JOIN office_quotation_budget_bindings b ON b.draft_id=d.id JOIN office_quotations q ON q.id=b.quotation_id AND q.version=b.quotation_version WHERE d.id=$latestDraft ORDER BY (b.calculation_version=(SELECT MAX(cv2.version_no) FROM office_calc_crm_drafts d3 JOIN calculations c3 ON c3.office_calculation_id=d3.calculation_id JOIN calculation_versions cv2 ON cv2.calculation_id=c3.id AND cv2.status<>'external_history' WHERE d3.id=$latestDraft)) DESC,q.id DESC LIMIT 1) AS quotation_status,
          (SELECT b.calculation_version FROM office_calc_crm_drafts d JOIN office_quotation_budget_bindings b ON b.draft_id=d.id JOIN office_quotations q ON q.id=b.quotation_id AND q.version=b.quotation_version WHERE d.id=$latestDraft ORDER BY (b.calculation_version=(SELECT MAX(cv2.version_no) FROM office_calc_crm_drafts d3 JOIN calculations c3 ON c3.office_calculation_id=d3.calculation_id JOIN calculation_versions cv2 ON cv2.calculation_id=c3.id AND cv2.status<>'external_history' WHERE d3.id=$latestDraft)) DESC,q.id DESC LIMIT 1) AS quotation_calculation_version,
          (SELECT q.version FROM office_calc_crm_drafts d JOIN office_quotation_budget_bindings b ON b.draft_id=d.id JOIN office_quotations q ON q.id=b.quotation_id AND q.version=b.quotation_version WHERE d.id=$latestDraft ORDER BY (b.calculation_version=(SELECT MAX(cv2.version_no) FROM office_calc_crm_drafts d3 JOIN calculations c3 ON c3.office_calculation_id=d3.calculation_id JOIN calculation_versions cv2 ON cv2.calculation_id=c3.id AND cv2.status<>'external_history' WHERE d3.id=$latestDraft)) DESC,q.id DESC LIMIT 1) AS quotation_version,
          EXISTS(SELECT 1 FROM office_calc_crm_drafts ds JOIN office_quotations qs ON qs.opportunity_id=ds.opportunity_id JOIN office_issued_quotation_deliveries sent ON sent.quotation_id=qs.id WHERE ds.opportunity_id=o.id) AS quotation_ever_sent
          FROM office_crm_opportunities o WHERE o.id IN ($marks)";
        $q=$db->prepare($sql);$q->execute($ids);$map=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $result=self::resolve($row);
            if(isset($row['chosen_phase']) && $row['chosen_phase']===json_encode($row['stored_stage'])
                && $result['stage']!==$row['stored_stage']){
                $result['stage']=$row['stored_stage'];
                $result['status']='Handmatige fase · '.$result['status'];
                $result['automatic']=false;
            }
            $map[(int)$row['id']]=$result;
        }
        foreach($items as &$item){
            $id=(int)($item['id']??0);
            if(isset($map[$id])){
                $item['stored_stage']=$item['stage']??'prospect';
                $item['stage']=$map[$id]['stage'];
                $item['workflow_status']=$map[$id]['status'];
                $item['workflow_auto_stage']=$map[$id]['automatic'];
                $item['workflow_calc_draft_id']=$map[$id]['calc_draft_id'];
                $item['workflow_quotation_id']=$map[$id]['quotation_id'];
                $item['workflow_calc_revision']=$map[$id]['calc_revision'];
                $item['workflow_resume_stage']=$map[$id]['resume_stage']??null;
                if ($actorId>0 && !empty($map[$id]['quotation_id']) && !empty($map[$id]['quotation_version'])) {
                    require_once __DIR__.'/../Quotation/OfficeCalculationQuotationDraft.php';
                    $current=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::sourceIsCurrentForProgress(
                        $db,$id,(int)$map[$id]['quotation_id'],(int)$map[$id]['quotation_version'],$actorId);
                    if ($current===false) {
                        $item['workflow_status']=$map[$id]['stage']==='negotiation'
                            ? 'Onderhandeling · calculatie/offerte gewijzigd; herziening vereist'
                            : 'Offertefase · calculatie/offerte gewijzigd; herziening nodig';
                    }
                }
            }
        }
        unset($item);
        return $items;
    }

    public static function resolve(array $row): array
    {
        $stored=(string)($row['stored_stage']??$row['stage']??'prospect');
        if(in_array($stored,['won','lost'],true)){
            return ['stage'=>$stored,'status'=>match($stored){'won'=>'Gegund — projectoverdracht','lost'=>'Verloren — afgesloten'},'automatic'=>false,'calc_draft_id'=>null,'quotation_id'=>null,'calc_revision'=>null,'quotation_version'=>null,'resume_stage'=>null];
        }
        $isOnHold=$stored==='onhold';
        $resumeStage=(string)($row['onhold_resume_stage']??'');
        $finish=static function(array $result) use ($isOnHold,$resumeStage): array {
            if(!$isOnHold) return $result;
            $result['resume_stage']=in_array($resumeStage,['prospect','opportunity','proposal','negotiation'],true)?$resumeStage:null;
            $result['stage']='onhold';
            $result['status']=$result['resume_stage']!==null
                ? 'On hold · hervatten in '.OfficeCrmFunnel::label($result['resume_stage'])
                : 'On hold · hervatfase ontbreekt; beheercontrole vereist';
            $result['automatic']=false;
            return $result;
        };
        $rank=['prospect'=>0,'opportunity'=>1,'proposal'=>2,'negotiation'=>3];
        $storedRank=$rank[$stored]??0;
        $draft=$row['calc_draft_id']??null;
        $revision=isset($row['calc_revision'])?(int)$row['calc_revision']:null;
        $quotation=$row['quotation_id']??null;
        $quoteRevision=isset($row['quotation_calculation_version'])?(int)$row['quotation_calculation_version']:null;
        $quoteStatus=(string)($row['quotation_status']??'draft');
        $everSent=!empty($row['quotation_ever_sent']) || $quoteStatus==='sent' || $stored==='negotiation';
        $quoteCurrent=$quotation!==null && $revision!==null && $quoteRevision===$revision;
        $artifactRank=$quotation!==null?2:($draft!==null?1:0);
        if($everSent)$artifactRank=3;
        $effectiveRank=max($storedRank,$artifactRank);
        $stage=array_search($effectiveRank,$rank,true);
        if(!is_string($stage))$stage='prospect';

        if($everSent){
            if($quotation===null){
                $label='Onderhandeling · eerder verzonden offerte; actuele versie controleren';
            } elseif(!$quoteCurrent){
                $label='Onderhandeling · calculatie/offerte gewijzigd; herziening vereist';
            } elseif($quoteStatus==='sent'){
                $label='Offerte verzonden · onderhandeling';
            } else {
                $label='Onderhandeling · herziening '.$quoteStatus.' · versie '.(int)($row['quotation_version']??1);
            }
            return $finish(['stage'=>'negotiation','status'=>$label,'automatic'=>true,
                'calc_draft_id'=>$draft,'quotation_id'=>$quotation,'calc_revision'=>$revision,'quotation_version'=>isset($row['quotation_version'])?(int)$row['quotation_version']:null]);
        }
        if($effectiveRank>=2){
            if(!$quoteCurrent){
                $label='Offertefase · calculatie gewijzigd; offerte herzien';
            } else {
                $label=match($quoteStatus){
                    'draft'=>'Offerteconcept · versie '.(int)($row['quotation_version']??1),
                    'review'=>'Offerte ter goedkeuring',
                    'approved'=>'Offerte goedgekeurd · klaar voor uitgifte',
                    'accepted'=>'Offerte geaccepteerd · projectoverdracht vereist',
                    'rejected'=>'Offerte afgewezen · herziening nodig',
                    'withdrawn'=>'Offerte ingetrokken',
                    default=>'Offerte · status '.$quoteStatus
                };
            }
            return $finish(['stage'=>'proposal','status'=>$label,'automatic'=>true,
                'calc_draft_id'=>$draft,'quotation_id'=>$quotation,'calc_revision'=>$revision,'quotation_version'=>isset($row['quotation_version'])?(int)$row['quotation_version']:null]);
        }
        if($draft!==null){
            if($revision===null)$label='Calculatie aangemaakt · nog geen revisie';
            else{$s=(string)($row['calc_version_status']??$row['calc_status']??'draft');$label=match($s){
                'draft'=>'Calculatieconcept · revisie '.sprintf('%02d',$revision),
                'in_progress'=>'Calculatie in bewerking · revisie '.sprintf('%02d',$revision),
                'external_confirmed'=>'Bron gecontroleerd · revisie '.sprintf('%02d',$revision),
                'accepted','approved'=>'Calculatie vastgesteld · revisie '.sprintf('%02d',$revision),
                'locked'=>'Calculatie vergrendeld · revisie '.sprintf('%02d',$revision),
                default=>'Calculatie · revisie '.sprintf('%02d',$revision)
            };}
            return $finish(['stage'=>'opportunity','status'=>$label,'automatic'=>true,'calc_draft_id'=>$draft,'quotation_id'=>$quotation,'calc_revision'=>$revision,'quotation_version'=>isset($row['quotation_version'])?(int)$row['quotation_version']:null]);
        }
        return $finish(['stage'=>'prospect','status'=>'Intake · calculatie nog niet gestart','automatic'=>true,'calc_draft_id'=>null,'quotation_id'=>null,'calc_revision'=>null,'quotation_version'=>null]);
    }}
