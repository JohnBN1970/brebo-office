<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringBuildingScope.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringDraftFormView.php';
use Brebo\Office\Engineering\OfficeEngineeringReview;
use Brebo\Office\Engineering\OfficeEngineeringBuildingScope;
use Brebo\Office\Engineering\OfficeEngineeringDraftFormView;

try {
 OfficeEngineeringReview::draft(['deal_id'=>10], [['discipline'=>'glas','question'=>'Welke glasopbouw?','source_ref'=>'plan:A']]);
 throw new RuntimeException('Draft without building accepted');
} catch (InvalidArgumentException $e) {
 if ($e->getMessage()!=='Engineering vereist een expliciet gebouw') throw $e;
}
$scope=OfficeEngineeringBuildingScope::requireBuilding(['building_id'=>8,'deal_id'=>10]);
if ($scope['building_id']!==8 || $scope['deal_id']!==10) throw new RuntimeException('Building scope lost');
$csrf=str_repeat('a',64);
$html=OfficeEngineeringDraftFormView::render(9,$csrf,'/projecten/detail?id=9',[
 ['id'=>8,'name'=>'Gebouw A'],
 ['id'=>12,'name'=>'Gebouw B'],
]);
if (!str_contains($html,'engineering_building_id') || !str_contains($html,'Gebouw B')
    || !str_contains($html,'name="csrf"')) {
 throw new RuntimeException('Building selection or CSRF missing');
}
$empty=OfficeEngineeringDraftFormView::render(9,$csrf,'/projecten/detail?id=9',[]);
if (!str_contains($empty,'Koppel eerst een gebouw')) throw new RuntimeException('Empty building scope must block form');
echo "Engineering building ownership PASS\n";
