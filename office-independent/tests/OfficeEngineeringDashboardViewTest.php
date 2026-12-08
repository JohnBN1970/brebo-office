<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringDashboardView.php';
use Brebo\Office\Engineering\OfficeEngineeringDashboardView;
$html=OfficeEngineeringDashboardView::render([
 ['id'=>11,'project_id'=>7,'building_id'=>2,'revision'=>1,
  'status'=>'<script>alert(1)</script>','updated_at'=>'2026-12-08'],
]);
if (!str_contains($html,'Engineeringcontrole')
 || str_contains($html,'<script>')
 || !str_contains($html,'&lt;script&gt;')) {
 throw new RuntimeException('Dashboard escaping regression');
}
$detailsHtml=OfficeEngineeringDashboardView::render([['id'=>11,'project_id'=>7,'building_id'=>2,'status'=>'draft']], [11=>[['discipline'=>'bouwkundig','question'=>'<script>test</script>','source_ref'=>'test:1','building_part_ref'=>null,'status'=>'open']]]);
if (!str_contains($detailsHtml,'<details>') || !str_contains($detailsHtml,'&lt;script&gt;test&lt;/script&gt;') || str_contains($detailsHtml,'<script>') || !str_contains($detailsHtml,'Niet opgegeven')) {
 throw new RuntimeException('Engineering memo detail rendering regression');
}
$historyHtml=OfficeEngineeringDashboardView::render([['id'=>11]], [], [11=>[['event_type'=>'<script>audit</script>','actor_operator_id'=>'202','source_ref'=>'test:2','created_at'=>'2026-12-08']]]);
if (!str_contains($historyHtml,'Wijzigingshistorie bekijken') || !str_contains($historyHtml,'&lt;script&gt;audit&lt;/script&gt;') || str_contains($historyHtml,'<script>')) {
 throw new RuntimeException('Engineering audit history escaping regression');
}
if (!str_contains(OfficeEngineeringDashboardView::render([]),'Geen engineeringmemo')) {
 throw new RuntimeException('Empty dashboard regression');
}
echo "Engineering dashboard rendering PASS\n";
