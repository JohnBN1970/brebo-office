<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceAdvice.php';
use Brebo\Office\Maintenance\OfficeMaintenanceAdvice;

$d=['settings'=>['start_year'=>2027,'horizon'=>30,'price_year'=>2026],
'elements'=>[['id'=>'a','name'=>'CI kozijn','classification'=>'31','condition_verified'=>true,'condition_score'=>4]],
'defects'=>[['id'=>'b','element_id'=>'a','code'=>'CI-VERF','risk'=>'high','latest_year'=>2030]]];
$r=['schema'=>'mjop_advice_v1','classification'=>'31','material'=>'Hout (fictief)','description'=>'CI herstel','kind'=>'herstel','defect_code'=>'CI-VERF','cycle_years'=>6,'cycle_basis'=>'maintenance','building_year_fallback'=>false,'unit'=>'m2','unit_cost_cents'=>12345,'price_year'=>2026];
$source=static fn(array $rule):array=>['content'=>json_encode($rule,JSON_THROW_ON_ERROR),'id'=>str_repeat('a',32),'revision'=>1,'sha256'=>hash('sha256',json_encode($rule,JSON_THROW_ON_ERROR)),'source'=>'Fictieve bron, geen norm'];
$q=['advice_preview'=>'1','advice_material_confirm'=>'1','advice_basis'=>'maintenance','advice_year'=>'2025'];
$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
$reject=static function(callable $fn,string $label)use($check):void{try{$fn();}catch(DomainException $e){$check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);};
$preview=static fn(array $d,array $s,array $q):array=>OfficeMaintenanceAdvice::preview($d,$s,'new-measure-for-defect:b',$q,2026);
$before=$d;$s=$source($r);
$a=$preview($d,$s,$q);
$check($a['recommended_year']===2030&&$a['cycle_due']===2031&&$a['technical_latest']===2030,'Technical limit wins over cycle.');
$check($a['unit_cost_cents']===12345&&$a['condition']===4&&$a['source']['sha256']===$s['sha256'],'Exact approved price and provenance.');
$check($d===$before,'Preview does not mutate dossier.');
$check(!$preview($d,$s,[])['calculated'],'No unconfirmed advice.');
$reject(fn()=>$preview($d,$s,array_replace($q,['advice_material_confirm'=>'0'])),'Applicability confirmation required.');
$reject(fn()=>$preview($d,$s,array_replace($q,['advice_year'=>'2027'])),'Future reference year rejected.');
$reject(fn()=>$preview($d,$s,array_replace($q,['advice_basis'=>'building'])),'Building year cannot silently replace maintenance history.');
$critical=$d;$critical['defects'][0]['risk']='critical';$check($preview($critical,$s,$q)['recommended_year']===2026,'Critical risk not postponed until plan start.');
$overdue=$d;$overdue['defects'][0]['latest_year']=2024;$check($preview($overdue,$s,$q)['recommended_year']===2024,'Past technical deadline remains visible.');
$noDate=$d;$noDate['defects'][0]['latest_year']=null;$noDate['elements'][0]['condition_verified']=false;
$a=$preview($noDate,$s,array_replace($q,['advice_year'=>'','advice_basis'=>'']));
$check($a['recommended_year']===null&&$a['condition']===null,'Unknown dates and condition are not invented.');
$check($preview($d,$source(array_replace($r,['price_year'=>2025])),$q)['unit_cost_cents']===null,'Stale price is not inflated or reused.');
$check($preview($d,$source(array_replace($r,['unit_cost_cents'=>null,'price_year'=>null])),$q)['unit_cost_cents']===null,'Missing price is not zero.');
$check(!$preview($d,$source(array_replace($r,['classification'=>'47'])),$q)['available'],'Classification mismatch.');
$check(!$preview($d,$source(array_replace($r,['defect_code'=>'OTHER'])),$q)['available'],'Defect mismatch.');
$check(!$preview($d,array_replace($s,['content'=>'Free text']),$q)['available'],'Unstructured knowledge is not a rule.');
$reject(fn()=>$preview($d,$source(array_replace($r,['cycle_years'=>'6'])),$q),'Unvalidated cycle rejected.');
$reject(fn()=>OfficeMaintenanceAdvice::preview($d,$s,'new-measure-for-defect:missing',$q,2026),'Unknown defect rejected.');
$check($preview($d,$source(array_replace($r,['building_year_fallback'=>true])) ,array_replace($q,['advice_basis'=>'building']))['reference_basis']==='building','Explicit permitted building-year fallback.');
echo "MJOP_SOURCE_BACKED_ADVICE_PASS checks=$n\n";
