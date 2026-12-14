<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceSchema.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceRepository.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceActions.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePortfolio.php';

use Brebo\Office\Maintenance\OfficeMaintenanceAccess;
use Brebo\Office\Maintenance\OfficeMaintenanceActions;
use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenancePlan;
use Brebo\Office\Maintenance\OfficeMaintenancePhotos;
use Brebo\Office\Maintenance\OfficeMaintenancePortfolio;
use Brebo\Office\Maintenance\OfficeMaintenanceRepository;
use Brebo\Office\Maintenance\OfficeMaintenanceSchema;

$maintenanceChecks = 0;
function maintenanceCheck(bool $condition, string $message): void
{
    global $maintenanceChecks;
    $maintenanceChecks++;
    if (!$condition) throw new RuntimeException($message);
}
function maintenanceReject(callable $fn, string $class, string $message, ?string $fragment=null): void
{
    try { $fn(); }
    catch (Throwable $e) {
        maintenanceCheck($e instanceof $class, $message.' (unexpected '.get_class($e).': '.$e->getMessage().')');
        if ($fragment !== null) maintenanceCheck(str_contains($e->getMessage(), $fragment), $message.' (missing diagnostic)');
        return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}
function maintenanceDatabase(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys=ON');
    $ddl = [
        'CREATE TABLE office_buildings (id INTEGER PRIMARY KEY,building_name TEXT NOT NULL,street_address TEXT NOT NULL,postal_code TEXT NOT NULL,city TEXT NOT NULL,active INTEGER NOT NULL)',
        'CREATE TABLE office_operator_accounts (id INTEGER PRIMARY KEY,active INTEGER NOT NULL,can_edit_crm INTEGER NOT NULL)',
        'CREATE TABLE office_projects (id INTEGER PRIMARY KEY)',
        'CREATE TABLE office_project_buildings (project_id INTEGER NOT NULL,building_id INTEGER NOT NULL)',
        'CREATE TABLE office_project_memberships (project_id INTEGER NOT NULL,operator_id INTEGER NOT NULL,permission TEXT NOT NULL)',
        'CREATE TABLE office_building_register_grants (building_id INTEGER NOT NULL,operator_id INTEGER NOT NULL)',
        'CREATE TABLE office_building_elements (id INTEGER PRIMARY KEY,building_id INTEGER NOT NULL)',
        'CREATE TABLE office_building_zones (id INTEGER PRIMARY KEY,building_id INTEGER NOT NULL)',
        'CREATE TABLE office_documents (id INTEGER PRIMARY KEY,lifecycle_status TEXT NOT NULL,mime_type TEXT NOT NULL,original_id INTEGER NOT NULL)',
        'CREATE TABLE office_document_originals (id INTEGER PRIMARY KEY,sha256 TEXT,storage_provider TEXT,storage_key TEXT,byte_size INTEGER)',
        'CREATE TABLE office_document_contexts (document_id INTEGER NOT NULL,context_type TEXT NOT NULL,context_id TEXT NOT NULL)',
    ];
    foreach ($ddl as $sql) $db->exec($sql);
    $db->exec("INSERT INTO office_buildings VALUES
        (10,'CI Onderhoud A','Teststraat 1','0000AA','Teststad',1),
        (20,'CI Onderhoud B','Teststraat 2','0000AA','Teststad',1),
        (30,'CI Inactief','Teststraat 3','0000AA','Teststad',0),
        (40,'CI Nog niet onderzocht','Teststraat 4','0000AA','Teststad',1)");
    $db->exec('INSERT INTO office_operator_accounts VALUES (1,1,1),(2,1,0),(3,1,1),(4,0,1),(5,1,1),(6,1,0)');
    $db->exec('INSERT INTO office_projects VALUES (100),(200),(300),(400)');
    $db->exec('INSERT INTO office_project_buildings VALUES (100,10),(200,20),(300,30),(400,40)');
    $db->exec("INSERT INTO office_project_memberships VALUES (100,1,'manage'),(200,1,'manage'),(300,1,'manage'),(400,1,'manage'),(100,2,'read'),(100,4,'manage')");
    $db->exec('INSERT INTO office_building_register_grants VALUES (10,5),(10,6)');
    $db->exec('INSERT INTO office_building_elements VALUES (101,10),(201,20)');
    $db->exec('INSERT INTO office_building_zones VALUES (111,10),(211,20)');
    $db->exec("INSERT INTO office_documents VALUES (501,'active','image/jpeg',1),(502,'active','image/jpeg',1),(503,'active','image/jpeg',1),(504,'archived','image/jpeg',1)");
    $bytes = file_get_contents(__DIR__.'/fixtures/office-maintenance-photo.jpg');
    $hash = hash('sha256', $bytes);
    $q = $db->prepare("INSERT INTO office_document_originals VALUES (1,?,'office_private',?,?)");
    $q->execute([$hash,'originals/'.substr($hash,0,2).'/'.$hash,strlen($bytes)]);
    $db->exec("INSERT INTO office_document_contexts VALUES (501,'building','10'),(502,'building','20'),(503,'building','10'),(503,'project','100'),(504,'building','10')");
    return $db;
}
function maintenanceDossier(): array
{
    $d = OfficeMaintenanceInput::defaults(2027);
    $d['settings'] = array_replace($d['settings'], ['title'=>'CI onderhoudsplan', 'horizon'=>3, 'include_vat'=>false]);
    $d['elements'] = [['id'=>'element-a', 'source_element_id'=>101, 'zone_id'=>111, 'zone'=>'Oost',
        'code'=>'31-01', 'name'=>'Gevelkozijn', 'quantity'=>10, 'unit'=>'m2', 'discipline'=>'Bouwkundig',
        'condition_score'=>4, 'condition_verified'=>true, 'inspection_coverage'=>'inspected',
        'inspection_date'=>'2026-12-09', 'inspector'=>'CI Inspecteur', 'norm_reference'=>'Handmatige testbeoordeling NEN 2767-1+C1:2019']];
    $d['defects'] = [['id'=>'defect-a', 'element_id'=>'element-a', 'description'=>'Beschadigde verflaag',
        'severity'=>'serieus', 'intensity'=>'gevorderd', 'extent_percent'=>20, 'risk'=>'high',
        'latest_year'=>2029, 'photo_document_id'=>501, 'photo_caption'=>'Fictieve foto voor de technische controle']];
    $d['allocation_keys'] = [['id'=>'key-a', 'name'=>'Breukdelen', 'members'=>[
        ['id'=>'owner-a', 'name'=>'Deelnemer A', 'weight'=>60], ['id'=>'owner-b', 'name'=>'Deelnemer B', 'weight'=>40]]]];
    $d['measures'] = [['id'=>'measure-a', 'element_id'=>'element-a', 'defect_id'=>'defect-a',
        'description'=>'Schilderwerk herstellen', 'quantity'=>1, 'unit'=>'post', 'unit_cost_cents'=>100000,
        'vat_bps'=>2100, 'first_year'=>2027, 'latest_year'=>2029, 'allocation_key_id'=>'key-a',
        'source'=>'CI offerte']];
    // JSON storage preserves numeric values, not the PHP distinction between 10 and 10.0.
    return json_decode(json_encode(OfficeMaintenanceInput::validate($d), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
}
function maintenanceCounts(PDO $db): array
{
    $counts = [];
    foreach (array_keys(OfficeMaintenanceSchema::COLUMNS) as $table) $counts[$table] = (int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    return $counts;
}

putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');
$photoBytes = file_get_contents(__DIR__.'/fixtures/office-maintenance-photo.jpg');
$photoHash = hash('sha256', $photoBytes);
$photoRoot = sys_get_temp_dir().'/office-maintenance-repository-'.bin2hex(random_bytes(8));
$photoDirectory = $photoRoot.'/originals/'.substr($photoHash,0,2);
mkdir($photoDirectory,0700,true);
$photoPath = $photoDirectory.'/'.$photoHash;
file_put_contents($photoPath,$photoBytes);
putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$photoRoot);
register_shutdown_function(static function() use ($photoPath,$photoDirectory,$photoRoot): void {
    if (is_file($photoPath)) unlink($photoPath);
    rmdir($photoDirectory);
    rmdir($photoRoot.'/originals');
    rmdir($photoRoot);
});
$db = maintenanceDatabase();
maintenanceCheck(!OfficeMaintenanceSchema::ready($db), 'Absent storage must not appear ready.');
OfficeMaintenanceSchema::migrate($db);
maintenanceCheck(OfficeMaintenanceSchema::ready($db), 'Reviewed additive schema is ready after installation.');
$schemaBefore = $db->query("SELECT name,sql FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
OfficeMaintenanceSchema::migrate($db);
maintenanceCheck($db->query("SELECT name,sql FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) === $schemaBefore, 'Repeated migration preserves schema.');
maintenanceCheck((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn() === 1, 'Migration checksum recorded once.');
maintenanceCheck((int)$db->query('SELECT COUNT(*) FROM office_buildings')->fetchColumn() === 4, 'Additive migration preserves existing buildings.');

$broken = maintenanceDatabase();
$broken->exec('CREATE TABLE office_maintenance_dossiers (building_id INTEGER PRIMARY KEY,unexpected_payload TEXT)');
$broken->exec("INSERT INTO office_maintenance_dossiers VALUES (10,'keep-existing-data')");
maintenanceReject(fn()=>OfficeMaintenanceSchema::migrate($broken), RuntimeException::class, 'Unknown existing schema rejected.', 'MAINTENANCE_SCHEMA_MISMATCH');
maintenanceCheck($broken->query('SELECT unexpected_payload FROM office_maintenance_dossiers WHERE building_id=10')->fetchColumn() === 'keep-existing-data', 'Schema mismatch leaves existing data unchanged.');
maintenanceCheck((int)$broken->query("SELECT COUNT(*) FROM sqlite_master WHERE name='office_maintenance_revisions'")->fetchColumn() === 0, 'Schema mismatch causes no partial installation.');

$access = new OfficeMaintenanceAccess($db);
$repo = new OfficeMaintenanceRepository($db);
maintenanceCheck(array_map('intval', array_column($access->buildings(1), 'id')) === [40,10,20], 'Building list follows active building membership.');
maintenanceCheck($repo->load(1,10)['revision'] === 0 && $repo->load(1,10)['dossier']['elements'] === [], 'New accessible building starts as an empty unsaved dossier.');

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceAi.php';
$aiFlags=['OFFICE_BASE_PATH','OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_MAINTENANCE_PHOTO_ENABLED'];
$aiOld=[];foreach($aiFlags as $flag)$aiOld[$flag]=getenv($flag);
try {
    putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_AI_PROPOSALS_ENABLED=enabled');putenv('OFFICE_TEST_AI_MAINTENANCE_PHOTO_ENABLED');
    $aiCalls=0;
    $mock=static function(array $payload) use (&$aiCalls,$photoHash):array {
        $aiCalls++;
        maintenanceCheck($payload['originalSha256']===$photoHash && $payload['photoId']==='501' && $payload['buildingId']==='10','Provider gets exact server-side photo identity.');
        $image=base64_decode($payload['imageBase64'],true);
        maintenanceCheck(is_string($image)&&strlen($image)<=18000&&getimagesizefromstring($image)['mime']==='image/jpeg','Provider receives bounded recompressed JPEG.');
        maintenanceCheck(!isset($payload['filename'],$payload['address'],$payload['storage_key']),'Provider receives no original metadata.');
        return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>array_intersect_key($payload,array_flip(['buildingId','photoId','revision','originalSha256'])),
            'maintenanceObservation'=>['summary'=>'Fictieve foto','observations'=>[['building_part'=>'Kozijn','visible_evidence'=>'Verf beschadigd','possible_defect'=>'Verflaag','suggested_follow_up'=>null]],'limitations'=>['Detailcontrole nodig'],'human_review_required'=>true]];
    };
    $ai=new \Brebo\Office\Maintenance\OfficeMaintenanceAi($db,$mock);
    $counts=maintenanceCounts($db);
    maintenanceReject(fn()=>$ai->suggest(1,10,501,0,true),DomainException::class,'AI is disabled by default.');
    putenv('OFFICE_TEST_AI_MAINTENANCE_PHOTO_ENABLED=enabled');
    maintenanceReject(fn()=>$ai->suggest(1,10,501,0,false),DomainException::class,'No photo transmission without explicit confirmation.');
    if(extension_loaded('gd')){
        maintenanceReject(fn()=>$ai->suggest(2,10,501,0,true),DomainException::class,'Read-only actor cannot send a photo.');
        maintenanceReject(fn()=>$ai->suggest(1,10,502,0,true),DomainException::class,'Foreign document denied before AI.');
        maintenanceReject(fn()=>$ai->suggest(1,10,503,0,true),DomainException::class,'Shared foreign context denied before AI.');
        maintenanceReject(fn()=>$ai->suggest(1,10,501,1,true),DomainException::class,'Stale revision denied before AI.');
        maintenanceCheck($aiCalls===0,'All rejected photo requests made no provider call.');
        $proposal=$ai->suggest(1,10,501,0,true);
        maintenanceCheck($aiCalls===1&&$proposal['observation']['human_review_required']===true&&$proposal['source']['revision']===0,'AI returns only source-bound review proposal.');
        $bad=new \Brebo\Office\Maintenance\OfficeMaintenanceAi($db,static function(array $payload)use($mock):array{$p=$mock($payload);$p['source']['photoId']='502';return $p;});
        maintenanceReject(fn()=>$bad->suggest(1,10,501,0,true),DomainException::class,'Mismatched response source rejected.');
        $bad=new \Brebo\Office\Maintenance\OfficeMaintenanceAi($db,static function(array $payload)use($mock):array{$p=$mock($payload);$p['maintenanceObservation']['condition_score']=4;return $p;});
        maintenanceReject(fn()=>$bad->suggest(1,10,501,0,true),DomainException::class,'Invented condition score not accepted.');
    }
    maintenanceCheck(maintenanceCounts($db)===$counts,'AI proposals and rejected requests never create or change a maintenance dossier.');
} finally {foreach($aiOld as $flag=>$old)putenv($old===false?$flag:$flag.'='.$old);}

maintenanceReject(fn()=>$repo->load(3,10), DomainException::class, 'Unrelated actor cannot read.');
maintenanceReject(fn()=>$repo->load(4,10), DomainException::class, 'Inactive actor cannot read.');
maintenanceReject(fn()=>$repo->load(1,30), DomainException::class, 'Inactive building cannot be read.');
maintenanceReject(fn()=>$repo->load(5,10), DomainException::class, 'Register grants remain gated.');
putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED=enabled');
maintenanceCheck($repo->load(5,10)['revision'] === 0 && $access->building(5,10,true) !== null, 'Enabled register manager can access own building.');
maintenanceCheck($repo->load(6,10)['revision'] === 0 && $access->building(6,10,true) === null, 'Register grant does not turn a read-only account into an editor.');
putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');

$d = maintenanceDossier();
maintenanceReject(fn()=>$repo->save(2,10,$d,0,'save_settings'), DomainException::class, 'Reader cannot save.');
maintenanceReject(fn()=>$repo->save(4,10,$d,0,'save_settings'), DomainException::class, 'Inactive manager cannot save.');
maintenanceCheck(maintenanceCounts($db) === ['office_maintenance_dossiers'=>0,'office_maintenance_revisions'=>0,'office_maintenance_reports'=>0], 'Rejected writes leave storage empty.');
$foreign = $d;
$foreign['elements'][0]['source_element_id'] = 201;
maintenanceReject(fn()=>$repo->save(1,10,$foreign,0,'save_element'), DomainException::class, 'Foreign building element reference rejected.');
$foreign = $d;
$foreign['elements'][0]['zone_id'] = 211;
maintenanceReject(fn()=>$repo->save(1,10,$foreign,0,'save_element'), DomainException::class, 'Foreign building zone rejected.');
foreach ([502,503,504] as $photo) {
    $foreign = $d;
    $foreign['defects'][0]['photo_document_id'] = $photo;
    maintenanceReject(fn()=>$repo->save(1,10,$foreign,0,'save_defect'), DomainException::class, 'Foreign, shared or archived photo is rejected.');
}
maintenanceCheck($repo->save(1,10,$d,0,'save_settings') === 1, 'First write creates revision one.');
$saved = $repo->load(1,10);
maintenanceCheck($saved['revision'] === 1 && $saved['dossier'] === $d, 'Complete normalized dossier round trip.');
maintenanceCheck($repo->load(2,10)['dossier'] === $d, 'Reader can read the authorized building.');
$history = $repo->history(1,10);
maintenanceCheck(count($history) === 1 && (int)$history[0]['actor_operator_id'] === 1 && $history[0]['action'] === 'save_settings', 'Revision history retains authenticated actor and action.');

$before = maintenanceCounts($db);
$checksum = $db->query("SELECT checksum FROM office_development_migrations WHERE migration_id='building-maintenance-v1'")->fetchColumn();
$db->exec("UPDATE office_development_migrations SET checksum='changed-checksum' WHERE migration_id='building-maintenance-v1'");
maintenanceReject(fn()=>OfficeMaintenanceSchema::migrate($db), RuntimeException::class, 'Changed migration checksum rejected.', 'MAINTENANCE_MIGRATION_CHECKSUM_CHANGED');
maintenanceCheck($repo->load(1,10)['dossier'] === $d && maintenanceCounts($db) === $before, 'Checksum rejection preserves dossier and history.');
$q = $db->prepare('UPDATE office_development_migrations SET checksum=? WHERE migration_id=?');
$q->execute([$checksum,OfficeMaintenanceSchema::MIGRATION]);

$invalidMath = $d;
$invalidMath['settings']['price_year'] = 1900;
$invalidMath['settings']['indexation_bps'] = 2000;
maintenanceCheck(OfficeMaintenanceInput::validate($invalidMath)['settings']['price_year'] === 1900, 'Exponent fixture is structurally valid.');
maintenanceReject(fn()=>$repo->save(1,10,$invalidMath,1,'save_settings'), InvalidArgumentException::class, 'Unrenderable exponent is rejected before saving.');
maintenanceCheck($repo->load(1,10)['revision'] === 1 && $repo->load(1,10)['dossier'] === $d, 'Calculation rejection preserves the usable prior revision.');
$stale = $d;
$stale['settings']['title'] = 'Should never persist';
maintenanceReject(fn()=>$repo->save(1,10,$stale,0,'save_settings'), DomainException::class, 'Stale writer rejected.', 'Revisieconflict');
maintenanceCheck($repo->load(1,10)['dossier'] === $d && count($repo->history(1,10)) === 1, 'Stale write is atomic.');

$db->exec("CREATE TRIGGER reject_maintenance_history BEFORE INSERT ON office_maintenance_revisions WHEN NEW.revision=2 BEGIN SELECT RAISE(ABORT,'simulated history failure'); END");
maintenanceReject(fn()=>$repo->save(1,10,$stale,1,'save_settings'), PDOException::class, 'History failure rolls back dossier update.');
maintenanceCheck(!$db->inTransaction() && $repo->load(1,10)['revision'] === 1 && $repo->load(1,10)['dossier'] === $d, 'Failed audit write releases transaction and restores dossier.');
maintenanceCheck(count($repo->history(1,10)) === 1, 'Failed audit adds no phantom history.');
$db->exec('DROP TRIGGER reject_maintenance_history');

maintenanceReject(fn()=>$repo->issue(2,10,1,'basis'), DomainException::class, 'Reader cannot issue a report.');
maintenanceReject(fn()=>$repo->issue(1,10,2,'basis'), DomainException::class, 'Issuance must match current dossier revision.', 'Revisieconflict');
maintenanceCheck($repo->reports(1,10) === [] && !$db->inTransaction(), 'Rejected issuance creates no report and leaves no transaction.');
$reportId = $repo->issue(1,10,1,'basis');
$snapshot = $repo->report(1,10,$reportId);
maintenanceCheck(($snapshot['narrative']['version']??null)===1 && str_contains($snapshot['narrative']['financial'],'€ 1.000'), 'Issued narrative freezes calculated costs.');
maintenanceCheck($repo->preview(1,10,'basis')['narrative']===$snapshot['narrative'], 'Preview and issued narrative agree for the same selection and revision.');
maintenanceCheck((bool)preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D',$reportId), 'Issued report has an immutable identifier.');
maintenanceCheck($snapshot['revision'] === 1 && $snapshot['scenario_id'] === 'basis' && $snapshot['status'] === 'vastgesteld', 'Snapshot identifies exact revision and scenario.');
maintenanceCheck($snapshot['plan']['summary']['total_cents'] === 100000 && $snapshot['dossier'] === $d, 'Snapshot freezes both source inputs and calculated amounts.');
maintenanceCheck($repo->report(2,10,$reportId) === $snapshot, 'Authorized reader sees the same immutable snapshot.');
maintenanceCheck(count($snapshot['photos']) === 1 && OfficeMaintenancePhotos::decode($snapshot['photos'][0]) === $photoBytes,
    'Issued report freezes the real authorized photograph.');
maintenanceCheck($snapshot['photos'][0]['caption'] === 'Fictieve foto voor de technische controle', 'Issued photo retains its caption.');
$draft=$repo->preview(1,10,'basis');$chapters=array_fill_keys(array_keys(\Brebo\Office\Maintenance\OfficeMaintenanceReport::TEXT_CHAPTERS),'');$chapters['technical']='Fictieve toelichting';
$edit=['context'=>\Brebo\Office\Maintenance\OfficeMaintenanceReport::textContext($draft),'chapters'=>$chapters,'reviewed'=>true];
maintenanceReject(fn()=>$repo->issue(2,10,1,'basis',[],$edit),DomainException::class,'Reader cannot issue edited text.');
maintenanceReject(fn()=>$repo->issue(1,10,1,'basis',['year_from'=>2027,'year_to'=>2028],$edit),DomainException::class,'Text cannot drift to another report selection.');
maintenanceReject(fn()=>$repo->issue(1,10,1,'basis',[],array_replace($edit,['reviewed'=>false])),InvalidArgumentException::class,'Unreviewed editorial is rejected.');
$editedId=$repo->issue(1,10,1,'basis',[],$edit);$edited=$repo->report(2,10,$editedId);
maintenanceCheck($edited['editorial']['chapters']===$chapters&&$edited['editorial']['reviewed_by']==='1'&&$edited['narrative']===$draft['narrative'],'Reviewed editorial is frozen beside unchanged facts.');
unlink($photoPath);
maintenanceCheck($repo->report(2,10,$reportId) === $snapshot, 'Issued report survives deletion of the source photo.');
maintenanceCheck($repo->preview(1,10,'basis')['photos'][0]['status'] === 'unavailable', 'Preview identifies a missing linked photograph.');
$beforePhotoFailure = maintenanceCounts($db);
maintenanceReject(fn()=>$repo->issue(1,10,1,'basis'), DomainException::class, 'A missing linked photo blocks new issuance.', 'Foto niet beschikbaar');
maintenanceCheck(maintenanceCounts($db) === $beforePhotoFailure && !$db->inTransaction(), 'Failed photo capture rolls back report issuance.');
file_put_contents($photoPath,$photoBytes);
maintenanceReject(fn()=>$repo->report(3,10,$reportId), DomainException::class, 'Other actor cannot fetch report by identifier.');
maintenanceReject(fn()=>$repo->report(1,20,$reportId), DomainException::class, 'Report cannot cross an otherwise readable building boundary.');
$d2 = $d;
$d2['settings']['include_vat'] = true;
$d2['settings']['title'] = 'Changed after report issuance';
maintenanceCheck($repo->save(1,10,$d2,1,'save_settings') === 2, 'Subsequent settings make a new dossier revision.');
maintenanceCheck($repo->preview(1,10,'basis')['plan']['summary']['total_cents'] === 121000, 'New preview uses current VAT settings.');
maintenanceCheck($repo->report(1,10,$reportId) === $snapshot, 'Prior snapshot does not change with settings.');
$otherWriter = new OfficeMaintenanceRepository($db);
maintenanceReject(fn()=>$otherWriter->save(1,10,$d,1,'save_settings'), DomainException::class, 'Competing writer with stale revision cannot overwrite latest data.', 'Revisieconflict');
maintenanceCheck($repo->load(1,10)['dossier'] === $d2, 'Competing stale save preserves successful writer data.');

$db->beginTransaction();
$q = $db->prepare('UPDATE office_maintenance_reports SET sha256=? WHERE report_id=?');
$q->execute([str_repeat('0',64),$reportId]);
maintenanceReject(fn()=>$repo->report(1,10,$reportId), RuntimeException::class, 'Tampered snapshot digest is detected.', 'MAINTENANCE_REPORT_INTEGRITY_FAILED');
$db->rollBack();
maintenanceCheck($repo->report(1,10,$reportId) === $snapshot, 'Integrity fixture rollback restores original report.');

maintenanceCheck($repo->restore(1,10,1,2) === 3, 'Restore creates a new revision.');
maintenanceCheck($repo->load(1,10)['dossier'] === $d && $repo->load(1,10)['revision'] === 3, 'Restore copies historical values without rewinding revision.');
maintenanceCheck(array_map('intval', array_column($repo->history(1,10),'revision')) === [3,2,1], 'All previous revisions remain present.');
maintenanceCheck($repo->history(1,10)[0]['action'] === 'restore_revision' && $repo->report(1,10,$reportId) === $snapshot, 'Restore is audited and keeps prior report unchanged.');
maintenanceReject(fn()=>$repo->restore(2,10,1,3), DomainException::class, 'Reader cannot restore.');
maintenanceReject(fn()=>$repo->restore(1,10,999,3), DomainException::class, 'Missing historical revision rejected.');
maintenanceReject(fn()=>$repo->restore(1,10,1,2), DomainException::class, 'Stale restore rejected.', 'Revisieconflict');
maintenanceCheck(count($repo->history(1,10)) === 3, 'Failed restores retain exact history.');

$partialId = $repo->issue(1,10,3,'spreiden',['zone'=>'Oost']);
$partial = $repo->report(1,10,$partialId);
maintenanceCheck($partial['scenario_id'] === 'spreiden' && $partial['plan']['summary']['peak_year'] === 2028, 'Issued report preserves chosen scenario timing.');
maintenanceCheck($partial['scope'] === ['zone'=>'Oost'] && $partial['plan']['fund_scope'] === 'partial_costs_only', 'Issued scope retained.');
maintenanceCheck($partial['plan']['summary']['required_annual_contribution_cents'] === null && $partial['plan']['years'][0]['opening_balance_cents'] === null, 'Partial snapshot does not claim whole-building reserve.');
$periodId = $repo->issue(1,10,3,'spreiden',['year_from'=>2028,'year_to'=>2029]);
$periodSnapshot = $repo->report(1,10,$periodId);
maintenanceCheck($periodSnapshot['scope'] === ['year_from'=>2028,'year_to'=>2029]
    && $periodSnapshot['plan']['period']['years'] === 2
    && $periodSnapshot['plan']['summary']['total_cents'] === 100000
    && $periodSnapshot['plan']['summary']['average_annual_cents'] === 50000, 'Issued period retains scenario timing, inclusive years and selected average.');
maintenanceCheck($periodSnapshot['plan']['settings']['horizon'] === 3 && $repo->load(1,10)['revision'] === 3,
    'A period snapshot does not edit the source planning horizon.');

maintenanceCheck(OfficeMaintenanceActions::hundredths('0.29') === 29, 'Decimal money does not drift through binary float.');
maintenanceCheck(OfficeMaintenanceActions::hundredths('1234,56') === 123456, 'Comma decimal accepted.');
maintenanceCheck(OfficeMaintenanceActions::hundredths('-2,35') === -235, 'Signed percent parsed exactly.');
maintenanceCheck(OfficeMaintenanceActions::hundredths('12.3') === 1230 && OfficeMaintenanceActions::hundredths(12) === 1200, 'One decimal and integer euros normalized.');
foreach (['1.234,56','1,234.56','1 234,56','NaN','INF','1e3','1.001',NAN,0.29,[],null] as $bad) {
    maintenanceReject(fn()=>OfficeMaintenanceActions::hundredths($bad), InvalidArgumentException::class, 'Ambiguous or non-finite monetary input rejected.');
}
$changed = OfficeMaintenanceActions::apply($d, ['action'=>'save_settings','entity'=>[
    'indexation_percent'=>'2,35','interest_percent'=>'1,25','discount_percent'=>'3,00',
    'contribution_growth_percent'=>'0,50','annual_contribution_euros'=>'1234,56','include_vat'=>'1']]);
maintenanceCheck($changed['settings']['indexation_bps'] === 235 && $changed['settings']['interest_bps'] === 125 && $changed['settings']['discount_bps'] === 300, 'Percent suffix maps to basis points exactly.');
maintenanceCheck($changed['settings']['contribution_growth_bps'] === 50 && $changed['settings']['annual_contribution_cents'] === 123456 && $changed['settings']['include_vat'], 'Contribution euros, growth and checkbox round trip.');
$changed = OfficeMaintenanceActions::apply($d, ['action'=>'save_defect','entity'=>[
    'id'=>'defect-a','extent_percent'=>'12,50','observed_quantity'=>'1,25','reference_quantity'=>'10']]);
maintenanceCheck($changed['defects'][0]['extent_percent'] === 12.5 && $changed['defects'][0]['observed_quantity'] === 1.25, 'Extent percentage is not multiplied by 100.');
$changed = OfficeMaintenanceActions::apply($d, ['action'=>'save_scenario','entity'=>[
    'id'=>'spreiden','measure_overrides'=>[['measure_id'=>'measure-a','year'=>'2028','enabled'=>'1','cost_factor_percent'=>'125,00']]]]);
maintenanceCheck($changed['scenarios'][2]['measure_overrides'][0]['cost_factor_bps'] === 12500, 'Explicit scenario percent factor parsed as factor basis points.');
$archived = OfficeMaintenanceActions::apply($changed,['action'=>'archive_item','entity_type'=>'measures','entity_id'=>'measure-a']);
maintenanceCheck($archived['measures'] === [] && $archived['scenarios'][2]['measure_overrides'] === [], 'Archiving a measure removes its obsolete scenario overrides.');
maintenanceCheck(count($archived['defects']) === 1 && in_array('unplanned_defect',array_column(OfficeMaintenancePlan::build($archived)['warnings'],'code'),true), 'Archiving the remedy leaves underlying defect visible.');
maintenanceReject(fn()=>OfficeMaintenanceActions::apply($d,['action'=>'archive_item','entity_type'=>'elements','entity_id'=>'element-a']), InvalidArgumentException::class, 'Referenced element cannot be archived.');
maintenanceReject(fn()=>OfficeMaintenanceActions::apply($d,['action'=>'archive_item','entity_type'=>'allocation_keys','entity_id'=>'key-a']), InvalidArgumentException::class, 'Referenced allocation cannot be archived.');
maintenanceReject(fn()=>OfficeMaintenanceActions::apply($d,['action'=>'archive_item','entity_type'=>'scenarios','entity_id'=>'basis']), DomainException::class, 'Baseline scenario retained.');
maintenanceReject(fn()=>OfficeMaintenanceActions::apply($d,['action'=>'save_element','entity'=>['id'=>'unknown','code'=>'x','name'=>'x']]), DomainException::class, 'Unknown edit identifier cannot create or replace another record.');
maintenanceCheck(OfficeMaintenanceActions::scope(['year'=>'2028','zone'=>' Oost ','discipline'=>'']) === ['year'=>2028,'zone'=>'Oost'], 'Scope fields normalized and empty filters removed.');
maintenanceReject(fn()=>OfficeMaintenanceActions::scope(['building_id'=>'20']), InvalidArgumentException::class, 'Scope cannot change building authority.');

// Form percentages describe an adjustment, while stored factors remain exact basis points.
$withFactor = OfficeMaintenanceActions::apply($d, ['action'=>'save_factor','entity'=>[
    'name'=>'Bereikbaarheid','target_ref'=>'plan','adjustment_percent'=>'15,00','enabled'=>'1','notes'=>'Onderbouwde opslag']]);
$factor = $withFactor['cost_factors'][0];
maintenanceCheck($factor['scope'] === 'plan' && $factor['target_id'] === null && $factor['factor_bps'] === 11500 && $factor['enabled'], 'Plan factor form converts a signed adjustment into an exact multiplier.');
maintenanceCheck($withFactor['measures'] === OfficeMaintenanceInput::validate($d)['measures'], 'Saving a factor preserves the underlying quantity, unit price and source.');
$discounted = OfficeMaintenanceActions::apply($withFactor, ['action'=>'save_factor','entity'=>[
    'id'=>$factor['id'],'target_ref'=>'plan','adjustment_percent'=>'-2,35','enabled'=>'1']]);
maintenanceCheck($discounted['cost_factors'][0]['factor_bps'] === 9765 && count($discounted['cost_factors']) === 1, 'Editing a factor applies a negative decimal adjustment without duplicating it.');
$disabled = OfficeMaintenanceActions::apply($discounted, ['action'=>'save_factor','entity'=>[
    'id'=>$factor['id'],'target_ref'=>'plan','adjustment_percent'=>'-2,35']]);
maintenanceCheck(!$disabled['cost_factors'][0]['enabled'] && OfficeMaintenancePlan::build($disabled)['summary']['total_cents'] === 100000, 'An unchecked factor remains recorded and no longer affects the plan.');
$linked = OfficeMaintenanceActions::apply($d, ['action'=>'save_factor','entity'=>[
    'name'=>'Specifiek herstel','target_ref'=>'measure:measure-a','adjustment_percent'=>'10','enabled'=>'1']]);
maintenanceCheck($linked['cost_factors'][0]['scope'] === 'measure' && $linked['cost_factors'][0]['target_id'] === 'measure-a', 'Measure target is resolved separately from the factor name.');
maintenanceReject(fn()=>OfficeMaintenanceActions::apply($linked,['action'=>'archive_item','entity_type'=>'measures','entity_id'=>'measure-a']), DomainException::class, 'A referenced measure cannot leave a dangling factor.');
$scenarioFactor = OfficeMaintenanceActions::apply($d, ['action'=>'save_factor','entity'=>[
    'name'=>'Spreidingskosten','target_ref'=>'scenario:spreiden','adjustment_percent'=>'5','enabled'=>'1']]);
maintenanceReject(fn()=>OfficeMaintenanceActions::apply($scenarioFactor,['action'=>'archive_item','entity_type'=>'scenarios','entity_id'=>'spreiden']), DomainException::class, 'A referenced scenario cannot leave a dangling factor.');
foreach ([['target_ref'=>'measure:unknown','adjustment_percent'=>'15'],['target_ref'=>'plan','adjustment_percent'=>'-100'],['target_ref'=>'plan','adjustment_percent'=>'900,01']] as $invalidFactor) {
    maintenanceReject(fn()=>OfficeMaintenanceActions::apply($d,['action'=>'save_factor','entity'=>['name'=>'Ongeldig','enabled'=>'1',...$invalidFactor]]), InvalidArgumentException::class, 'Invalid target or out-of-range factor is rejected at the form boundary.');
}
foreach ([1,100,1000] as $rounding) {
    $rounded = OfficeMaintenanceActions::apply($d, ['action'=>'save_settings','entity'=>['estimate_rounding_euros'=>(string)$rounding,'include_vat'=>'0']]);
    maintenanceCheck($rounded['settings']['estimate_rounding_euros'] === $rounding && OfficeMaintenancePlan::build($rounded)['summary']['total_cents'] === 100000, 'Estimate step is a presentation enum, not a currency amount or an arithmetic rounding instruction.');
}
foreach (['0','10','100.5','100,00'] as $invalidRounding) {
    maintenanceReject(fn()=>OfficeMaintenanceActions::apply($d,['action'=>'save_settings','entity'=>['estimate_rounding_euros'=>$invalidRounding]]), InvalidArgumentException::class, 'Unsupported or decimal estimate rounding is rejected.');
}

$b = $d;
$b['settings']['include_vat'] = true;
$b['elements'][0]['source_element_id'] = 201;
$b['elements'][0]['zone_id'] = 211;
$b['defects'][0]['photo_document_id'] = 502;
$b['measures'][0]['unit_cost_cents'] = 200000;
maintenanceCheck($repo->save(1,20,$b,0,'save_settings') === 1, 'Second building maintains separate dossier.');
$portfolio = OfficeMaintenancePortfolio::context($access->buildings(1),$repo,1,[]);
maintenanceCheck($portfolio['aggregation_basis'] === 'including_vat' && $portfolio['total_cents'] === 363000, 'Portfolio normalizes mixed VAT settings to one explicit basis.');
maintenanceCheck($portfolio['years'][0]['total_cents'] === 363000 && $portfolio['years'][0]['building_count'] === 2, 'Yearly portfolio cost and studied-building coverage align.');
$byId = [];
foreach ($portfolio['rows'] as $row) $byId[(int)$row['building']['id']] = $row;
maintenanceCheck($byId[10]['plan']['summary']['total_cents'] === 100000 && $byId[20]['plan']['summary']['total_cents'] === 242000, 'Individual buildings retain their own VAT assumption.');
maintenanceCheck($byId[40]['revision'] === 0 && count($portfolio['rows']) === 3, 'Unstudied accessible building stays visible but excluded from financial coverage.');
$one = OfficeMaintenancePortfolio::context($access->buildings(1),$repo,1,['buildings'=>['10']]);
maintenanceCheck(count($one['rows']) === 1 && $one['total_cents'] === 121000, 'Selected portfolio remains normalized including VAT.');
maintenanceReject(fn()=>OfficeMaintenancePortfolio::context($access->buildings(2),$repo,2,['buildings'=>['20']]), DomainException::class, 'Unauthorized selected building cannot enter portfolio.');
maintenanceCheck($repo->load(1,10)['revision'] === 3 && $repo->load(1,10)['dossier']['settings']['include_vat'] === false, 'Portfolio normalization never writes back to building dossier.');

// VAT normalization must preserve the building's actual scenario schedule.
$spread = $d;
$spread['scenarios'][2]['annual_budget_cents'] = 100000;
$spread['scenarios'][2]['year_shift'] = 0;
$spread['measures'][] = array_replace($spread['measures'][0], ['id'=>'measure-b','defect_id'=>null]);
maintenanceCheck($repo->save(1,10,$spread,3,'save_scenario') === 4, 'Budgeted portfolio scenario fixture saved.');
$buildingPlan = OfficeMaintenancePlan::build($spread,'spreiden');
maintenanceCheck(array_column($buildingPlan['years'],'total_cents') === [100000,100000,0], 'Building budget spreads its own ex-VAT work over two years.');
$spreadPortfolio = OfficeMaintenancePortfolio::context($access->buildings(1),$repo,1,['buildings'=>['10'],'scenario_id'=>'spreiden']);
maintenanceCheck(array_column($spreadPortfolio['years'],'total_cents') === [121000,121000,0], 'Portfolio VAT normalization changes amounts without rescheduling approved building work.');
$periodPortfolio = OfficeMaintenancePortfolio::context($access->buildings(1),$repo,1,[
    'buildings'=>['10'],'scenario_id'=>'spreiden','scope'=>['year_from'=>'2028','year_to'=>'2029']]);
maintenanceCheck(array_column($periodPortfolio['years'],'year') === [2028,2029]
    && array_column($periodPortfolio['years'],'total_cents') === [121000,0]
    && $periodPortfolio['total_cents'] === 121000, 'Portfolio uses only selected years after original budget scheduling.');
maintenanceCheck(count($periodPortfolio['rows'][0]['plan']['years']) === 3
    && $periodPortfolio['period']['filtered'], 'Portfolio retains the complete source plan beneath its time filter.');
$unknownPortfolio = OfficeMaintenancePortfolio::context($access->buildings(1),$repo,1,[
    'buildings'=>['10'],'scope'=>['year_from'=>'2030','year_to'=>'2032']]);
maintenanceCheck($unknownPortfolio['total_cents'] === null
    && array_column($unknownPortfolio['years'],'total_cents') === [null,null,null],
    'A portfolio window beyond stored building horizons remains unknown, not zero.');

echo 'OFFICE_MAINTENANCE_REPOSITORY_PASS checks='.$maintenanceChecks.PHP_EOL;
