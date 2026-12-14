<?php
declare(strict_types=1);
require_once __DIR__.'/../src/WorkingBudget/MaterialIdentityReadModel.php';
use Brebo\Office\WorkingBudget\MaterialIdentityReadModel;
$expect=static function(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);};
$expect(MaterialIdentityReadModel::exactMilli('1.2340')===1234,'Representable decimal is exact');
$expect(MaterialIdentityReadModel::exactMilli('1.2345')===null,'Fourth decimal never rounded or truncated');
$expect(MaterialIdentityReadModel::exactMilli('0.0000')===0&&MaterialIdentityReadModel::exactMilli('2')===2000,'Zero and legacy integers retained');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_calc_work_budget_lines(id INTEGER,baseline_id INTEGER,source_line_id TEXT,cost_type TEXT,quantity INTEGER,quantity_decimal TEXT,budget_cents INTEGER,activity_ref TEXT)');
$db->exec('CREATE TABLE office_work_budget_material_identity(baseline_line_id INTEGER,article_code TEXT,specification TEXT,unit TEXT,building_id INTEGER,zone_id INTEGER)');
$db->exec("INSERT INTO office_calc_work_budget_lines VALUES(1,1,'one','material',1,'1.2340',123,NULL),(2,1,'two','material',1,'1.2345',124,NULL),(3,1,'old','material',2,NULL,200,NULL)");
$db->exec("INSERT INTO office_work_budget_material_identity VALUES(1,'A','Specification','m',NULL,NULL),(2,'B','Specification','m',NULL,NULL),(3,'C','Specification','st',NULL,NULL)");
$result=(new MaterialIdentityReadModel($db))->forBaseline(1);$groups=array_column($result['groups'],null,'article_code');
$expect($groups['A']['quantity_milli']===1234&&$groups['C']['quantity_milli']===2000,'Reader uses v2 decimal, retaining legacy values');
$expect(!isset($groups['B'])&&count($result['unmatched'])===1&&$result['unmatched'][0]['reason']==='quantity_precision_not_supported'
    &&$result['unmatched'][0]['allocation']['quantity_decimal']==='1.2345'&&$result['unmatched'][0]['allocation']['quantity_milli']===null,'Unrepresentable quantity retained explicitly outside milli procurement');
echo "OFFICE_CALC_MATERIAL_QUANTITY_PRECISION=PASS\n";
