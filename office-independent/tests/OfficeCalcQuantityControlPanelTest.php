<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcQuantityControl.php';
use Brebo\Office\Calculation\OfficeCalcQuantityControl;
$sourceLine = ['building_id'=>1,'building_name'=>'<script>bad()</script>','housing_type_id'=>10,'housing_type_name'=>'Type A','mark'=>'Aa','unit'=>'st','quantity'=>'16.0000',
    'source_ref'=>'office:building-element:1@1','element_id'=>1,'revision'=>1,'basis'=>'scope_total','measurement_source_reference'=>'Staat "B"'];
$typedQuantitySource = ['context'=>['kind'=>'deal'],'source_hash'=>str_repeat('a',64),'notices'=>['Broncontrole'],
    'buildings'=>[['building_id'=>1,'name'=>'<script>bad()</script>','count_status'=>'verified','concrete_dwelling_count'=>1,'untyped_dwelling_count'=>0,
        'housing_types'=>[['id'=>10,'code'=>'A','name'=>'Type A','concrete_dwelling_count'=>1]],'dwellings'=>[['id'=>1,'code'=>'A01','housing_type_id'=>10]]]],'lines'=>[$sourceLine]];
$recipeGroups = [['instance_id'=>'mount','quantity'=>'17','source'=>['id'=>1,'building_id'=>1,'housing_type_id'=>10,'unit'=>'st','revision'=>1]]];
$quantityRequestValues = [OfficeCalcQuantityControl::key($sourceLine)=>'15'];
$quantityRequestReference = 'Aanvraag B';
$quantityControlComparison = OfficeCalcQuantityControl::compare(OfficeCalcQuantityControl::submissionRows([$sourceLine], $quantityRequestValues), [$sourceLine]);
$workbenchUrl = '/office-test/calculatie'; $draft = 1; $csrf = 'test-token';
ob_start(); require __DIR__.'/../public/office-calc-quantity-control-panel.php'; $html = ob_get_clean();
foreach (['quantity_control','quantity_source_hash','Aanvraag vergelijken','1.0000','17.0000','Concrete woningen','A01','Staat &quot;B&quot;','Herkomst en hoeveelheidsbasis'] as $text)
    if (!str_contains($html, $text)) throw new RuntimeException('Quantity panel missing '.$text);
if (str_contains($html, '<script>') || !str_contains($html, '&lt;script&gt;bad()&lt;/script&gt;')) throw new RuntimeException('Source labels must be escaped');
echo "OFFICE_CALC_QUANTITY_CONTROL_PANEL_PASS\n";
