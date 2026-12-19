<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceAdvice.php';
use Brebo\Office\Maintenance\OfficeMaintenanceAdvice;

$d=['settings'=>['start_year'=>2027,'horizon'=>30,'price_year'=>2026],
'elements'=>[['id'=>'a','name'=>'CI kozijn','classification'=>'31','condition_verified'=>true,'condition_score'=>4]],
'defects'=>[['id'=>'b','element_id'=>'a','code'=>'CI-VERF','risk'=>'high','latest_year'=>2030]]];
$r=['schema'=>'mjop_advice_v1','classification'=>'31','material'=>'Hout (fictief)','description'=>'CI herstel','kind'=>'herstel','defect_code'=>'CI-VERF','cycle_years'=>6,'cycle_basis'=>'maintenance','building_year_fallback'=>false,'unit'=>'m2','unit_cost_cents'=>12345,'price_year'=>2026,'price_kind'=>'estimate'];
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
$draft=OfficeMaintenanceAdvice::draftFields($preview($d,$s,$q),2027,2026);
$check($draft['description']==='CI herstel'&&$draft['unit']==='m2'&&$draft['cycle_years']===6&&$draft['first_year']===2030&&$draft['latest_year']===2030,'New draft copies only validated advice fields.');
$check($draft['unit_cost_euros']==='123.45'&&$draft['quantity']===''&&$draft['vat_percent']==='','Exact source cents retained; quantity and tax require input.');
$check(str_contains($draft['source'],$s['sha256'])&&str_contains($draft['notes'],$s['source']),'Draft preserves knowledge identity and reference.');
$unknown=OfficeMaintenanceAdvice::draftFields($preview($noDate,$source(array_replace($r,['unit_cost_cents'=>null,'price_year'=>null])),array_replace($q,['advice_year'=>'','advice_basis'=>''])),2027,2026);
$check($unknown['first_year']===''&&$unknown['unit_cost_euros']===''&&$unknown['source']==='','Missing date and price stay blank, never zero or default plan year.');
$late=OfficeMaintenanceAdvice::draftFields($preview($overdue,$s,$q),2027,2026);
$check($late['first_year']===''&&$late['latest_year']===2024&&str_contains($late['notes'],'2024'),'Overdue advice remains visible but not silently scheduled.');
$reject(fn()=>OfficeMaintenanceAdvice::draftFields($preview($d,$s,[]),2027,2026),'Uncalculated proposal cannot populate a draft.');
$check($d===$before,'Draft transfer leaves original dossier untouched.');
foreach(['cost','offer','actual'] as $kind){
    $historical=$preview($d,$source(array_replace($r,['price_kind'=>$kind])),$q);
    $check($historical['unit_cost_cents']===null && OfficeMaintenanceAdvice::draftFields($historical,2027,2026)['unit_cost_euros']==='', 'Historical price is not a maintenance estimate: '.$kind);
}
$check($preview($d,$source(array_replace($r,['price_kind'=>'estimate'])),$q)['unit_cost_cents']===12345,'Explicit approved maintenance estimate remains usable.');
$legacy=$r;unset($legacy['price_kind']);
$legacyAdvice=$preview($d,$source($legacy),$q);
$check($legacyAdvice['unit_cost_cents']===null && OfficeMaintenanceAdvice::draftFields($legacyAdvice,2027,2026)['unit_cost_euros']==='', 'Legacy untyped price remains visible only as source evidence.');
$check(in_array('Oude bronprijs heeft geen herkomstclassificatie en wordt daarom niet als onderhoudsraming overgenomen.',$legacyAdvice['warnings'],true),'Legacy untyped price explains why it is excluded.');
$check($preview($d,$source(array_replace($r,['price_kind'=>'estimate','price_year'=>2025])),$q)['unit_cost_cents']===null,'Typed maintenance estimate must match exact dossier price year.');
$reject(fn()=>OfficeMaintenanceAdvice::rule($source(array_replace($r,['price_kind'=>'invalid']))),'Unknown price kind rejected.');
$reject(fn()=>OfficeMaintenanceAdvice::rule($source(array_replace($r,['price_kind'=>'actual','unit_cost_cents'=>null,'price_year'=>null]))),'Price kind without amount rejected.');
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceRuleInput.php';
$input=['title'=>'CI prijs','source'=>'CI bron','classification'=>'31','material'=>'Hout','description'=>'CI herstel','unit'=>'m2','kind'=>'herstel','defect_code'=>'CI-VERF','cycle_years'=>'6','cycle_basis'=>'maintenance','building_year_fallback'=>'0','unit_cost_euros'=>'123.45','price_year'=>'2026','price_kind'=>'offer'];
$encoded=\Brebo\Office\Maintenance\OfficeMaintenanceRuleInput::encode($input);
$fields=\Brebo\Office\Maintenance\OfficeMaintenanceRuleInput::fromRevision(['domain_code'=>'inspection','title'=>$encoded['title'],'source_reference'=>$encoded['source'],'content'=>$encoded['content']]);
$check($fields!==null && $fields['price_kind']==='offer' && $fields['unit_cost_euros']==='123,45','Price kind round-trips through revision form.');
foreach([['price_kind'=>''],['price_kind'=>'invented'],['unit_cost_euros'=>'','price_year'=>'']] as $invalid){
    $rejected=false;
    try{\Brebo\Office\Maintenance\OfficeMaintenanceRuleInput::encode(array_replace($input,$invalid));}catch(\InvalidArgumentException $e){$rejected=true;}
    $check($rejected,'Inconsistent price kind input rejected.');
}
$withoutKind=$input;unset($withoutKind['price_kind']);
$rejected=false;
try{\Brebo\Office\Maintenance\OfficeMaintenanceRuleInput::encode($withoutKind);}catch(\InvalidArgumentException $e){$rejected=true;}
$check($rejected,'Omitted price kind cannot bypass validation.');
echo "MJOP_SOURCE_BACKED_ADVICE_PASS checks=$n\n";
