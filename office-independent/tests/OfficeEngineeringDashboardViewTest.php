<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringDashboardView.php';
use Brebo\Office\Engineering\OfficeEngineeringDashboardView;
$html=OfficeEngineeringDashboardView::render([
 ['id'=>11,'project_id'=>7,'building_id'=>2,'revision'=>1,
  'status'=>'<script>alert(1)</script>','updated_at'=>'2026-12-08'],
]);
if (!str_contains($html,'RFI-register') || !str_contains($html,'RFI-0011')
 || str_contains($html,'<script>')
 || !str_contains($html,'&lt;script&gt;')) {
 throw new RuntimeException('Dashboard escaping regression');
}
$detailsHtml=OfficeEngineeringDashboardView::render([['id'=>11,'project_id'=>7,'building_id'=>2,'created_by'=>'42','status'=>'draft']], [11=>[['discipline'=>'bouwkundig','question'=>'<script>test</script>','source_ref'=>'test:1','building_part_ref'=>null,'status'=>'open']]]);
if (!str_contains($detailsHtml,'<details>') || !str_contains($detailsHtml,'&lt;script&gt;test&lt;/script&gt;') || str_contains($detailsHtml,'<script>') || !str_contains($detailsHtml,'Niet opgegeven')) {
 throw new RuntimeException('Engineering memo detail rendering regression');
}
$historyHtml=OfficeEngineeringDashboardView::render([['id'=>11]], [], [11=>[['event_type'=>'<script>audit</script>','actor_operator_id'=>'202','source_ref'=>'test:2','created_at'=>'2026-12-08']]]);
if (!str_contains($historyHtml,'Wijzigingshistorie bekijken') || !str_contains($historyHtml,'&lt;script&gt;audit&lt;/script&gt;') || str_contains($historyHtml,'<script>')) {
 throw new RuntimeException('Engineering audit history escaping regression');
}
$reviewContext=['operator_id'=>'42','project_id'=>7,'enabled'=>true,'csrf'=>str_repeat('a',64),'action'=>'/office-test/projecten/detail?id=7'];
$reviewHtml=OfficeEngineeringDashboardView::render([['id'=>11,'project_id'=>7,'building_id'=>2,'created_by'=>'42','status'=>'draft']], [], [], $reviewContext);
if (!str_contains($reviewHtml,'name="engineering_action" value="submit_review"')
    || !str_contains($reviewHtml,'name="engineering_memo_id" value="11"')
    || !str_contains($reviewHtml,'name="engineering_building_id" value="2"')) {
 throw new RuntimeException('Engineering review form regression');
}
$readOnlyHtml=OfficeEngineeringDashboardView::render([['id'=>11,'building_id'=>2,'status'=>'draft']]);
if (str_contains($readOnlyHtml,'submit_review')) throw new RuntimeException('Read-only review form leak');
$sentHtml=OfficeEngineeringDashboardView::render([['id'=>11,'project_id'=>7,'building_id'=>2,'status'=>'sent']], [], [], $reviewContext);
if (str_contains($sentHtml,'submit_review')) throw new RuntimeException('Sent memo review form leak');
if (!str_contains(OfficeEngineeringDashboardView::render([]),'Geen RFI')) {
 throw new RuntimeException('Empty dashboard regression');
}
echo "Engineering dashboard rendering PASS\n";

$foreign=OfficeEngineeringDashboardView::render([['id'=>12,'project_id'=>8,'building_id'=>2,'status'=>'draft']], [], [], $reviewContext);
if (str_contains($foreign,'submit_review')) throw new RuntimeException('Cross-project RFI review action leak');

foreach (['draft'=>'Concept','review'=>'Interne controle','authorized'=>'Goedgekeurd voor verzending','sent'=>'Verzonden','answered'=>'Beantwoord','closed'=>'Afgesloten'] as $state=>$label) {
    $rendered=OfficeEngineeringDashboardView::render([['id'=>13,'project_id'=>7,'building_id'=>2,'status'=>$state]]);
    if (!str_contains($rendered, '<td>'.$label.'</td>')) throw new RuntimeException('RFI status label regression: '.$state);
}

$otherAuthor=OfficeEngineeringDashboardView::render([['id'=>14,'project_id'=>7,'building_id'=>2,'created_by'=>'99','status'=>'draft']], [], [], $reviewContext);
if (str_contains($otherAuthor,'submit_review')) throw new RuntimeException('Other author can submit RFI for review');
$missingAuthor=OfficeEngineeringDashboardView::render([['id'=>15,'project_id'=>7,'building_id'=>2,'status'=>'draft']], [], [], $reviewContext);
if (str_contains($missingAuthor,'submit_review')) throw new RuntimeException('Missing RFI author must fail closed');

$overview=OfficeEngineeringDashboardView::render(
    [['id'=>21,'project_id'=>7,'building_id'=>2,'status'=>'review'],
     ['id'=>22,'project_id'=>7,'building_id'=>2,'status'=>'sent']],
    [22=>[['discipline'=>'glas','question'=>'Detail?','source_ref'=>'plan:A','status'=>'answered_pending_review']]],
    [22=>[['event_type'=>'delivery_recorded','actor_operator_id'=>'12','source_ref'=>'plan:A','created_at'=>'2026-12-09']]]
);
foreach (['2 totaal','1 in controle','1 verzonden','Antwoord ter beoordeling','Verzendbewijs geregistreerd'] as $label) {
    if (!str_contains($overview,$label)) throw new RuntimeException('RFI overview or audit label missing: '.$label);
}

$approvedRfi = [['id'=>30,'project_id'=>7,'building_id'=>2,'status'=>'answered']];
$approvedQuestion = [30=>[['discipline'=>'glas','question'=>'Detail','source_ref'=>'plan:A','status'=>'answer_approved']]];
$closeReady=OfficeEngineeringDashboardView::render($approvedRfi,$approvedQuestion,[],$reviewContext);
if (!str_contains($closeReady,'name="engineering_action" value="close_rfi"')) throw new RuntimeException('Approved RFI closure button missing');
$pendingQuestion=[30=>[['discipline'=>'glas','question'=>'Detail','source_ref'=>'plan:A','status'=>'answered_pending_review']]];
if (str_contains(OfficeEngineeringDashboardView::render($approvedRfi,$pendingQuestion,[],$reviewContext),'close_rfi')) throw new RuntimeException('Pending answer can close RFI');
if (str_contains(OfficeEngineeringDashboardView::render($approvedRfi,[],[],$reviewContext),'close_rfi')) throw new RuntimeException('Empty RFI can close');
if (str_contains(OfficeEngineeringDashboardView::render($approvedRfi,$approvedQuestion),'close_rfi')) throw new RuntimeException('Read-only RFI can close');

$reviewRfi = [['id'=>44,'project_id'=>7,'building_id'=>2,'status'=>'review','created_by'=>'other-operator']];
$authorizeHtml = OfficeEngineeringDashboardView::render($reviewRfi,[],[],$reviewContext);
if (!str_contains($authorizeHtml,'value="authorize_rfi"') || !str_contains($authorizeHtml,'name="engineering_recipient"')) throw new RuntimeException('Reviewer authorization form missing');
$reviewRfi[0]['created_by'] = (string)$reviewContext['operator_id'];
if (str_contains(OfficeEngineeringDashboardView::render($reviewRfi,[],[],$reviewContext),'authorize_rfi')) throw new RuntimeException('Author may authorize own RFI');
if (str_contains(OfficeEngineeringDashboardView::render($reviewRfi),'authorize_rfi')) throw new RuntimeException('Read-only RFI may authorize');
