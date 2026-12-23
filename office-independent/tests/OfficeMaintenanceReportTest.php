<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePlan.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceView.php';
use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenancePlan;
use Brebo\Office\Maintenance\OfficeMaintenanceReport;
use Brebo\Office\Maintenance\OfficeMaintenanceView;
use Brebo\Office\Maintenance\OfficeMaintenanceYearMatrix;
use Brebo\Office\Documents\OfficePdfWriter;

$count=0;
$check=static function(bool $condition,string $message)use(&$count):void{$count++;if(!$condition)throw new RuntimeException($message);};
$d=OfficeMaintenanceInput::defaults(2027);
$d['settings']=array_replace($d['settings'],['title'=>'FICTIEF VOORBEELDRAPPORT - Onderhoudsplan Rivierstaete','horizon'=>15,'price_year'=>2026,'indexation_bps'=>250,'interest_bps'=>150,'discount_bps'=>200,'opening_balance_cents'=>5000000,'annual_contribution_cents'=>1250000,'unit_count'=>24,'area_m2'=>2800]);
$d['elements']=[['id'=>'gevel','code'=>'31.01','name'=>'Kozijnen en beglazing','zone'=>'Oostgevel','discipline'=>'Bouwkundig','quantity'=>120,'unit'=>'m2','condition_score'=>4,'condition_verified'=>true,'inspection_coverage'=>'inspected','inspection_date'=>'2026-12-09','inspector'=>'Fictieve inspecteur','norm_reference'=>'Handmatige toets NEN 2767-1+C1:2019','replacement_cost_cents'=>20000000],['id'=>'dak','code'=>'47.01','name'=>'Dakbedekking','zone'=>'Dak','discipline'=>'Bouwkundig','quantity'=>500,'unit'=>'m2','condition_score'=>null,'condition_verified'=>false,'inspection_coverage'=>'not_inspected']];
$d['defects']=[['id'=>'gebrek1','element_id'=>'gevel','code'=>'BEV-001','description'=>'Lokale aantasting van de verflaag','severity'=>'serieus','intensity'=>'gevorderd','extent_percent'=>15,'extent_class'=>3,'risk'=>'medium','latest_year'=>2029,'observed_quantity'=>18,'reference_quantity'=>120,'notes'=>'Beoordeeld aan de buitenzijde; hoeveelheid is gerelateerd aan hetzelfde bouwdeel.']];
$d['allocation_keys']=[['id'=>'algemeen','name'=>'Algemene breukdelen','members'=>[['id'=>'a','name'=>'Woningen A','weight'=>60],['id'=>'b','name'=>'Woningen B','weight'=>40]]]];
$d['measures']=[['id'=>'m1','element_id'=>'gevel','defect_id'=>'gebrek1','description'=>'Herstel en schilderwerk kozijnen','kind'=>'herstel','quantity'=>120,'unit'=>'m2','unit_cost_cents'=>9000,'vat_bps'=>2100,'first_year'=>2028,'cycle_years'=>6,'latest_year'=>2029,'allocation_key_id'=>'algemeen','source'=>'Fictieve prijsraming'],['id'=>'m2','element_id'=>'dak','description'=>'Vervangen dakbedekking','kind'=>'vervanging','quantity'=>500,'unit'=>'m2','unit_cost_cents'=>13500,'vat_bps'=>2100,'first_year'=>2034,'cycle_years'=>0,'allocation_key_id'=>'algemeen','source'=>'Fictieve prijsraming']];
$d=OfficeMaintenanceInput::validate($d);
$snapshot=['building'=>['id'=>10,'building_name'=>'Residentie Rivierstaete','street_address'=>'Voorbeeldkade 12','postal_code'=>'1234 AB','city'=>'Voorbeeldstad'],'dossier'=>$d,'revision'=>7,'scenario_id'=>'basis','scope'=>[],'plan'=>OfficeMaintenancePlan::build($d),'comparison'=>OfficeMaintenancePlan::compare($d),'generated_at'=>'2026-12-09 23:00','generated_by'=>'Fictieve inspecteur','report_id'=>'MJOP-TEST-0001','status'=>'vastgesteld'];
$narrative=OfficeMaintenanceReport::narrative($snapshot);
$check($narrative['version']===1&&str_contains($narrative['technical'],'2 geregistreerde bouwdelen')&&str_contains($narrative['technical'],'1 ontbreekt een bevestigde score'),'Narrative identifies confirmed and unconfirmed condition.');
$check(str_contains($narrative['financial'],OfficeMaintenanceReport::money($snapshot['plan']['summary']['total_cents'])),'Narrative uses calculated amount.');
$withText=$snapshot;$withText['narrative']=$narrative;
$chapters=array_fill_keys(array_keys(OfficeMaintenanceReport::TEXT_CHAPTERS),'');$chapters['technical']='CI toelichting <veilig>';
$edited=OfficeMaintenanceReport::withText($withText,['context'=>OfficeMaintenanceReport::textContext($withText),'chapters'=>$chapters,'reviewed'=>true]);
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceReportTextAi.php';
$envNames=['OFFICE_BASE_PATH','OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_MAINTENANCE_TEXT_ENABLED'];$oldEnv=[];foreach($envNames as $name)$oldEnv[$name]=getenv($name);
putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_AI_PROPOSALS_ENABLED=enabled');putenv('OFFICE_TEST_AI_MAINTENANCE_TEXT_ENABLED=enabled');
$called=0;
$provider=static function(array $input)use(&$called,$check):array{$called++;$check($input['text']==='CI toelichting <veilig>'&&count($input)===8,'Only selected chapter and signed identity sent.');return ['text'=>'Fictieve redactie','humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>array_intersect_key($input,array_flip(['buildingId','revision','chapter','contextSha256','textSha256']))];};
try{
    try{\Brebo\Office\Maintenance\OfficeMaintenanceReportTextAi::suggest(7,$withText,'technical',$chapters['technical'],false,$provider);throw new RuntimeException('Consent bypassed');}catch(DomainException $e){}
    $proposal=\Brebo\Office\Maintenance\OfficeMaintenanceReportTextAi::suggest(7,$withText,'technical',$chapters['technical'],true,$provider);
    $check($called===1&&$proposal['text']==='Fictieve redactie'&&$edited['editorial']['chapters']===$chapters,'AI suggestion does not replace reviewed text.');
}finally{foreach($oldEnv as $name=>$value)putenv($value===false?$name:$name.'='.$value);}

$check($edited['narrative']===$narrative&&$edited['plan']===$withText['plan'],'Editorial never changes factual narrative or plan.');
$check(str_contains(OfficeMaintenanceReport::html($edited),'CI toelichting &lt;veilig&gt;')&&str_contains(OfficeMaintenanceReport::pdf($edited),'CI toelichting'),'Editorial included safely in HTML/PDF.');

$check(str_contains(OfficeMaintenanceReport::html($withText),'Conclusie en vervolgadvies')&&str_contains(OfficeMaintenanceReport::pdf($withText),'Conclusie en vervolgadvies'),'Same frozen narrative included in HTML and PDF.');
$check(!str_contains(OfficeMaintenanceReport::html($snapshot),'Conclusie en vervolgadvies'),'Historical snapshots do not acquire new text.');
$scopedText=$snapshot;$scopedText['scope']=['zone'=>'Oostgevel'];$scopedText['plan']=OfficeMaintenancePlan::build($d,'basis',$scopedText['scope']);$scopedText['narrative']=OfficeMaintenanceReport::narrative($scopedText);
$check(!str_contains(implode(' ',$scopedText['narrative']),'Dakbedekking')&&str_contains($scopedText['narrative']['financial'],'geen afzonderlijke reservefondsbehoefte'),'Scoped narrative omits other elements and whole-building reserve.');
$emptyText=$snapshot;$emptyText['dossier']=OfficeMaintenanceInput::defaults(2027);$emptyText['plan']=OfficeMaintenancePlan::build($emptyText['dossier']);$empty=OfficeMaintenanceReport::narrative($emptyText);
$check(str_contains($empty['technical'],'geen uitspraak')&&str_contains($empty['defects'],'geen bewijs'),'Empty dossier never presented as good condition.');
$attackText=$withText;$attackText['narrative']['intro']='<script>CI</script>';
$check(!str_contains(OfficeMaintenanceReport::html($attackText),'<script>CI</script>')&&str_contains(OfficeMaintenanceReport::html($attackText),'&lt;script&gt;CI&lt;/script&gt;'),'Stored narrative is escaped.');
$html=OfficeMaintenanceReport::html($snapshot);
$check(str_contains($html,'Onderhoudsplan Rivierstaete'),'Plan title appears on report.');
$check(substr_count($html,'<svg')===3 && str_contains($html,'<polyline'),'Real cost, condition and fund graphs.');
$check(str_contains($html,'Contante waarde')&&str_contains($html,'NEN 2767-1+C1:2019'),'Norm and financial assumptions visible.');
$check(!str_contains($html,'style='),'All report static styles centralised.');
$check(str_contains($html,'op ieder jaarultimo'),'Financial timing is not presented as continuous liquidity.');
$pdf=OfficeMaintenanceReport::pdf($snapshot);
$check(str_starts_with($pdf,'%PDF-1.4'),'Valid PDF header.');
$check(str_contains($pdf,'FICTIEF VOORBEELDRAPPORT')&&str_contains($pdf,'Rivierstaete'),'PDF preserves selected plan title.');
$check(substr_count($pdf,' re f Q')>20,'PDF draws actual chart bars/cards.');
$check(str_contains($pdf,'xref')&&str_ends_with($pdf,"%%EOF\n"),'PDF cross-reference and trailer present.');
preg_match('~/Type /Pages /Kids \[.*?\] /Count ([0-9]+)~s',$pdf,$match);
$check((int)($match[1]??0)>=9,'Cover and report chapters paginate.');

$attack=$snapshot;$attack['building']['building_name']='"</h1><script>alert(1)</script>';$attack['dossier']['settings']['title']='<img src=x onerror=alert(1)>';$attack['dossier']['defects'][0]['description']='</h3><script>bad()</script>';
$safe=OfficeMaintenanceReport::html($attack);
$check(!str_contains($safe,'<script>')&&!str_contains($safe,'<img src=x'),'Untrusted building, plan and defect strings escaped.');
$check(str_contains($safe,'&lt;script&gt;'),'Escaped content remains visible.');

$partial=$snapshot;$partial['scope']=['zone'=>'Oostgevel'];$partial['plan']=OfficeMaintenancePlan::build($d,'basis',$partial['scope']);$partial['comparison']=OfficeMaintenancePlan::compare($d,$partial['scope']);
$partialHtml=OfficeMaintenanceReport::html($partial);$partialPdf=OfficeMaintenanceReport::pdf($partial);
$check(!str_contains($partialHtml,'Dakbedekking')&&!str_contains($partialPdf,'Dakbedekking'),'Unrelated element omitted from scoped reports.');
$check(str_contains($partialHtml,'Fondsberekening is beschikbaar op gebouwniveau'),'Partial report does not allocate whole-building reserve.');
$check(!str_contains($partialHtml,'<polyline')&&!str_contains($partialHtml,'Reservefonds & financieringsruimte')&&!str_contains($partialPdf,'07 / Kapitalisatie'),'Partial report never draws misleading fund graph.');

$context=['building'=>$snapshot['building'],'dossier'=>$d,'revision'=>7,'can_manage'=>true,'csrf'=>str_repeat('a',64),'tab'=>'overview','scenario_id'=>'basis','plan'=>$snapshot['plan'],'comparison'=>$snapshot['comparison'],'source_elements'=>[],'zones'=>[],'reports'=>[],'history'=>[['revision'=>7,'recorded_at'=>'2026-12-09','action'=>'save_measure','actor_operator_id'=>99]],'error'=>'','notice'=>'','edit'=>''];
foreach(['overview','inspection','defects','measures','planning','scenarios','factors','allocation','capitalisation','reports'] as $tab){$context['tab']=$tab;$view=OfficeMaintenanceView::render($context);$check(str_contains($view,'</html>')&&str_contains($view,'Residentie Rivierstaete'),'Tab '.$tab.' renders.');$check(!str_contains($view,'style='),'Tab '.$tab.' uses central CSS.');$check(str_contains($view,'data-mjop-standalone="1"')&&str_contains($view,'class="mjop-app-header"')&&str_contains($view,'>Naar Office</a>')&&str_contains($view,'>Alle onderhoudsplannen</a>'),'Tab '.$tab.' retains standalone workspace and return links.');$check(substr_count($view,'/office-test/assets/office-theme.js')===1&&!str_contains($view,'class="office-shell"'),'Tab '.$tab.' owns theme and has no shared sidebar.');}
$context['tab']='inspection';$context['edit']='gevel';$view=OfficeMaintenanceView::render($context);$check(str_contains($view,'name="entity[id]" value="gevel"'),'Existing element editable without creating a duplicate.');
$check(substr_count($view,'<fieldset class="mjop-inspection-group">')===3 && substr_count($view,'</fieldset>')>=3,'Inspection editor has three semantic field groups.');
$check(str_contains($view,'class="mjop-table mjop-inspection-matrix"')&&str_contains($view,'data-condition="4"')&&str_contains($view,'Lokale aantasting van de verflaag'),'Matrix projects confirmed score and registered defect.');
$check(str_contains($view,'Geen gebrek vastgelegd')&&str_contains($view,'Niet bevestigd')&&!str_contains($view,'data-condition="0"'),'Matrix retains uninspected and no-defect-record distinction.');
$check(str_contains($view,'tab=inspection&amp;edit=defect%3Agebrek1')&&str_contains($view,'Bouwdelen beheren en archiveren'),'Matrix links to existing defect editor and preserves archive management.');
$matrixReadOnly=OfficeMaintenanceView::render(array_replace($context,['can_manage'=>false]));
$check(str_contains($matrixReadOnly,'Conditie, risico en prioriteit')&&str_contains($matrixReadOnly,'geen officiële NEN-conditiematrix')
    &&str_contains($matrixReadOnly,'Prioriteitenlijst op geregistreerd risico'),'Management overview separate from NEN scoring');
$check(str_contains($matrixReadOnly,'mjop-inspection-matrix')&&!str_contains($matrixReadOnly,'tab=inspection&amp;edit=defect%3Agebrek1')&&!str_contains($matrixReadOnly,'name="action" value="archive_item"'),'Read-only matrix has no mutation controls.');

$photoDossier=$d;$photoDossier['defects'][0]['photo_document_id']=42;
$photoView=OfficeMaintenanceView::render(array_replace($context,['dossier'=>$photoDossier,'can_manage'=>false,'photos'=>[['id'=>42,'title'=>'Gevel <detail>']]]));
$check(str_contains($photoView,'view=inspection_photo&amp;photo_id=42')&&str_contains($photoView,'name="photo_id"')&&str_contains($photoView,'Gevel &lt;detail&gt;'),'Inspection offers escaped private photo links and unlinked photo selection.');
$check(!str_contains($photoView,'method="post"'),'Photo selection does not grant mutation rights.');

$knowledgeRow=['id'=>str_repeat('a',32),'revision'=>1,'title'=>'CI <bron>','source'=>'CI referentie','sha256'=>str_repeat('b',64)];
$knowledgeView=OfficeMaintenanceView::render(array_replace($context,['can_manage'=>false,'knowledge_workspace'=>['enabled'=>true,'projects'=>[['id'=>1,'label'=>'CI project']],'project'=>1,'domain'=>'inspection','catalogue'=>[$knowledgeRow],'selected'=>$knowledgeRow+['content'=>'<script>test</script>'],'error'=>'']]));
$check(str_contains($knowledgeView,'Kennisbibliotheek')&&str_contains($knowledgeView,'knowledge_source=')&&str_contains($knowledgeView,'&lt;script&gt;test&lt;/script&gt;')&&!str_contains($knowledgeView,'<script>test</script>'),'Read-only knowledge workspace shows exact escaped source.');
$check(!str_contains($knowledgeView,'method="post"'),'Knowledge preview is read only.');
$aiContext=array_replace($context,['photo_ai_enabled'=>true,'photos'=>[['id'=>42,'title'=>'Gevel <detail>']],'photo_proposal'=>['source'=>['photoId'=>'42','revision'=>7,'originalSha256'=>str_repeat('a',64)],'observation'=>['summary'=>'<script>onzeker</script>','observations'=>[['building_part'=>'Kozijn','visible_evidence'=>'Verflaag','possible_defect'=>null,'suggested_follow_up'=>'Vervolgonderzoek']],'limitations'=>['Onbekende omvang'],'human_review_required'=>true]]]);
$aiView=OfficeMaintenanceView::render($aiContext);
$check(str_contains($aiView,'name="action" value="suggest_photo"')&&str_contains($aiView,'name="photo_ai_confirm"')&&str_contains($aiView,'AI-voorstel ter beoordeling'),'AI photo analysis is explicit and visible in existing inspection screen.');
$check(str_contains($aiView,'&lt;script&gt;onzeker&lt;/script&gt;')&&!str_contains($aiView,'<script>onzeker</script>'),'AI output remains escaped.');
$check(!str_contains(OfficeMaintenanceView::render(array_replace($aiContext,['can_manage'=>false])),'AI-voorstel ter beoordeling'),'Read-only view does not expose a generated proposal or transmit control.');
$check(!str_contains(OfficeMaintenanceView::render(array_replace($aiContext,['photo_ai_enabled'=>false,'photo_proposal'=>null])),'name="action" value="suggest_photo"'),'AI disabled view has no transmit control.');


foreach(['source_element_id','quantity','condition_score','condition_verified','norm_reference'] as $name)$check(substr_count($view,'name="entity['.$name.']"')===1,'Inspection retains single field '.$name);
$groupContext=array_replace($context,['tab'=>'defects','edit'=>'gebrek1']);$groupView=OfficeMaintenanceView::render($groupContext);
$check(substr_count($groupView,'<fieldset class="mjop-inspection-group">')===4,'Defect editor has four semantic field groups.');
foreach(['element_id','severity','intensity','extent_percent','risk','latest_year','photo_document_id','notes'] as $name)$check(substr_count($groupView,'name="entity['.$name.']"')===1,'Defect retains single field '.$name);
foreach(['inspection','defects'] as $tab){$readOnly=array_replace($context,['tab'=>$tab,'can_manage'=>false]);$check(!str_contains(OfficeMaintenanceView::render($readOnly),'mjop-inspection-group'),'Read-only '.$tab.' has no editor.');}

// The same forms and POST actions are reused in the inspection workspace.
$direct=OfficeMaintenanceView::render(array_replace($context,['edit'=>'defect:gebrek1']));
$check(str_contains($direct,'mjop-inspection-matrix')&&str_contains($direct,'name="action" value="save_defect"')&&str_contains($direct,'name="entity[id]" value="gebrek1"')&&!str_contains($direct,'name="action" value="save_element"'),'Matrix opens exactly the existing defect editor in inspection.');
$newDefect=OfficeMaintenanceView::render(array_replace($context,['edit'=>'new-defect:dak']));
$check(str_contains($newDefect,'name="entity[id]" value=""')&&str_contains($newDefect,'<option value="dak" selected>')&&str_contains($newDefect,'name="action" value="save_defect"'),'New defect selects the source element without creating an ID.');
$newMeasure=OfficeMaintenanceView::render(array_replace($context,['edit'=>'new-measure-for-defect:gebrek1']));
$check(str_contains($newMeasure,'name="action" value="save_measure"')&&str_contains($newMeasure,'<option value="gevel" selected>')&&str_contains($newMeasure,'<option value="gebrek1" selected>'),'New measure inherits both element and defect.');
$adviceView=OfficeMaintenanceView::render(array_replace($context,['edit'=>'new-measure-for-defect:gebrek1','maintenance_advice'=>['available'=>false,'message'=>'CI <onbekend>']]));
$check(str_contains($adviceView,'Onderhoudsadvies')&&str_contains($adviceView,'CI &lt;onbekend&gt;')&&str_contains($adviceView,'name="action" value="save_measure"'),'Advice stays beside the existing measure form and escapes messages.');
$check(!str_contains(OfficeMaintenanceView::render(array_replace($context,['edit'=>'new-measure-for-defect:gebrek1','can_manage'=>false,'maintenance_advice'=>['available'=>false,'message'=>'CI confidential']])),'CI confidential'),'Read-only view does not expose advice.');
$preventive=OfficeMaintenanceView::render(array_replace($context,['edit'=>'new-measure:dak']));
$check(str_contains($preventive,'<option value="dak" selected>')&&str_contains($preventive,'<option value="" selected>Geen gebrek: preventief / verbetering'),'Preventive measure needs no defect.');
$existingMeasure=OfficeMaintenanceView::render(array_replace($context,['edit'=>'measure:m1']));
$check(str_contains($existingMeasure,'name="entity[id]" value="m1"')&&str_contains($existingMeasure,'name="action" value="save_measure"'),'Existing measure retains identity.');
$missing=OfficeMaintenanceView::render(array_replace($context,['edit'=>'defect:unknown']));
$check(str_contains($missing,'Registratie niet gevonden')&&!str_contains($missing,'name="action" value="save_defect"'),'Unknown editor target cannot silently become a new defect.');
$retryDirect=OfficeMaintenanceView::render(array_replace($context,['edit'=>'','submitted'=>['action'=>'save_defect','entity'=>['id'=>'gebrek1','element_id'=>'gevel','description'=>'Herstel deze invoer','extent_percent'=>'-1']]]));
$check(str_contains($retryDirect,'name="entity[id]" value="gebrek1"')&&str_contains($retryDirect,'Herstel deze invoer')&&str_contains($retryDirect,'value="-1"'),'Failed defect POST retains data and selected editor.');
$readDirect=OfficeMaintenanceView::render(array_replace($context,['edit'=>'new-measure-for-defect:gebrek1','can_manage'=>false]));
$check(!str_contains($readDirect,'method="post"')&&!str_contains($readDirect,'edit=new-measure')&&!str_contains($readDirect,'edit=measure%3A'),'Read-only matrix cannot open mutation forms.');
$check(str_contains($view,'edit=new-defect%3Adak')&&str_contains($view,'edit=new-measure-for-defect%3Agebrek1')&&str_contains($view,'edit=measure%3Am1'),'Matrix exposes direct contextual actions.');


$matrixPlan=OfficeMaintenanceYearMatrix::forPlan($d,$snapshot['plan'],$snapshot['building']);
$m1Plan=array_values(array_filter($matrixPlan['groups'][0]['rows'],static fn(array $r):bool=>$r['measure_id']==='m1'))[0];
$check(str_contains($matrixReadOnly,'Herstel en schilderwerk kozijnen')&&str_contains($matrixReadOnly,'Uitvoeringsjaren: 2028, 2034, 2040')&&str_contains($matrixReadOnly,'Periodesom: '.OfficeMaintenanceReport::h(OfficeMaintenanceReport::money($m1Plan['total_cents'],$matrixPlan['estimate_rounding_euros']))),'Inspection read-only view uses actual plan years and amount.');
$check(str_contains($matrixReadOnly,'tab=planning#mjop-planning-board'),'Inspection links to existing planning board.');
$scopedInspection=OfficeMaintenanceView::render(array_replace($context,['plan'=>$partial['plan'],'can_manage'=>false]));
$check(str_contains($scopedInspection,'Vervangen dakbedekking')&&str_contains($scopedInspection,'Niet opgenomen in deze planselectie'),'Excluded measure is not presented as zero cost.');
$multi=$d;$multi['defects'][]=array_replace($d['defects'][0],['id'=>'gebrek2','description'=>'Tweede gebrek']);
$multiView=OfficeMaintenanceView::render(array_replace($context,['dossier'=>$multi,'can_manage'=>false]));
$matrixOnly=explode('class="mjop-table mjop-inspection-matrix"',$multiView,2)[1]??'';
$matrixOnly=explode('</table>',$matrixOnly,2)[0];
$check(substr_count($matrixOnly,'Herstel en schilderwerk kozijnen')===1,'Linked measure amount is not duplicated over multiple defect rows in the matrix.');
$partOnly=explode('data-mjop-step="measures"',$multiView,2)[1]??'';
$partOnly=explode('</details>',$partOnly,2)[0];
$check(substr_count($partOnly,'Herstel en schilderwerk kozijnen')===1,'Selected part shows the same linked measure exactly once in the measures accordion.');
$catalogueContext=array_replace($context,['tab'=>'inspection','edit'=>'','part'=>'gevel','can_manage'=>true,'reference_parts'=>[
    ['code'=>'21','description'=>'Fictieve gevel'],['code'=>'4701','description'=>'Fictief dak <script>']
]]);
$catalogueView=OfficeMaintenanceView::render($catalogueContext);
$check(str_contains($catalogueView,'data-mjop-catalogue-search')&&substr_count($catalogueView,'data-mjop-step=')===3
    &&str_contains($catalogueView,'reference_pick=4701')&&str_contains($catalogueView,'Fictief dak &lt;script&gt;')
    &&!str_contains($catalogueView,'Fictief dak <script>'),'Private catalogue sidebar and three native steps, with escaped source text.');
$check(str_contains($catalogueView,'data-mjop-step="inspection" open')&&str_contains($catalogueView,'name="entity[id]" value="gevel"')
    &&str_contains($catalogueView,'Verder naar gebreken'),'Selected physical building part remains in active inventory editor.');
$check(strpos($catalogueView,'data-mjop-catalogue-search')<strpos($catalogueView,'In dit gebouw')
    &&str_contains($catalogueView,'reference_pick=4701#mjop-inspection-workspace')
    &&str_contains($catalogueView,'id="mjop-inspection-workspace"'),'Catalogue starts with search and selects at workspace top.');
$check(strpos($catalogueView,'data-mjop-step="measures"')<strpos($catalogueView,'Volledige inspectiematrix en risico-overzicht')
    &&substr_count($catalogueView,'<details class="mjop-editor mjop-inspection-management">')===2
    &&substr_count($catalogueView,'name="mjop-inspection-step"')===3,'Building-wide management is closed outside the three exclusive native steps.');
$check(str_contains($catalogueView,'name="next_step" value="defects"')&&str_contains($catalogueView,'Opslaan en naar gebreken'),'Inventory has explicit save and continue.');
$defectStep=OfficeMaintenanceView::render(array_replace($catalogueContext,['edit'=>'new-defect:gevel']));
$check(str_contains($defectStep,'data-mjop-step="defects" open')&&str_contains($defectStep,'name="next_step" value="measures"')
    &&str_contains($defectStep,'Opslaan en naar maatregelen'),'Defect editor has explicit save and continue.');
$readonlyCatalogue=OfficeMaintenanceView::render(array_replace($catalogueContext,['can_manage'=>false]));
$check(!str_contains($readonlyCatalogue,'data-mjop-catalogue-search')&&!str_contains($readonlyCatalogue,'reference_pick=4701')&&!str_contains($readonlyCatalogue,'method="post"'),'Read-only users receive no private catalogue or authoring forms.');
$periodInspection=OfficeMaintenancePlan::build($d,'basis',['year'=>2034]);
$periodView=OfficeMaintenanceView::render(array_replace($context,['plan'=>$periodInspection,'can_manage'=>false]));
$check(str_contains($periodView,'Uitvoeringsjaren: 2034')&&!str_contains($periodView,'Uitvoeringsjaren: 2028'),'Inspection respects selected planning period.');

$context['can_manage']=false;$view=OfficeMaintenanceView::render($context);$check(!str_contains($view,'method="post"'),'Read-only users receive no mutation form.');
$context['can_manage']=true;$context['tab']='reports';$view=OfficeMaintenanceView::render($context);$check(str_contains($view,'>99</td>'),'History displays actual actor field.');

$context['tab']='measures';$context['submitted']=['action'=>'save_measure','entity'=>['id'=>'m1','description'=>'Bewaar deze niet opgeslagen wijziging','unit_cost_euros'=>'123,45','vat_percent'=>'9.00','element_id'=>'gevel']];
$retry=OfficeMaintenanceView::render($context);
$check(str_contains($retry,'Bewaar deze niet opgeslagen wijziging')&&str_contains($retry,'value="123,45"'),'Rejected form preserves raw description and decimal input.');
$check(str_contains($retry,'name="form_complete" value="1"></form>'),'End marker detects truncated mutation forms.');
$context['tab']='scenarios';$context['submitted']=[];$retry=OfficeMaintenanceView::render($context);
$check(str_contains($retry,'name="expected_override_count" value="2"'),'Scenario form declares full override count.');
$context['tab']='capitalisation';$context['submitted']=['action'=>'save_settings','entity'=>['opening_balance_euros'=>'75000.00','include_vat'=>'1']];$retry=OfficeMaintenanceView::render($context);
$check(substr_count($retry,'name="entity[opening_balance_euros]"')===1,'Retry has no hidden monetary duplicate that would override edits.');
$check(str_contains($retry,'value="75000.00"'),'Rejected settings preserve typed monetary value.');
$context['submitted']=[];

$long=$snapshot;$long['dossier']['defects'][0]['description']=str_repeat('Langere gebrekomschrijving met Nederlandse tekens en bronverwijzing. ',80);
$long['dossier']['defects'][0]['notes']=str_repeat('Een zorgvuldig beschreven beperking die over meerdere regels wordt opgenomen. ',100);
for($i=0;$i<90;$i++)$long['plan']['occurrences'][]=array_replace($long['plan']['occurrences'][0],['description'=>str_repeat('Herstel van buitenkozijnen met een controleerbare omschrijving. ',8),'year'=>2027+$i%15]);
$longPdf=OfficeMaintenanceReport::pdf($long);preg_match('~/Type /Pages /Kids \[.*?\] /Count ([0-9]+)~s',$longPdf,$longCount);
$check((int)$longCount[1]>(int)$match[1],'Long narrative and planning paginate instead of clipping.');
$check(substr_count($longPdf,'(Maatregel) Tj')>2,'Planning table headers repeat across pages.');
$check(!str_contains($longPdf,'vervolg \267 vervolg'),'Continuation heading does not accumulate suffixes.');

$owner=$snapshot;$owner['scope']=['allocation_key_id'=>'algemeen','member_id'=>'a'];$owner['plan']=OfficeMaintenancePlan::build($d,'basis',$owner['scope']);$owner['comparison']=OfficeMaintenancePlan::compare($d,$owner['scope']);
$ownerHtml=OfficeMaintenanceReport::html($owner);$ownerPdf=OfficeMaintenanceReport::pdf($owner);
$check(str_contains($ownerHtml,'Kostendrager: Woningen A')&&str_contains($ownerHtml,'Verdeelsleutel: Algemene breukdelen'),'Owner report displays familiar allocation labels.');
$check(str_contains($ownerHtml,'Jaarplanning per kostendrager')&&str_contains($ownerPdf,'Jaarplanning per kostendrager'),'Annual allocation planning appears in both report formats.');
$check(!str_contains($ownerHtml,'Woningen B')&&!str_contains($ownerPdf,'Woningen B'),'Owner report excludes other member amounts.');
$context['tab']='reports';$scopeView=OfficeMaintenanceView::render($context);
$check(str_contains($scopeView,'name="scope[allocation_key_id]"')&&str_contains($scopeView,'name="scope[member_id]"'),'Report filters support allocation keys and cost owners.');
$check(str_contains($scopeView,'data-allocation-key="algemeen" hidden disabled'),'Member controls require the matching key, even with repeated member IDs.');
$context['tab']='allocation';$allocationView=OfficeMaintenanceView::render($context);$check(str_contains($allocationView,'Jaarplanning per kostendrager'),'Workbench shows annual allocation planning.');
$portfolioPlans=[$snapshot['plan']];$d2=$d;$d2['settings']['start_year']=2030;$d2['settings']['horizon']=3;$d2['settings']['include_vat']=false;$d2['measures'][0]['first_year']=2030;$d2['measures'][0]['latest_year']=2030;$d2['defects'][0]['latest_year']=2030;$d2['measures'][1]['first_year']=2032;
$p2=OfficeMaintenancePlan::build($d2);$portfolioPlans[]=$p2;$py=[];$ptotal=0;
foreach($portfolioPlans as $p){foreach($p['years'] as $yr){$y=$yr['year'];$py[$y]??=['year'=>$y,'total_cents'=>0,'building_count'=>0];$py[$y]['building_count']++;}foreach($p['occurrences'] as $o){$inclusive=$o['indexed_cents']+$o['vat_cents'];$py[$o['year']]['total_cents']+=$inclusive;$ptotal+=$inclusive;}}ksort($py);
$portfolio=['title'=>'FICTIEF VOORBEELDRAPPORT - Onderhoudsportefeuille','rows'=>[
 ['building'=>$snapshot['building'],'revision'=>7,'plan'=>$snapshot['plan'],'dossier'=>$d,'settings'=>$d['settings'],'error'=>''],
 ['building'=>['id'=>11,'building_name'=>'Fictief complex Parkzicht','street_address'=>'Voorbeeldlaan 20','postal_code'=>'1234 CD','city'=>'Voorbeeldstad'],'revision'=>2,'plan'=>$p2,'dossier'=>$d2,'settings'=>$d2['settings'],'error'=>''],
 ['building'=>['id'=>12,'building_name'=>'Fictief complex Havenpoort'],'revision'=>0,'plan'=>OfficeMaintenancePlan::build(OfficeMaintenanceInput::defaults(2027)),'dossier'=>OfficeMaintenanceInput::defaults(2027),'settings'=>OfficeMaintenanceInput::defaults(2027)['settings'],'error'=>''],
 ],'years'=>array_values($py),'total_cents'=>$ptotal,'aggregation_basis'=>'including_vat','scenario_id'=>'basis','generated_at'=>'2026-12-09 23:00'];
$portfolioPdf=OfficeMaintenanceReport::portfolioPdf($portfolio);
$check(str_starts_with($portfolioPdf,'%PDF-1.4')&&str_contains($portfolioPdf,'FICTIEF VOORBEELDRAPPORT'),'Portfolio PDF has a genuine file and explicit fictional cover.');
$check(str_contains($portfolioPdf,'Fictief complex Parkzicht')&&str_contains($portfolioPdf,'Fictief complex Havenpoort'),'Portfolio includes usable and unexamined buildings in its overview and matrix.');
$check(str_contains($portfolioPdf,'Gedeeltelijke dekking')&&str_contains($portfolioPdf,'Dossier')&&str_contains($portfolioPdf,'ontbreekt'),'Missing years and dossiers do not imply zero costs.');
$check(str_contains($portfolioPdf,'incl. btw')&&str_contains($portfolioPdf,'Exclusief btw'),'Unified VAT comparison preserves individual original basis.');
$check(substr_count($portfolioPdf,' re f Q')>20,'Portfolio PDF includes vector cost chart and styled tables.');
$check(str_contains($portfolioPdf,'niet samengevoegd'),'Portfolio never pools building reserves.');

$screen=static function(string $source):string{preg_match('~<div class="mjop-matrix-screen">(.*?)</table>~s',$source,$found);return $found[1]??'';};
$measureRow=static function(string $source,string $id):string{preg_match('~<tr[^>]*data-row-type="measure"[^>]*data-measure-id="'.preg_quote($id,'~').'"[^>]*>(.*?)</tr>~s',$source,$found);return $found[1]??'';};
$matrixHtml=OfficeMaintenanceReport::yearMatrixHtml(OfficeMaintenanceYearMatrix::forPlan($d,$snapshot['plan'],$snapshot['building']));$matrixScreen=$screen($matrixHtml);
preg_match_all('~<th[^>]+data-year="([0-9]+)"~',$matrixScreen,$headers);
$check(array_map('intval',$headers[1])===range(2027,2041),'Screen matrix has all 15 consecutive years including empty years.');
$check(substr_count($matrixScreen,'data-row-type="measure"')===2,'Cyclic occurrences share one horizontal measure row.');
$m1row=$measureRow($matrixScreen,'m1');
$check(str_contains($m1row,'data-year="2027" data-state="empty" data-cents="0">–</td>'),'Known years without execution remain visible as empty measure cells.');
$expectedM1=array_values(array_filter($snapshot['plan']['occurrences'],static fn(array $o):bool=>$o['measure_id']==='m1'&&$o['year']===2028))[0]['total_cents'];
$check(str_contains($m1row,'data-year="2028" data-state="active" data-cents="'.$expectedM1.'"'),'Execution cell preserves exact engine cents.');
$check(str_contains($matrixScreen,'data-row-type="element_total"')&&str_contains($matrixScreen,'JAARTOTAAL GEBOUW'),'Element subtotals and annual building total are explicit.');
$check(str_contains($matrixHtml,'tabindex="0" role="region" aria-label="'),'Horizontal scrolling is keyboard accessible and labelled.');
$check(!str_contains(OfficeMaintenanceReport::yearMatrixHtml(OfficeMaintenanceYearMatrix::forPlan($d,$snapshot['plan']),false),'<h3>'),'Embedding can avoid a duplicated matrix heading.');
$check(substr_count($pdf,'/MediaBox [0 0 1191 842]')===1&&str_contains($pdf,'/MediaBox [0 0 595 842]'),'15-year building matrix uses one A3 width while retaining A4 chapters.');
$check(str_contains($pdf,'2027'.iconv('UTF-8','Windows-1252','–').'2041'),'Full 15-year horizon appears on the same PDF matrix width.');
$check(str_contains($ownerHtml,'JAARTOTAAL KOSTENAANDEEL')&&!str_contains($ownerHtml,'JAARTOTAAL GEBOUW')&&str_contains($ownerPdf,'JAARTOTAAL KOSTENAANDEEL'),'Owner totals are identified as the chosen cost share.');
$check(str_contains($partialHtml,'JAARTOTAAL SELECTIE')&&str_contains($partialPdf,'JAARTOTAAL SELECTIE'),'Zone totals never masquerade as whole-building totals.');
$ownerRow=$measureRow($screen($ownerHtml),'m1');$ownerExpected=array_values(array_filter($owner['plan']['occurrences'],static fn(array $o):bool=>$o['measure_id']==='m1'&&$o['year']===2028))[0]['total_cents'];
$check($ownerExpected<$expectedM1&&str_contains($ownerRow,'data-cents="'.$ownerExpected.'"')&&!str_contains($ownerRow,'data-cents="'.$expectedM1.'"'),'Owner matrix contains the allocated amount, not the physical measure total.');
$zero=$d;$zero['measures'][0]['unit_cost_cents']=0;$zeroPlan=OfficeMaintenancePlan::build($zero);$zeroMatrix=OfficeMaintenanceReport::yearMatrixHtml(OfficeMaintenanceYearMatrix::forPlan($zero,$zeroPlan));$zeroRow=$measureRow($screen($zeroMatrix),'m1');
$check(str_contains($zeroRow,'data-year="2028" data-state="active" data-cents="0">0</td>')&&str_contains($zeroRow,'data-year="2027" data-state="empty" data-cents="0">–</td>'),'A scheduled zero-cost activity differs from a year without execution.');
$portfolioMatrix=OfficeMaintenanceYearMatrix::forPortfolio($portfolio);$portfolioMatrixHtml=OfficeMaintenanceReport::yearMatrixHtml($portfolioMatrix);$portfolioScreen=$screen($portfolioMatrixHtml);
$check(str_contains($portfolioScreen,'data-year="2027" data-state="unknown">n.o.</td>'),'Outside a building plan horizon, years remain unknown instead of zero.');
$check(str_contains($portfolioScreen,'data-row-type="building_total"')&&str_contains($portfolioScreen,'JAARTOTAAL PORTEFEUILLE')&&str_contains($portfolioScreen,'Dekking · gebouwen'),'Portfolio matrix includes building totals, annual totals and coverage.');
$check(str_contains($portfolioMatrixHtml,'inclusief btw')&&str_contains($portfolioScreen,'<sup>*</sup>'),'Portfolio matrix explicitly uses inclusive VAT and flags partial coverage.');
$check(substr_count($portfolioPdf,'/MediaBox [0 0 1191 842]')===2,'Portfolio matrix paginates vertically without a redundant final single-year block.');
$maliciousMatrix=OfficeMaintenanceYearMatrix::forPlan($d,$snapshot['plan']);$maliciousMatrix['groups'][0]['rows'][0]['description']='<img src=x onerror=alert(1)>';$maliciousMatrix['groups'][0]['title']='</th><script>bad()</script>';$maliciousHtml=OfficeMaintenanceReport::yearMatrixHtml($maliciousMatrix);
$check(!str_contains($maliciousHtml,'<script>')&&!str_contains($maliciousHtml,'<img src=x')&&str_contains($maliciousHtml,'&lt;img'),'Matrix names and descriptions are escaped in both screen and print copies.');

$periodPdfs=[];
foreach([16,30,60] as $horizon){$period=$snapshot;$period['dossier']['settings']['horizon']=$horizon;$period['plan']=OfficeMaintenancePlan::build($period['dossier']);$period['comparison']=OfficeMaintenancePlan::compare($period['dossier']);$periodPdfs[$horizon]=OfficeMaintenanceReport::pdf($period);$periodHtml=OfficeMaintenanceReport::yearMatrixHtml(OfficeMaintenanceYearMatrix::forPlan($period['dossier'],$period['plan'],$period['building']));preg_match_all('~<th[^>]+data-year="([0-9]+)"~',$screen($periodHtml),$periodHeaders);$check(array_map('intval',$periodHeaders[1])===range(2027,2026+$horizon),$horizon.'-year screen matrix preserves every intervening year.');$check(substr_count($periodPdfs[$horizon],'/MediaBox [0 0 1191 842]')===(int)ceil($horizon/15),$horizon.'-year PDF uses readable consecutive A3 blocks.');$check(substr_count($periodHtml,'class="mjop-matrix-print"')===(int)ceil($horizon/15),$horizon.'-year HTML print repeats left context in bounded year blocks.');}
$check(str_contains($periodPdfs[16],'2027'.iconv('UTF-8','Windows-1252','–').'2034')&&str_contains($periodPdfs[16],'2035'.iconv('UTF-8','Windows-1252','–').'2042'),'Sixteen years divide into balanced eight-year blocks, not fifteen plus one.');
$matrixLong=$snapshot;
for($i=1;$i<=32;$i++)$matrixLong['dossier']['measures'][]=array_replace($d['measures'][0],['id'=>'matrix-'.$i,'defect_id'=>null,'description'=>'Fictieve maatregel '.$i.' - zorgvuldig beschreven schilderherstel aan aansluitingen','first_year'=>2027+$i%15,'cycle_years'=>0,'latest_year'=>null]);
$matrixLong['plan']=OfficeMaintenancePlan::build($matrixLong['dossier']);$matrixLong['comparison']=OfficeMaintenancePlan::compare($matrixLong['dossier']);$matrixLongPdf=OfficeMaintenanceReport::pdf($matrixLong);$wideCount=substr_count($matrixLongPdf,'/MediaBox [0 0 1191 842]');
$check($wideCount>1&&substr_count($matrixLongPdf,'(Bouwdeel / maatregel / hoeveelheid / cyclus) Tj')===$wideCount,'Long matrices repeat year and label headers on every landscape page.');
$check(str_contains($matrixLongPdf,'Fictieve maatregel 32')&&str_contains($matrixLongPdf,'JAARTOTAAL GEBOUW'),'Long matrix retains the final measure and annual total.');
$check(!str_contains($matrixLongPdf,'vervolg '.iconv('UTF-8','Windows-1252','·').' vervolg'),'Long matrix continuation labels remain stable.');
$plainWriter=new OfficePdfWriter();$plainWriter->text(42,42,'Bestaande A4-export');$plainPdf=$plainWriter->render();
$check(str_contains($plainPdf,'/MediaBox [0 0 595 842]')&&!str_contains($plainPdf,'1191 842'),'Default writer format stays A4 for other report families.');
$mixedWriter=new OfficePdfWriter();$mixedWriter->text(42,42,'A4 eerste pagina');$mixedWriter->setPageFormat('a3-landscape');$mixedWriter->text(42,42,'A3 matrix');$mixedWriter->setPageFormat('a4-portrait');$mixedWriter->text(42,42,'A4 vervolg');$mixedPdf=$mixedWriter->render();
$check(substr_count($mixedPdf,'/MediaBox [0 0 595 842]')===2&&substr_count($mixedPdf,'/MediaBox [0 0 1191 842]')===1&&str_contains($mixedPdf,'/Count 3'),'Page format transitions retain each completed page size without blank pages.');

$chosen=$snapshot;$chosen['scope']=['year_from'=>2030,'year_to'=>2034];$chosen['plan']=OfficeMaintenancePlan::build($d,'basis',$chosen['scope']);$chosen['comparison']=OfficeMaintenancePlan::compare($d,$chosen['scope']);$chosenHtml=OfficeMaintenanceReport::html($chosen);$chosenPdf=OfficeMaintenanceReport::pdf($chosen);
preg_match_all('~<th[^>]+data-year="([0-9]+)"~',$screen($chosenHtml),$chosenHeaders);
$check(array_map('intval',$chosenHeaders[1])===range(2030,2034),'Chosen period report keeps every selected year and removes years outside the selection.');
$check(str_contains($chosenHtml,'Rapportperiode 2030–2034 (5 jaar)')&&str_contains($chosenHtml,'Volledige opgeslagen planhorizon: 2027–2041 (15 jaar)'),'HTML cover separates report period from the saved plan horizon.');
$check(str_contains($chosenPdf,'Rapportperiode: 2030'.iconv('UTF-8','Windows-1252','–').'2034')&&str_contains($chosenPdf,'Volledige opgeslagen planhorizon: 2027'.iconv('UTF-8','Windows-1252','–').'2041'),'PDF cover retains chosen and full periods.');
$check(str_contains($chosenHtml,'Kosten gekozen periode')&&str_contains($chosenHtml,'Uitgaven / 5 geselecteerde planjaren')&&str_contains($chosenPdf,'Gemiddeld over 5 jaar'),'Financial summaries identify the selected period and annual denominator.');
$check(str_contains($chosenHtml,'Totaal periode')&&!str_contains($chosenHtml,'Totaal plan')&&str_contains($chosenPdf,'Totaal periode'),'Matrix total refers to all selected years across its print blocks.');
$check(!str_contains($chosenHtml,'<polyline')&&!str_contains($chosenPdf,'07 / Kapitalisatie')&&str_contains($chosenHtml,'opnieuw gestart bij een gekozen vanaf-jaar'),'Period-only report does not restart or reallocate the whole reserve fund.');
$chosenContext=$context;$chosenContext['plan']=$chosen['plan'];$chosenContext['comparison']=$chosen['comparison'];$chosenContext['tab']='planning';$chosenView=OfficeMaintenanceView::render($chosenContext);
$check(str_contains($chosenView,'name="scope[year_from]" data-mjop-period-from min="2027" max="2041" step="1" value="2030"')&&str_contains($chosenView,'name="scope[year_to]" data-mjop-period-to min="2027" max="2041" step="1" value="2034"'),'Planning range inputs reflect the active time selection.');
foreach([5,10,15,20,30,60] as $preset)$check(str_contains($chosenView,'data-mjop-period-years="'.$preset.'"'),'Period preset '.$preset.' remains visible.');
$check(str_contains($chosenView,'data-mjop-period-years="60" disabled')&&str_contains($chosenView,'geen jaren stilzwijgend weggelaten'),'Unavailable presets explain extending plan settings instead of silently shortening.');
$check(str_contains($chosenView,'scope%5Byear_from%5D=2030')&&str_contains($chosenView,'scope%5Byear_to%5D=2034')&&str_contains($chosenView,'<input type="hidden" name="scope[year_from]" value="2030">'),'Tabs, scenario changes and concept links retain the active period.');
$chosenContext['tab']='reports';$chosenReportView=OfficeMaintenanceView::render($chosenContext);
$check(substr_count($chosenReportView,'data-mjop-period-from')===1&&substr_count($chosenReportView,'data-mjop-period-to')===1,'One shared period selection serves preview/download and immutable issue.');
$check(preg_match('~<form class="mjop-form mjop-report-form"[^>]*>.*?data-mjop-period-from[^>]*value="2030".*?data-mjop-period-to[^>]*value="2034".*?name="action" value="preview_html".*?name="action" value="preview_pdf".*?name="action" value="preview_csv".*?name="action" value="issue_report".*?</form>~s',$chosenReportView)===1,'All four actions use the same selected years in the same form.');
$check(!str_contains($chosenReportView,'Planjaar (leeg = alle jaren)'),'Single-year UI is replaced with an inclusive range.');
$chosenContext['tab']='measures';$chosenSaveView=OfficeMaintenanceView::render($chosenContext);
$check(preg_match('~<form class="mjop-form" method="post" action="[^"]*scope%5Byear_from%5D=2030[^"]*scope%5Byear_to%5D=2034~',$chosenSaveView)===1,'Mutation form action retains the displayed period after saving.');
$ownerContext=$chosenContext;$ownerContext['tab']='reports';$ownerContext['plan']=OfficeMaintenancePlan::build($d,'basis',['allocation_key_id'=>'algemeen','member_id'=>'a','year_from'=>2030,'year_to'=>2034]);$ownerContext['comparison']=[];$ownerFilterView=OfficeMaintenanceView::render($ownerContext);
$check(str_contains($ownerFilterView,'value="a" data-allocation-key="algemeen" selected>Woningen A'),'Existing owner filter remains selected when preparing a period report.');
$legacyContext=$chosenContext;$legacyContext['tab']='planning';$legacyContext['plan']=OfficeMaintenancePlan::build($d,'basis',['year'=>2031]);$legacyView=OfficeMaintenanceView::render($legacyContext);
$check(str_contains($legacyView,'data-mjop-period-from min="2027" max="2041" step="1" value="2031"')&&str_contains($legacyView,'data-mjop-period-to min="2027" max="2041" step="1" value="2031"'),'Existing single-year links appear as a one-year range.');
$portfolioChosen=$portfolio;$portfolioChosen['year_from']=2030;$portfolioChosen['year_to']=2034;$portfolioChosenPdf=OfficeMaintenanceReport::portfolioPdf($portfolioChosen);$portfolioChosenMatrix=OfficeMaintenanceYearMatrix::forPortfolio($portfolioChosen);
$check(str_contains($portfolioChosenPdf,'Rapportperiode: 2030'.iconv('UTF-8','Windows-1252','–').'2034'),'Portfolio cover uses the requested range even when stored plans remain full-length.');
$check(str_contains($portfolioChosenPdf,iconv('UTF-8','Windows-1252',OfficeMaintenanceReport::money($portfolioChosenMatrix['groups'][0]['total_cents'])))&&!str_contains($portfolioChosenPdf,iconv('UTF-8','Windows-1252',OfficeMaintenanceReport::money($portfolioMatrix['groups'][0]['total_cents']))),'Portfolio building subtotal uses selected occurrences instead of the full underlying plan.');
$check(str_contains($portfolioChosenPdf,'Fondsweergave')&&!str_contains($portfolioChosenPdf,'Vaste jaarstorting nodig'),'Portfolio time selection omits whole-period fund amounts.');

$jpeg=file_get_contents(__DIR__.'/fixtures/office-maintenance-photo.jpg');$jpegInfo=getimagesizefromstring($jpeg);
$photoSnapshot=$snapshot;$photoSnapshot['dossier']['defects'][0]['photo_document_id']=321;$photoSnapshot['dossier']['defects'][0]['photo_caption']='FICTIEVE TESTAFBEELDING - koppeling bij geregistreerd gebrek';
$photoSnapshot['photos']=[['defect_id'=>'gebrek1','document_id'=>321,'caption'=>$photoSnapshot['dossier']['defects'][0]['photo_caption'],'status'=>'ready','mime_type'=>'image/jpeg','width'=>$jpegInfo[0],'height'=>$jpegInfo[1],'byte_size'=>strlen($jpeg),'sha256'=>hash('sha256',$jpeg),'original_sha256'=>hash('sha256',$jpeg),'data_base64'=>base64_encode($jpeg)]];
$photoHtml=OfficeMaintenanceReport::html($photoSnapshot);$photoPdf=OfficeMaintenanceReport::pdf($photoSnapshot);
$check(str_contains($photoHtml,'<figure class="mjop-defect-photo"><img src="data:image/jpeg;base64,'.base64_encode($jpeg)),'HTML embeds the checked frozen photo without a live document URL.');
$check(str_contains($photoHtml,'FICTIEVE TESTAFBEELDING')&&str_contains($photoPdf,'FICTIEVE TESTAFBEELDING'),'Photo caption accompanies the defect in both report formats.');
$check(str_contains($photoPdf,'/Filter /DCTDecode')&&str_contains($photoPdf,$jpeg),'PDF embeds the original frozen JPEG bytes through the existing writer.');
$check(str_contains($photoPdf,'/Width '.$jpegInfo[0].' /Height '.$jpegInfo[1]),'PDF image object retains original image dimensions and aspect information.');
$badPhoto=$photoSnapshot;$badPhoto['photos'][0]['sha256']=str_repeat('0',64);$badPhotoHtml=OfficeMaintenanceReport::html($badPhoto);$badPhotoPdf=OfficeMaintenanceReport::pdf($badPhoto);
$check(!str_contains($badPhotoHtml,'data:image/jpeg;base64,')&&!str_contains($badPhotoPdf,'/Filter /DCTDecode')&&str_contains($badPhotoHtml,'kon niet worden gecontroleerd'),'Hash-mismatched frozen bytes are not displayed.');
$mismatchedPhoto=$photoSnapshot;$mismatchedPhoto['photos'][0]['defect_id']='ander-gebrek';
$check(!str_contains(OfficeMaintenanceReport::html($mismatchedPhoto),'data:image/jpeg;base64,'),'A frozen photo cannot be shown against an unrelated defect.');
$legacyPhoto=$photoSnapshot;unset($legacyPhoto['photos']);$legacyPhotoHtml=OfficeMaintenanceReport::html($legacyPhoto);
$check(str_contains($legacyPhotoHtml,'alleen de fotoreferentie bewaard')&&!str_contains($legacyPhotoHtml,'data:image/jpeg;base64,'),'Older issued snapshots explicitly retain only their saved photo reference.');
$unavailablePhoto=$photoSnapshot;$unavailablePhoto['photos'][0]=['defect_id'=>'gebrek1','document_id'=>321,'caption'=>'Gebrekfoto','status'=>'unavailable','message'=>'De gekoppelde gebouwfoto is niet beschikbaar.'];$unavailablePhotoHtml=OfficeMaintenanceReport::html($unavailablePhoto);
$check(str_contains($unavailablePhotoHtml,'De gekoppelde gebouwfoto is niet beschikbaar.')&&!str_contains($unavailablePhotoHtml,'data:image/jpeg;base64,'),'Unavailable preview photo remains an explicit message without a broken image.');
$photoAttack=$photoSnapshot;$photoAttack['photos'][0]['caption']='</figcaption><script>alert(1)</script>';$photoSafe=OfficeMaintenanceReport::html($photoAttack);
$check(!str_contains($photoSafe,'<script>')&&str_contains($photoSafe,'&lt;script&gt;'),'Photo captions and alt text escape untrusted characters.');
$photoLong=$long;$photoLong['dossier']['defects'][0]['photo_document_id']=321;$photoLong['photos']=$photoSnapshot['photos'];$photoLong['photos'][0]['caption']=str_repeat('Lang bijschrift met inspectiecontext. ',13);$photoLongPdf=OfficeMaintenanceReport::pdf($photoLong);
$check(str_contains($photoLongPdf,'/Filter /DCTDecode')&&str_contains($photoLongPdf,'Lang bijschrift'),'A frozen photo and long caption survive multipage defect descriptions.');
$photoContext=$context;$photoContext['tab']='defects';$photoView=OfficeMaintenanceView::render($photoContext);
$check(str_contains($photoView,'name="entity[photo_caption]"')&&str_contains($photoView,'Bijschrift bij de foto'),'Defect form exposes a caption next to the building photo selector.');

$unknownChart=OfficeMaintenanceReport::costChart([['year'=>2042,'total_cents'=>null],['year'=>2043,'total_cents'=>null]]);
$check(!str_contains($unknownChart,'<svg')&&str_contains($unknownChart,'Geen onderzochte kosten beschikbaar'),'An entirely unknown cost horizon has no misleading zero-value axis.');
$mixedChart=OfficeMaintenanceReport::costChart([['year'=>2040,'total_cents'=>10000],['year'=>2041,'total_cents'=>0],['year'=>2042,'total_cents'=>null]]);
$check(str_contains($mixedChart,'2042: niet onderzocht')&&str_contains($mixedChart,'class="mjop-unknown-bar"')&&str_contains($mixedChart,'Gearceerd / n.o.'),'Partially unknown HTML chart years have an explicit non-numeric mark and legend.');
$check(str_contains($mixedChart,'2041: € 0')&&!str_contains($mixedChart,'2042: € 0'),'Known zero cost remains distinct from an unknown chart year.');
$portfolioUnknown=$portfolio;$portfolioUnknown['year_from']=2042;$portfolioUnknown['year_to']=2046;$portfolioUnknownPdf=OfficeMaintenanceReport::portfolioPdf($portfolioUnknown);
preg_match_all('~stream\n(.*?)endstream~s',$portfolioUnknownPdf,$unknownStreams);$unknownCostStream='';foreach($unknownStreams[1] as $stream)if(str_contains($stream,'01 / Kosten door de jaren')){$unknownCostStream=$stream;break;}
$check(str_contains($unknownCostStream,'Geen onderzochte kosten beschikbaar')&&!str_contains($unknownCostStream,'/F1 7.00 Tf'),'PDF cost graph for an entirely unknown period displays a message without tick marks or zero-value bars.');
$portfolioMixed=$portfolio;$portfolioMixed['year_from']=2040;$portfolioMixed['year_to']=2044;$portfolioMixedPdf=OfficeMaintenanceReport::portfolioPdf($portfolioMixed);
$check(str_contains($portfolioMixedPdf,'Gearceerd / n.o. = niet onderzocht; geen nulraming.'),'PDF cost chart labels partly unknown portfolio years separately.');

// Estimate presentation never changes exact arithmetic or understates the required fixed payment.
$check(OfficeMaintenanceReport::money(153065,1)==='€ 1.531'&&OfficeMaintenanceReport::money(153065,100)==='€ 1.500'&&OfficeMaintenanceReport::money(153065,1000)==='€ 2.000','Estimate rounding shows whole euros at each supported step.');
$check(OfficeMaintenanceReport::money(-153065,100)==='€ -1.500'&&OfficeMaintenanceReport::money(0)==='€ 0'&&OfficeMaintenanceReport::money(null)==='—','Negative, known zero and unavailable estimates remain distinct.');
$check(OfficeMaintenanceReport::contribution(153065,100)==='€ 1.600'&&OfficeMaintenanceReport::contribution(150000,100)==='€ 1.500','Minimum annual contribution rounds up only when necessary.');
$check(OfficeMaintenanceReport::contribution(0)==='€ 0'&&OfficeMaintenanceReport::contribution(null)==='—','An unavailable contribution is never presented as a zero funding requirement.');
$factorDossier=$d;
$factorDossier['settings']=array_replace($factorDossier['settings'],['price_year'=>2027,'indexation_bps'=>0,'estimate_rounding_euros'=>1]);
$factorDossier['measures']=[array_replace($d['measures'][0],['quantity'=>1,'unit_cost_cents'=>1000000,'first_year'=>2027,'latest_year'=>2027,'cycle_years'=>0])];
$factorDossier['cost_factors']=[
    ['id'=>'access','name'=>'Bereikbaarheid','scope'=>'plan','target_id'=>null,'factor_bps'=>11500,'enabled'=>true,'notes'=>'Onderbouwde toegangskosten'],
    ['id'=>'preparation','name'=>'Werkvoorbereiding','scope'=>'measure','target_id'=>'m1','factor_bps'=>11000,'enabled'=>true,'notes'=>'Eenmaal op de basisraming'],
    ['id'=>'disabled','name'=>'Niet gekozen opslag','scope'=>'plan','target_id'=>null,'factor_bps'=>15000,'enabled'=>false,'notes'=>'Bewust uitgeschakeld'],
    ['id'=>'other-scenario','name'=>'Andere scenariofactor','scope'=>'scenario','target_id'=>'spreiden','factor_bps'=>12000,'enabled'=>true,'notes'=>'Alleen bij spreiding'],
];
$factorDossier=OfficeMaintenanceInput::validate($factorDossier);
$factorPlan=OfficeMaintenancePlan::build($factorDossier);
$factorSnapshot=array_replace($snapshot,['dossier'=>$factorDossier,'plan'=>$factorPlan,'comparison'=>OfficeMaintenancePlan::compare($factorDossier)]);
$breakdown=OfficeMaintenanceReport::factorBreakdownRows($factorDossier,$factorPlan);
$check(count($breakdown)===1&&$breakdown[0][1]==='€ 10.000'&&$breakdown[0][2]==='× 1,2650'&&$breakdown[0][3]==='€ 12.650','Factor build-up compares net estimates before and after factors without applying VAT to one column.');
$check($factorPlan['occurrences'][0]['base_ex_vat_cents']===1265000&&$factorPlan['summary']['total_cents']===1530650,'Displayed factor explanation retains the exact VAT-inclusive financial result.');
$factorRows=OfficeMaintenanceReport::factorRows($factorDossier,$factorPlan);
$check(array_column($factorRows,3)===['Toegepast','Toegepast','Uitgeschakeld','Buiten deze selectie'],'Factor explanation distinguishes active, disabled and unselected scenario factors.');
$factorHtml=OfficeMaintenanceReport::html($factorSnapshot);$factorPdf=OfficeMaintenanceReport::pdf($factorSnapshot);
$check(str_contains($factorHtml,'Onderbouwde toegangskosten')&&str_contains($factorHtml,'Fictieve prijsraming')&&str_contains($factorPdf,'Werkvoorbereiding'),'HTML and PDF retain named factors, supporting notes and the estimate source.');
$check(str_contains($factorHtml,'vóór indexering en btw')&&str_contains($factorHtml,'budgetspreiding gebruikt de aangepaste raming'),'Report states the cost basis and the effect on budget-based scheduling.');
$factorMatrixRow=$measureRow($screen($factorHtml),'m1');
$check(str_contains($factorMatrixRow,'data-cents="1530650">15.307</td>'),'Whole-euro matrix text preserves exact financial cents as data.');
$legacyFactorPlan=$factorPlan;unset($legacyFactorPlan['occurrences'][0]['base_before_factors_cents']);
$legacyBreakdown=OfficeMaintenanceReport::factorBreakdownRows($factorDossier,$legacyFactorPlan);
$check($legacyBreakdown[0][1]==='—'&&$legacyBreakdown[0][3]==='€ 12.650','A historical snapshot without the original basis shows unavailable rather than an invented gross basis.');
$factorContext=array_replace($context,['tab'=>'factors','dossier'=>$factorDossier,'plan'=>$factorPlan,'comparison'=>$factorSnapshot['comparison'],'edit'=>'','submitted'=>[]]);
$factorView=OfficeMaintenanceView::render($factorContext);
$check(str_contains($factorView,'name="entity[target_ref]"')&&str_contains($factorView,'name="entity[adjustment_percent]"')&&str_contains($factorView,'value="save_factor"'),'Factors tab exposes target and signed adjustment as a real save form.');
$factorContext['can_manage']=false;
$check(!str_contains(OfficeMaintenanceView::render($factorContext),'method="post"'),'Read-only factor tab has no mutation controls.');

// Annual funding shortages are one readable signal; original calculation rows stay intact.
$ordinaryWarnings=[['code'=>'budget_exceeded','message'=>'Budget blijft aandachtspunt.','year'=>2027],['code'=>'budget_exceeded','message'=>'Budget blijft aandachtspunt.','year'=>2028]];
$ordinaryHtml='<aside class="mjop-alert" role="status"><h3>Aandachtspunten bij deze planning</h3><ul><li>Budget blijft aandachtspunt.</li><li>Budget blijft aandachtspunt.</li></ul></aside>';
$check(OfficeMaintenanceReport::warnings($ordinaryWarnings)===$ordinaryHtml&&OfficeMaintenanceReport::warnings([])==='','Warnings without funding shortages retain their exact prior HTML and duplicate non-funding signals.');
$fundingMessage='De reserve ligt onder het ingestelde minimum.';
$mixedWarnings=[
    ['code'=>'missing_cost_source','message'=>'Bron <vastleggen>.'],
    ['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>2030],
    ['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>2028],
    ['code'=>'budget_exceeded','message'=>'Budget blijft aandachtspunt.','year'=>2029],
    ['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>2027],
    ['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>'2030'],
    ['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>2035],
    ['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>2034],
];
$warningCopy=$mixedWarnings;$mixedWarningHtml=OfficeMaintenanceReport::warnings($mixedWarnings);
$check(substr_count($mixedWarningHtml,'<li>')===3&&substr_count($mixedWarningHtml,$fundingMessage)===1,'Only funding-shortfall warnings collapse into one message.');
$check(str_contains($mixedWarningHtml,'Betrokken jaren: 2027–2028, 2030, 2034–2035.'),'Funding summary sorts and deduplicates all years without bridging gaps.');
$check(str_contains($mixedWarningHtml,'Bron &lt;vastleggen&gt;.')&&strpos($mixedWarningHtml,'Bron &lt;')<strpos($mixedWarningHtml,$fundingMessage)&&strpos($mixedWarningHtml,$fundingMessage)<strpos($mixedWarningHtml,'Budget blijft'),'Other warnings retain their text, escaping and position around the first fund signal.');
$check($mixedWarnings===$warningCopy,'Compact warning rendering does not alter source warning records.');
$check(str_contains(OfficeMaintenanceReport::warnings([['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>2031]]),'Betrokken jaar: 2031.'),'A single funding warning still identifies its exact year.');
$missingYearHtml=OfficeMaintenanceReport::warnings([['code'=>'funding_shortfall','message'=>$fundingMessage]]);
$check(str_contains($missingYearHtml,'De betrokken jaren zijn niet vastgelegd.')&&!str_contains($missingYearHtml,'jaar: 0'),'A historical fund warning without a year does not invent a date.');
$partlyKnownWarnings=[['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>2031],['code'=>'funding_shortfall','message'=>$fundingMessage,'year'=>null]];
$check(str_contains(OfficeMaintenanceReport::warnings($partlyKnownWarnings),'Betrokken jaar: 2031. Bij een deel van de meldingen is het jaar niet vastgelegd.'),'Known funding years do not conceal an additional undated historical warning.');
$shortfallDossier=$factorDossier;
$shortfallDossier['settings']=array_replace($shortfallDossier['settings'],['opening_balance_cents'=>0,'annual_contribution_cents'=>0,'interest_bps'=>0]);
$shortfallDossier['measures'][0]['first_year']=2029;$shortfallDossier['measures'][0]['latest_year']=2029;
$shortfallPlan=OfficeMaintenancePlan::build($shortfallDossier);
$shortfallSnapshot=array_replace($snapshot,['dossier'=>$shortfallDossier,'plan'=>$shortfallPlan,'comparison'=>OfficeMaintenancePlan::compare($shortfallDossier)]);
$shortfallBefore=serialize($shortfallSnapshot);
$check(count(array_filter($shortfallPlan['warnings'],static fn(array $w):bool=>$w['code']==='funding_shortfall'))===13,'Real engine fixture has thirteen annual funding records.');
$shortfallHtml=OfficeMaintenanceReport::html($shortfallSnapshot);$shortfallPdf=OfficeMaintenanceReport::pdf($shortfallSnapshot);
$check(substr_count($shortfallHtml,$fundingMessage)===1&&str_contains($shortfallHtml,'Betrokken jaren: 2029–2041.'),'Building HTML turns thirteen funding bullets into one dated range.');
$check(substr_count($shortfallPdf,$fundingMessage)===1&&str_contains($shortfallPdf,iconv('UTF-8','Windows-1252','Betrokken jaren: 2029–2041.')),'Building PDF uses the same compact funding signal as HTML.');
preg_match('~<tr><td>Technische basis</td>(.*?)</tr>~s',$shortfallHtml,$scenarioSignalRow);
$check(str_ends_with($scenarioSignalRow[1]??'','<td>1</td>'),'Scenario signal count reflects the displayed grouped warning.');
$check(serialize($shortfallSnapshot)===$shortfallBefore,'HTML and PDF leave all thirteen snapshot warning rows unchanged.');
$secondShortfall=$shortfallDossier;$secondShortfall['measures'][0]['first_year']=2032;$secondShortfall['measures'][0]['latest_year']=2032;$secondShortfall['defects'][0]['latest_year']=2032;
$secondShortfallPlan=OfficeMaintenancePlan::build($secondShortfall);
$shortfallPortfolio=$portfolio;
$shortfallPortfolio['rows']=[
    array_replace($portfolio['rows'][0],['dossier'=>$shortfallDossier,'plan'=>$shortfallPlan,'settings'=>$shortfallDossier['settings']]),
    array_replace($portfolio['rows'][1],['dossier'=>$secondShortfall,'plan'=>$secondShortfallPlan,'settings'=>$secondShortfall['settings']]),
];
$shortfallPortfolioBefore=serialize($shortfallPortfolio);$shortfallPortfolioPdf=OfficeMaintenanceReport::portfolioPdf($shortfallPortfolio);
$check(substr_count($shortfallPortfolioPdf,$fundingMessage)===2&&str_contains($shortfallPortfolioPdf,iconv('UTF-8','Windows-1252','Betrokken jaren: 2029–2041.'))&&str_contains($shortfallPortfolioPdf,iconv('UTF-8','Windows-1252','Betrokken jaren: 2032–2041.')),'Portfolio groups funding warnings independently for each building and preserves its own years.');
$check(serialize($shortfallPortfolio)===$shortfallPortfolioBefore,'Portfolio presentation never merges or mutates underlying building warnings.');
$shortfallPortfolioPeriod=OfficeMaintenanceReport::portfolioPdf([...$shortfallPortfolio,'year_from'=>2030,'year_to'=>2034]);
$check(!str_contains($shortfallPortfolioPeriod,$fundingMessage)&&str_contains($shortfallPortfolioPeriod,'Fondsweergave'),'Portfolio time selection still omits whole-building fund warnings before grouping.');

if(isset($argv[1])&&$argv[1]==='--fixture'){$dir=$argv[2]??sys_get_temp_dir();if(!is_dir($dir))mkdir($dir,0770,true);file_put_contents($dir.'/maintenance-report.pdf',$pdf);file_put_contents($dir.'/maintenance-report.html',$html);$context['tab']='overview';$context['edit']='';file_put_contents($dir.'/maintenance-workbench.html',OfficeMaintenanceView::render($context));file_put_contents($dir.'/maintenance-report-long.pdf',$longPdf);file_put_contents($dir.'/maintenance-portfolio.pdf',$portfolioPdf);file_put_contents($dir.'/maintenance-owner.pdf',$ownerPdf);file_put_contents($dir.'/maintenance-matrix-long.pdf',$matrixLongPdf);file_put_contents($dir.'/maintenance-portfolio-matrix.html',$portfolioMatrixHtml);file_put_contents($dir.'/maintenance-report-selected-period.pdf',$chosenPdf);file_put_contents($dir.'/maintenance-report-selected-period.html',$chosenHtml);file_put_contents($dir.'/maintenance-planning-selected-period.html',$chosenView);file_put_contents($dir.'/maintenance-portfolio-selected-period.pdf',$portfolioChosenPdf);file_put_contents($dir.'/maintenance-report-photo.pdf',$photoPdf);file_put_contents($dir.'/maintenance-report-photo.html',$photoHtml);file_put_contents($dir.'/maintenance-report-photo-long.pdf',$photoLongPdf);foreach($periodPdfs as $horizon=>$periodPdf)file_put_contents($dir.'/maintenance-report-'.$horizon.'-years.pdf',$periodPdf);}
if(isset($dir)){file_put_contents($dir.'/maintenance-portfolio-unknown-period.pdf',$portfolioUnknownPdf);file_put_contents($dir.'/maintenance-portfolio-partial-coverage.pdf',$portfolioMixedPdf);file_put_contents($dir.'/maintenance-report-factors.pdf',$factorPdf);file_put_contents($dir.'/maintenance-report-factors.html',$factorHtml);file_put_contents($dir.'/maintenance-report-funding-shortfall.pdf',$shortfallPdf);file_put_contents($dir.'/maintenance-report-funding-shortfall.html',$shortfallHtml);file_put_contents($dir.'/maintenance-portfolio-funding-shortfall.pdf',$shortfallPortfolioPdf);}
// Real page references, including landscape year matrices; no unresolved placeholders.
$assertContents=static function(string $bytes,array $plan)use($check):void{
    preg_match('~/Type /Pages /Kids \[(.*?)\] /Count ([0-9]+)~s',$bytes,$tree);
    preg_match_all('~([0-9]+) 0 R~',$tree[1]??'',$kids);
    $streams=[];
    foreach($kids[1]??[] as $page){
        preg_match('~(?:^|\n)'.preg_quote($page,'~').' 0 obj\n<< /Type /Page .*?/Contents ([0-9]+) 0 R >>~s',$bytes,$object);
        $check(isset($object[1]),'Page stream identity present.');
        preg_match('~(?:^|\n)'.preg_quote($object[1],'~').' 0 obj\n<< /Length ([0-9]+) >>\nstream\n~',$bytes,$header,PREG_OFFSET_CAPTURE);
        $check(isset($header[0],$header[1]),'Page stream length present.');
        $streams[]=substr($bytes,$header[0][1]+strlen($header[0][0]),(int)$header[1][0]);
    }
    $toc=null;foreach($streams as $stream)if(str_contains($stream,'Paginanummers volgen de werkelijke rapportopmaak')){$toc=$stream;break;}
    $check($toc!==null&&!str_contains($toc,'(000000) Tj'),'Page references resolved in actual content stream.');
    $headings=['management'=>'01 / Managementsamenvatting en','condition'=>'02 / Conditie en inspectiedekking','defects'=>'03 / Gebrekenregistratie',
        'scenarios'=>'04 / Scenariovergelijking','planning'=>'05 / Maatregelen en jaarplanning','allocation'=>'06 / Verdeelsleutels en kostendragers',
        'fund'=>'07 / Kapitalisatie en reservefonds','factors'=>'Raming / Factoren en opbouw','subsidies'=>'DMJOP / RVO-subsidies en netto investering',
        'energy'=>'DMJOP / Verduurzaming en afschrijving','sources'=>'/ Uitgangspunten en herleidbaarheid'];
    $previous=0;
    foreach(OfficeMaintenanceReport::sections($plan) as $key=>$label){
        $encoded=iconv('UTF-8','Windows-1252//TRANSLIT',$label);
        preg_match('~\('.preg_quote($encoded,'~').'\) Tj ET\n[^\n]*522\.00 [0-9.]+ Tm \(([0-9]+)\) Tj ET~',$toc??'',$m);
        $page=(int)($m[1]??0);
        $check($page>$previous&&isset($streams[$page-1])&&str_contains($streams[$page-1],$headings[$key]),'Correct actual PDF target: '.$key);
        $previous=$page;
    }
};
$assertContents($pdf,$snapshot['plan']);
$assertContents($partialPdf,$partial['plan']);
$check(str_contains($html,'aria-label="Inhoudsopgave"')&&str_contains($html,'Managementsamenvatting')&&str_contains($html,'geen afzonderlijke externe vrijgave'),'Report navigation and approval distinction visible.');
foreach(OfficeMaintenanceReport::sections($snapshot['plan']) as $key=>$label)$check(str_contains($html,'href="#mjop-report-'.$key.'"')&&substr_count($html,'id="mjop-report-'.$key.'"')===1,'HTML contents link has one actual target: '.$key);
$check(!str_contains($partialHtml,'href="#mjop-report-fund"'),'Partial report does not advertise an absent fund chapter.');
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceActions.php';
$dm=$d;
$profile=\Brebo\Office\Maintenance\OfficeMaintenancePolicy::example();$profile['name']='CI DMJOP';$profile['plan_type']='dmjop';
$dm=\Brebo\Office\Maintenance\OfficeMaintenanceActions::apply($dm,['action'=>'save_policy','entity'=>$profile]);
$hash=\Brebo\Office\Maintenance\OfficeMaintenanceDmjop::sourceHash($dm,'duurzaam');
$dm=\Brebo\Office\Maintenance\OfficeMaintenanceActions::apply($dm,['action'=>'save_dmjop_energy','entity'=>[
    'scenario_id'=>'duurzaam','source_hash'=>$hash,'baseline_year'=>2026,'model_year'=>2028,'baseline_kwh'=>100000,'modeled_kwh'=>88000,
    'baseline_source'=>'CI nulmeting','model_source'=>'CI model','boundary'=>'Zelfde gebouwgrens','method'=>'CI gecombineerd model',
    'interaction'=>'Samen gemodelleerd','uncertainty_percent'=>'3.25']]);
$dmSnapshot=array_replace($snapshot,['dossier'=>$dm,'scenario_id'=>'duurzaam','plan'=>OfficeMaintenancePlan::build($dm,'duurzaam'),'comparison'=>OfficeMaintenancePlan::compare($dm)]);
$dmSnapshot['narrative']=OfficeMaintenanceReport::narrative($dmSnapshot);
$dmHtml=OfficeMaintenanceReport::html($dmSnapshot);$dmPdf=OfficeMaintenanceReport::pdf($dmSnapshot);
$check(str_contains($dmHtml,'mjop-energy-chart')&&str_contains($dmHtml,'88,00 %')&&str_contains($dmHtml,'href="#mjop-report-subsidies"'),'DMJOP chart and conditional sections use recorded evidence.');
$check(str_contains($dmPdf,'88,00 %')&&str_contains($dmPdf,'DUURZAAM MEERJARENONDERHOUD'),'PDF shows the combined energy result and DMJOP identity.');
$assertContents($dmPdf,$dmSnapshot['plan']);
$check(!str_contains(OfficeMaintenanceReport::energyChart(['energy'=>['status'=>'stale']]),'<svg'),'Stale energy is unknown, not zero.');
if(isset($dir)){file_put_contents($dir.'/maintenance-report-dmjop.pdf',$dmPdf);file_put_contents($dir.'/maintenance-report-dmjop.html',$dmHtml);}
// Approval controls use the central form, and never turn building readers into editors.
$approvalContext=array_replace($context,[
    'tab'=>'reports','can_manage'=>false,'csrf'=>str_repeat('c',64),'approval_enabled'=>true,
    'approval_context'=>['report'=>'MJOP-20261212-'.str_repeat('a',16),'revision'=>7,'current'=>true,'author'=>'1',
        'pdf_hash'=>str_repeat('b',64),'snapshot_hash'=>str_repeat('d',64),
        'approval'=>['status'=>'submitted','revision'=>7,'submitted_by'=>'1','expected_snapshot_hash'=>str_repeat('d',64)],
        'permissions'=>['submit'=>false,'review'=>true]],
]);
$approvalPage=OfficeMaintenanceView::render($approvalContext);
$check(str_contains($approvalPage,'Onafhankelijke rapportgoedkeuring')&&str_contains($approvalPage,'Exacte PDF openen')&&str_contains($approvalPage,'value="approve"'),'Report reader with central review grant receives review panel.');
$check(str_contains($approvalPage,'name="snapshot_hash"')&&str_contains($approvalPage,'approval_report=')&&!str_contains($approvalPage,'value="issue_report"'),'Review form binds immutable identity and does not expose maintenance writes.');
$approvalContext['approval_context']['permissions']=['submit'=>false,'review'=>false];
$check(!str_contains(OfficeMaintenanceView::render($approvalContext),'value="approve"'),'Reader without review permission receives no approval action.');
$approvalContext['approval_context']['approval']['status']='approved';
$approvalContext['approval_context']['permissions']=['issue'=>true,'issuance_enabled'=>true];
$approvalContext['can_manage']=true;
$check(str_contains(OfficeMaintenanceView::render($approvalContext),'Definitief uitgeven'),'Approved building report exposes central issue action only with grant and flag.');
$approvalContext['approval_context']['permissions']['issuance_enabled']=false;
$check(!str_contains(OfficeMaintenanceView::render($approvalContext),'value="issue"'),'Building issuance feature gate hides action.');
$approvalContext['approval_context']['approval']['status']='issued';
$approvalContext['approval_context']['approval']['report_number']='R2026-000001';
$approvalContext['approval_context']['mail']=['enabled'=>true,'mailboxes'=>[['id'=>1,'address'=>'office@example.test','label'=>'Office']],
    'history'=>[['id'=>2,'recipient'=>'client@example.test','subject'=>'CI','status'=>'unknown','updated_at'=>'2026-12-12 02:00:00','transport_reference'=>null]]];
$mailPage=OfficeMaintenanceView::render($approvalContext);
$check(str_contains($mailPage,'name="confirm_recipient"')&&str_contains($mailPage,'name="confirm_send"')&&str_contains($mailPage,'R2026-000001.pdf'),'Issued report mail binds identity and explicitly confirms recipient.');
$check(str_contains($mailPage,'Uitkomst onbekend')&&!str_contains($mailPage,'value="issue"'),'Unknown mail status is separate from definitive issuance.');
$approvalContext['approval_context']['current']=false;
$check(!str_contains(OfficeMaintenanceView::render($approvalContext),'name="confirm_send"'),'Historical source cannot expose send form.');
echo "OfficeMaintenanceReportTest PASS ($count checks)\n";
