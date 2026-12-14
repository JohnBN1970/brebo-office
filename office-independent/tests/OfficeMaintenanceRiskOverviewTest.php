<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceRiskOverview.php';
use Brebo\Office\Maintenance\OfficeMaintenanceRiskOverview;
$n=0;$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
$d=['elements'=>[
    ['id'=>'e1','code'=>'CI-1','name'=>'CI part','condition_score'=>4,'condition_verified'=>true],
    ['id'=>'e2','code'=>'CI-2','name'=>'CI second','condition_score'=>1,'condition_verified'=>false],
    ['id'=>'e3','code'=>'CI-3','name'=>'CI third','condition_score'=>2,'condition_verified'=>true]],
    'defects'=>[
        ['id'=>'d1','element_id'=>'e1','description'=>'CI low','risk'=>'low','latest_year'=>2027],
        ['id'=>'d2','element_id'=>'e1','description'=>'CI high','risk'=>'high','latest_year'=>2029],
        ['id'=>'d3','element_id'=>'e2','description'=>'CI critical','risk'=>'critical','latest_year'=>null],
        ['id'=>'d4','element_id'=>'e2','description'=>'CI high earlier','risk'=>'high','latest_year'=>2028]],
    'measures'=>[['defect_id'=>'d2'],['defect_id'=>'d2'],['defect_id'=>null]]];
$before=$d;$v=OfficeMaintenanceRiskOverview::build($d);
$check($d===$before,'Projection cannot change plan or inspection');
$check($v['matrix'][4]['high']===1&&$v['matrix'][4]['low']===0,'One element at highest recorded risk');
$check($v['matrix']['unknown']['critical']===1&&$v['matrix'][1]['critical']===0,'Unconfirmed condition is not scored');
$check($v['matrix'][2]['unknown']===1&&$v['matrix'][2]['low']===0,'Missing defect risk is unknown');
$check(array_sum(array_map('array_sum',$v['matrix']))===3,'Matrix counts each element once');
$check(array_column($v['priorities'],'defect_id')===['d3','d4','d2','d1'],'Risk order then explicit earliest year');
$check($v['priorities'][0]['latest_year']===null&&!$v['priorities'][0]['has_measure']&&$v['priorities'][2]['has_measure'],'Unknown deadline and linkage stay separate');
echo "OFFICE_MJOP_RISK_OVERVIEW_PASS checks=$n\n";
