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
if (!str_contains(OfficeEngineeringDashboardView::render([]),'Geen engineeringmemo')) {
 throw new RuntimeException('Empty dashboard regression');
}
echo "Engineering dashboard rendering PASS\n";
