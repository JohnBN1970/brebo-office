<?php
declare(strict_types=1);
// Include after the authenticated canonical draft read, before POST dispatch.
if (!isset($db,$rights,$actor,$draft) || !$db instanceof PDO) return;
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcAiAssistant.php';
$calcAi=null;$calcAiWarning='';$calcAiElements=[];$calcAiKnowledge=[];$calcAiKnowledgeError='';
$calcAiProject=filter_var($_GET['ai_project']??$_POST['ai_knowledge_project']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:null;
$calcAiDomain=is_string($_GET['ai_domain']??$_POST['ai_knowledge_domain']??null)?(string)($_GET['ai_domain']??$_POST['ai_knowledge_domain']):'calculation';
if (\Brebo\Office\Calculation\OfficeCalcAiAssistant::available()) {
    $calcAi=new \Brebo\Office\Calculation\OfficeCalcAiAssistant($db,$rights);
    if (getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')==='enabled') {
        try {
            $q=$db->prepare('SELECT e.id,e.revision,e.description,e.quantity,e.unit FROM office_building_elements e
                JOIN office_crm_deal_buildings b ON b.building_id=e.building_id JOIN office_calc_crm_drafts d ON d.opportunity_id=b.opportunity_id
                LEFT JOIN office_housing_types h ON h.id=e.housing_type_id AND h.building_id=e.building_id
                WHERE d.id=? AND (e.housing_type_id IS NULL OR h.id IS NOT NULL) ORDER BY e.description,e.id LIMIT 1000');
            $q->execute([$draft]);$calcAiElements=$q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) { $calcAiWarning='Bouwdeelkeuze is tijdelijk niet beschikbaar. Een voorstel voor bestaande regels blijft mogelijk.'; }
    }
    if ($calcAiProject!==null) {
        try { $calcAiKnowledge=$calcAi->knowledgeOptions($actor,$draft,$calcAiProject,$calcAiDomain); }
        catch (DomainException $error) { $calcAiKnowledgeError=$error->getMessage(); }
        catch (Throwable) { $calcAiKnowledgeError='De kennisbronnen zijn tijdelijk niet beschikbaar.'; }
    }
}
