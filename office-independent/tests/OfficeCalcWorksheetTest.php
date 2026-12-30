<?php
declare(strict_types=1);
foreach(['OfficeCalcCrmDraftLineRepository','OfficeCalcDraftCollaboration']as$class)require_once __DIR__.'/../src/Calculation/'.$class.'.php';
use Brebo\Office\Calculation\{OfficeCalcDraftCollaboration,OfficeCalcCrmDraftLineRepository,OfficeCalcDraftConflict};
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach([
 'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
 'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
 'CREATE TABLE office_calc_calculations(id INTEGER PRIMARY KEY,project_id INTEGER)',
 'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER UNIQUE)',
 'CREATE TABLE calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER UNIQUE,code TEXT UNIQUE,title TEXT,status TEXT)',
 'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost NUMERIC DEFAULT 0)',
 'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity NUMERIC,labour_unit_cost NUMERIC DEFAULT 0,material_unit_cost NUMERIC DEFAULT 0,equipment_unit_cost NUMERIC DEFAULT 0,subcontracting_unit_cost NUMERIC DEFAULT 0,other_unit_cost NUMERIC DEFAULT 0)',
 'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id TEXT,granted_by TEXT,PRIMARY KEY(draft_id,operator_id))',
 'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id TEXT,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)'
]as$sql)$db->exec($sql);
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Owner',1,1),(8,'Calculator',1,1),(9,'Other',1,1),(10,'Inactive',0,1); INSERT INTO office_crm_opportunities VALUES(11,4,'proposal','open'); INSERT INTO office_calc_calculations VALUES(101,NULL),(102,NULL); INSERT INTO office_calc_crm_drafts VALUES(1,11,4,NULL,7,101),(2,11,4,NULL,9,102)");
putenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED=enabled');$repo=new OfficeCalcCrmDraftLineRepository($db);$collab=new OfficeCalcDraftCollaboration($db);
$rights=static fn(PDO $db,int $actor,int $opp):bool=>$opp===11&&$collab->canEdit($actor,1);
$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
require_once __DIR__.'/../src/Calculation/OfficeCalcWorksheet.php';
use Brebo\Office\Calculation\OfficeCalcWorksheet;

putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED=enabled');
$service = new OfficeCalcWorksheet($db);
$doc = ['schema'=>1,'c'=>[
    'Revisie'=>1,'Deal_ID'=>'11','Calculatienummer'=>'T-R1','Projectnaam'=>'Oefenwerk','Opdrachtgever'=>'',
    'Arbeidsuren'=>2.5,'Directe_kosten'=>330.75,'Verkoopprijs'=>330.75,'BTW_bedrag'=>69.46,'Inclusief_BTW'=>400.21
], 'packet'=>[
    'v'=>29,'herkomst'=>'Handmatig','tariefkaart'=>['A'=>47.5],
    'rows'=>[['id'=>1,'s'=>'Proefregel','g'=>'01','b'=>'1','q'=>10,'n'=>.25,'t'=>47.5,'p'=>21.2,
        'k'=>'Normaal','code'=>'A','u'=>'st','c'=>1,'vat'=>21]],
    'tail'=>[['type'=>8,'keys'=>[],'s'=>'Winst','p'=>0]]
]];
$reject = static function(callable $fn) {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Unexpected acceptance');
};
$token = $collab->token($collab->state(1));
$save = static fn(array $d,string $expected)=>$service->save(1,7,$rights,$expected,json_encode($d,JSON_THROW_ON_ERROR));
$reject(fn()=>$service->save(1,9,$rights,$token,json_encode($doc)));
$reject(fn()=>$service->save(1,7,fn()=>false,$token,json_encode($doc)));
$bad=$doc;$bad['c']['Deal_ID']='12';
$reject(fn()=>$save($bad,$token));
$bad=$doc;$bad['c']['Inclusief_BTW']=401;
$reject(fn()=>$save($bad,$token));
$bad=$doc;$bad['packet']['rows'][0]['q']=9;
$reject(fn()=>$save($bad,$token));
$expect(!$db->inTransaction() && $service->index(1,7,$rights)===[], 'rollback');
// The old single-price format remains readable. In v2 the four prices are unit
// costs in material, equipment, subcontract and other order, in addition to labor.
$mixed=$doc;
$mixed['schema']=2;
$mixed['packet']['rows'][0]=array_replace($doc['packet']['rows'][0],['p'=>0,'costs'=>[21.2,5,10,2]]);
$mixed['c']=array_replace($doc['c'],['Directe_kosten'=>500.75,'Verkoopprijs'=>500.75,
    'BTW_bedrag'=>105.16,'Inclusief_BTW'=>605.91]);
foreach (['Stelpost','Verdisconteren'] as $flag) {
    $mixed['packet']['rows'][0]['flag']=$flag;
    $valid=OfficeCalcWorksheet::validate($mixed,11,1);
    $expect($valid['schema']===2 && $valid['c']['Directe_kosten']===500.75, 'single inclusion '.$flag);
}
$mixed['packet']['rows'][]=array_replace($mixed['packet']['rows'][0],['id'=>2,'flag'=>'Notitie']);
$valid=OfficeCalcWorksheet::validate($mixed,11,1);
$expect($valid['c']['Arbeidsuren']===2.5 && $valid['c']['Inclusief_BTW']===605.91, 'note zero cost and hours');
foreach (['flag'=>'Onbekend','p'=>1,'costs'=>[21.2,-5,10,2]] as $field=>$value) {
    $bad=$mixed;$bad['packet']['rows'][0][$field]=$value;
    $reject(fn()=>OfficeCalcWorksheet::validate($bad,11,1));
}
$bad=$mixed;$bad['packet']['rows'][0]['costs'][2]=11;
$reject(fn()=>OfficeCalcWorksheet::validate($bad,11,1));
$bad=$mixed;$bad['packet']['rows'][0]['costs']=[21.2,5,10];
$reject(fn()=>OfficeCalcWorksheet::validate($bad,11,1));
$bad=$mixed;$bad['schema']=1;
$reject(fn()=>OfficeCalcWorksheet::validate($bad,11,1));
$bad=$mixed;$bad['packet']['rows'][1]['flag']='Stelpost';
$reject(fn()=>OfficeCalcWorksheet::validate($bad,11,1));
$expect($service->index(1,7,$rights)===[], 'validation leaves revisions unchanged');
echo "OFFICE_CALC_WORKSHEET_MIXED=PASS\n";

$doc['packet']['printCustomer']=['street'=>'Teststraat 1','zip'=>'1000 AA','city'=>'Teststad','logo'=>''];
foreach (['logo'=>'https://invalid.example/logo.png','city'=>str_repeat('x',129),'extra'=>'bad'] as $key=>$value) {
    $bad=$doc;$bad['packet']['printCustomer'][$key]=$value;
    $reject(fn()=>$save($bad,$token));
}
$first=$save($doc,$token);
$expect($first['data']['packet']['printCustomer']===$doc['packet']['printCustomer'],'customer address retained');
echo "OFFICE_CALC_PRINT_CUSTOMER=PASS\n";
$expect($first['token']!==$token && (float)$first['data']['c']['Verkoopprijs']===330.75, 'first revision');
$reject(fn()=>$save($doc,$token));
$reject(fn()=>$service->open(2,9,fn()=>true,(int)$first['id']));
$doc['c']=array_replace($doc['c'],['Revisie'=>2,'Calculatienummer'=>'T-R2','Arbeidsuren'=>3,
    'Directe_kosten'=>354.50,'Verkoopprijs'=>389.95,'BTW_bedrag'=>81.89,'Inclusief_BTW'=>471.84]);
$doc['packet']['rows'][0]['n']=.3;$doc['packet']['tail'][0]['p']=.1;
$second=$save($doc,$first['token']);
$index=$service->index(1,7,$rights);
$expect(count($index)===2 && $index[0]['Revisie']===2 && $index[1]['Revisie']===1, 'order');
$expect($service->open(1,7,$rights,(int)$first['id'])['packet']['rows'][0]['n']===.25, 'immutable');
$expect(!$collab->state(1)['lines'], 'separate workspace preserves source');
$doc['c']['Revisie']=3;$doc['packet']['rows'][0]['vat']=9;
$doc['c']['BTW_bedrag']=35.10;$doc['c']['Inclusief_BTW']=425.05;
$third=$save($doc,$second['token']);
$db->exec("UPDATE office_calc_crm_draft_changes SET content_hash='bad' WHERE id=".(int)$third['id']);
$reject(fn()=>$service->open(1,7,$rights,(int)$third['id']));
$db->exec("UPDATE office_calc_crm_drafts SET project_id=1 WHERE id=1");
$reject(fn()=>$service->index(1,7,$rights));
putenv('OFFICE_BASE_PATH=/office');
$reject(fn()=>$service->index(1,7,$rights));
echo "OFFICE_CALC_WORKSHEET=PASS\n";

// Shared CC frame and theme controls must appear once without a second navigation sidebar.
require_once __DIR__.'/../src/Intake/OfficeNavigation.php';
$frame = file_get_contents(__DIR__.'/../src/Calculation/BouwCalc/sheet.html');
$decorated = \Brebo\Office\Intake\OfficeNavigation::decorate(
    $frame, '/office-test/calculatie/samenwerken', ['bouwcalc'=>'1','draft_id'=>1], 200, 'text/html'
);
foreach (['office-theme.css','office-navigation.css','office-app-controls','calc-standalone office-ui'] as $required) {
    $expect(substr_count($decorated,$required)===1, 'shared frame '.$required);
}
$expect(!str_contains($decorated,'<!--calc-standalone-controls-->'), 'standalone controls');
$expect(str_contains(file_get_contents(__DIR__.'/../src/Calculation/OfficeCalcWorksheetHttp.php'),'office-forms.css'), 'shared form styles');
$expect(!str_contains($frame,'Kostensoort') && str_contains($frame,'Verdisconteren')
    && str_contains($frame,'Stelpost') && str_contains($frame,'Notitie'), 'worksheet line controls');
echo "OFFICE_CALC_WORKSHEET_THEME=PASS\n";

// CRM print identity must be isolated from production and from other relations.
require_once __DIR__.'/../src/Crm/OfficeCrmPrintIdentity.php';
$identityClass=\Brebo\Office\Crm\OfficeCrmPrintIdentity::class;
$expect($identityClass::open($db)===null,'no production profile');
$previous=getenv('OFFICE_DOCUMENT_STORAGE_ROOT');
$private=sys_get_temp_dir().'/crm-'.bin2hex(random_bytes(8));
mkdir($private,0700);
putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$private);
putenv('OFFICE_BASE_PATH=/office-test');
try {
    $db->exec("CREATE TABLE office_test_site_administrators(operator_id INTEGER);
        INSERT INTO office_test_site_administrators VALUES(7);
        CREATE TABLE office_crm_relations(id INTEGER,relation_kind TEXT,status TEXT,display_name TEXT,street TEXT,postal_code TEXT,city TEXT);
        INSERT INTO office_crm_relations VALUES(101,'company','active','Testbedrijf','Teststraat','1234 AB','Teststad')");
    $profile=$identityClass::open($db);
    $expect($profile && !$profile->admin(8) && $profile->issuer()===[],'no implicit issuer');
    $profile->change(7,101,'issuer',[]);
    $expect($profile->issuer()['name']==='Testbedrijf','CRM name');
    $db->exec("UPDATE office_crm_relations SET city='Nieuwe plaats'");
    $expect($profile->issuer()['city']==='Nieuwe plaats','live CRM address');
    $db->exec("UPDATE office_crm_relations SET status='inactive'");
    $expect($profile->issuer()===[],'inactive issuer');
    echo "OFFICE_CALC_CRM_IDENTITY=PASS\n";
} finally {
    $folder=$private.'/office-test-crm-logos';
    if (is_file($folder.'/issuer')) unlink($folder.'/issuer');
    if (is_dir($folder)) rmdir($folder);
    rmdir($private);
    putenv($previous===false?'OFFICE_DOCUMENT_STORAGE_ROOT':'OFFICE_DOCUMENT_STORAGE_ROOT='.$previous);
    putenv('OFFICE_BASE_PATH=/office');
}
