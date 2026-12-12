<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceReferenceLibrary.php';
use Brebo\Office\Maintenance\OfficeMaintenanceReferenceLibrary as Library;

$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
$deny=static function(callable $fn,string $label)use($check):void{try{$fn();}catch(DomainException|JsonException $e){$check(true,$label);return;}throw new RuntimeException($label);};
$parts=['A1'=>'BuildingPartCodeLibraryItem','A2'=>'Code','B2'=>'Description:nl','F2'=>'DefectLibraryCategoryCodes',
    'A3'=>'0012','B3'=>'Fictief onderdeel <script>','F3'=>'["X.1"]','A4'=>'3456','B4'=>'Ander onderdeel','F4'=>'["X.2"]','A5'=>'0099','B5'=>'Zonder categorie'];
$defects=['A1'=>'Category','F1'=>'Defect','A2'=>'Code','B2'=>'Description:nl','F2'=>'Code','G2'=>'Description:nl','O2'=>'Severity','P2'=>'Intensity','Q2'=>'ExtentPercentage',
    'A3'=>'X.1','B3'=>'Fictieve categorie','F3'=>'CI-D1','G3'=>'Fictieve waarneming','O3'=>'2',
    'F4'=>'CI-D2','G4'=>'Tweede gebrek','P4'=>'3','Q4'=>'0.09',
    'A5'=>'X.2','B5'=>'Andere categorie','F5'=>'CI-D3','G5'=>'Onverwant gebrek','O5'=>'1'];
$activities=['A1'=>'Activity','A2'=>'BuildingPartCode','B2'=>'Code','C2'=>'Description:nl','G2'=>'Cycle','H2'=>'Unit','I2'=>'Rate','J2'=>'VATRate',
    'A3'=>'00.12','B3'=>'CI-A1','C3'=>'Fictief onderhoud','G3'=>'6','H3'=>'m2','I3'=>'12.34','J3'=>'3',
    'A4'=>'12','B4'=>'CI-A2','C4'=>'Fictieve andere activiteit','I4'=>'0','J4'=>'2',
    'A5'=>'34.56','B5'=>'CI-A3','C5'=>'Fictieve cyclus onbekend','H5'=>'st','I5'=>'10','J5'=>'1'];
$books=['parts'=>$parts,'defects'=>$defects,'activities'=>$activities];$hashes=['parts'=>str_repeat('a',64),'defects'=>str_repeat('b',64),'activities'=>str_repeat('c',64)];
$catalogue=Library::compile($books,$hashes);
$check($catalogue['counts']===['parts'=>3,'defects'=>3,'activities'=>3,'categories'=>2,'matched_activities'=>2,'unmatched_activities'=>1],'Source counts and exact codes only');
$check(isset($catalogue['parts']['0012'])&&$catalogue['parts']['0012']['code']==='0012','Leading zero preserved');
$check($catalogue['defects']['CI-D2']['category']==='X.1'&&$catalogue['defects']['CI-D2']['severity']===null&&$catalogue['defects']['CI-D2']['extent_raw']==='0.09','Category carry forward and unknown source data');
$check($catalogue['activities']['CI-A2']['matched_part']===null&&$catalogue['activities']['CI-A2']['cycle']===null,'No guessed prefix or missing cycle');
$dossier=['elements'=>[['id'=>'element-a','classification'=>'0012'],['id'=>'element-b','classification'=>'3456']],'defects'=>[['id'=>'local-defect','element_id'=>'element-a']]];
$building=Library::workspace($catalogue,$dossier,'inspection',['reference_pick'=>'0012']);
$check($building['draft']['classification']==='0012'&&$building['draft']['name']==='Fictief onderdeel <script>'&&!isset($building['draft']['code'],$building['draft']['condition_score'],$building['draft']['norm_reference']),'Physical instance and confirmed condition not invented');
$check(str_contains($building['draft']['remarks'],$hashes['parts']),'Full source provenance');
$defect=Library::workspace($catalogue,$dossier,'defects',['reference_element'=>'element-a','reference_pick'=>'CI-D2']);
$check($defect['matching']===2&&$defect['draft']['element_id']==='element-a'&&$defect['draft']['severity']===''&&$defect['draft']['risk']===''&&$defect['draft']['extent_percent']==='','Filtered defects without automatic inspection judgments');
$deny(fn()=>Library::workspace($catalogue,$dossier,'defects',['reference_element'=>'element-a','reference_pick'=>'CI-D3']),'Reject unrelated defect');
$deny(fn()=>Library::workspace($catalogue,$dossier,'defects',['reference_element'=>'another-building','reference_pick'=>'CI-D1']),'Reject foreign physical element');
$measure=Library::workspace($catalogue,$dossier,'measures',['reference_element'=>'element-a','reference_pick'=>'CI-A1']);
$check($measure['matching']===1&&$measure['draft']['cycle_years']===6&&$measure['draft']['unit_cost_euros']===''&&$measure['draft']['vat_percent']===''&&$measure['draft']['first_year']==='','Exact cycle suggestion only; no cost, VAT or year inference');
$deny(fn()=>Library::workspace($catalogue,$dossier,'measures',['reference_element'=>'element-a','reference_pick'=>'CI-A2']),'No unreviewed activity mapping');
$linked=Library::workspace($catalogue,$dossier,'measures',['reference_element'=>'element-a','reference_defect'=>'local-defect','reference_pick'=>'CI-A1']);
$check($linked['draft']['defect_id']==='local-defect','Retain chosen physical defect in activity concept');
$deny(fn()=>Library::workspace($catalogue,$dossier,'measures',['reference_element'=>'element-b','reference_defect'=>'local-defect']),'Reject defect of another physical element');
$manual=Library::workspace($catalogue,$dossier,'measures',['reference_element'=>'element-a','reference_q'=>'CI-A2','reference_manual'=>'1','reference_pick'=>'CI-A2']);
$check($manual['selected']['manual']===true&&str_contains($manual['draft']['notes'],'Handmatige bronkeuze')&&$manual['draft']['cycle_years']==='','Explicit manual source reference only');
$deny(fn()=>Library::compile(array_replace($books,['parts'=>array_replace($parts,['F3'=>'["UNKNOWN"]'])]),$hashes),'Reject unresolved category reference');
$deny(fn()=>Library::compile(array_replace($books,['defects'=>array_replace($defects,['F4'=>'CI-D1'])]),$hashes),'Reject duplicate defect code');
$deny(fn()=>Library::compile(array_replace($books,['activities'=>array_replace($activities,['A1'=>'Wrong'])]),$hashes),'Reject wrong workbook');
$deny(fn()=>Library::workspace($catalogue,$dossier,'measures',['reference_q'=>['invalid']]),'Reject array query');

// Later source rows remain reachable without guessing a prefix.
$large=$catalogue;$large['parts']=[];
for($i=0;$i<95;$i++){
    $code=(string)(2100+$i);
    $large['parts'][$code]=['code'=>$code,'description'=>'Testbouwdeel '.$code,'row'=>$i+3,'categories'=>[]];
}
$large['counts']['parts']=95;
$p=Library::workspace($large,$dossier,'inspection',['reference_page'=>'2']);
$check($p['matching']===95&&$p['page']===2&&$p['pages']===3&&count($p['rows'])===40&&$p['rows'][0]['code']==='2140','Second page of reference results reachable');
$p=Library::workspace($large,$dossier,'inspection',['reference_page'=>'3','reference_pick'=>'2194']);
$check(count($p['rows'])===15&&$p['draft']['classification']==='2194','Later code reachable and selected with original provenance');
$deny(fn()=>Library::workspace($large,$dossier,'inspection',['reference_page'=>['2']]),'Invalid page rejected');

// Actual ZIP/XLSX fixture: private fixed names, no source data committed.
$root=sys_get_temp_dir().'/mjop-reference-ci-'.bin2hex(random_bytes(6));mkdir($root,0700);mkdir($root.'/mjop-reference',0700);
$write=static function(string $file,array $cells,bool $formula=false):void{
    $xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    $rows=[];foreach($cells as $address=>$v){preg_match('/([0-9]+)$/',$address,$m);$rows[(int)$m[1]][$address]=$v;}
    ksort($rows);foreach($rows as $nr=>$row){$xml.='<row r="'.$nr.'">';
        foreach($row as $address=>$v)$xml.='<c r="'.$address.'" t="inlineStr"><is><t>'.htmlspecialchars($v,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';
        if($formula&&$nr===3)$xml.='<c r="Z3"><f>1+1</f><v>2</v></c>';
        $xml.='</row>';}
    $xml.='</sheetData></worksheet>';
    $zip=new ZipArchive();if($zip->open($file,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('fixture zip');
    $zip->addFromString('xl/worksheets/sheet1.xml',$xml);$zip->close();
};
try{
    foreach(Library::FILES as $kind=>$name)$write($root.'/mjop-reference/'.$name,$books[$kind]);
    $loaded=Library::load($root);
    $check($loaded['counts']===$catalogue['counts']&&$loaded['hashes']['parts']===hash_file('sha256',$root.'/mjop-reference/building-parts.xlsx'),'Actual XLSX load, source hash');
    $write($root.'/mjop-reference/activities.xlsx',$activities,true);
    $deny(fn()=>Library::load($root),'Formula rejected at private archive boundary');
    unlink($root.'/mjop-reference/defects.xlsx');
    $deny(fn()=>Library::load($root),'Missing file fails closed');
}finally{
    foreach(glob($root.'/mjop-reference/*')?:[] as $file)unlink($file);
    rmdir($root.'/mjop-reference');rmdir($root);
}
echo "OFFICE_MJOP_REFERENCE_LIBRARY_PASS checks=$n\n";
