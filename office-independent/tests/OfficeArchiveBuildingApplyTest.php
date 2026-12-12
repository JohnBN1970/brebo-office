<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeArchiveBuildingApply.php';
use Brebo\Office\Documents\OfficeArchiveBuildingApply as Apply;
use Brebo\Office\Documents\OfficeArchiveAddressReview as Review;
use Brebo\Office\Buildings\OfficePdokAddressLookup;

$checks=0;
function check(bool $ok,string $label): void {global $checks;++$checks;if(!$ok)throw new RuntimeException($label);}
function reject(Closure $operation,string $code):void {
    try {$operation();}catch(DomainException $e){check($e->getMessage()===$code,$code.' got '.$e->getMessage());return;}
    throw new RuntimeException('Expected '.$code);
}
putenv('OFFICE_BASE_PATH=/office-test');
foreach (['OFFICE_TEST_ARCHIVE_BUILDING_APPLY_ENABLED','OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED',
    'OFFICE_TEST_ARCHIVE_ADDRESS_REVIEW_ENABLED','OFFICE_NATIVE_PROJECTS_ENABLED',
    'OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED','OFFICE_BUILDING_CREATE_ENABLED',
    'OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED','OFFICE_BUILDING_BAG_SCHEMA_VERIFIED',
    'OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
CREATE TABLE office_test_site_administrators(operator_id INTEGER PRIMARY KEY);
CREATE TABLE office_buildings(id INTEGER PRIMARY KEY AUTOINCREMENT,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,latitude REAL,longitude REAL,bag_id TEXT UNIQUE,bag_verified_at TEXT,address_line TEXT,active INTEGER DEFAULT 1);
CREATE TABLE office_projects(id INTEGER PRIMARY KEY,code TEXT,title TEXT,status TEXT);
CREATE TABLE office_project_buildings(project_id INTEGER,building_id INTEGER);
CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT);
CREATE TABLE office_building_register_grants(building_id INTEGER,operator_id INTEGER,PRIMARY KEY(building_id,operator_id));
CREATE TABLE office_building_audit_events(id INTEGER PRIMARY KEY AUTOINCREMENT,building_id INTEGER,operator_id INTEGER,event_type TEXT,context_type TEXT,context_id INTEGER,before_json TEXT,after_json TEXT);
INSERT INTO office_operator_accounts VALUES(7,1,1),(8,1,1),(9,1,0);
INSERT INTO office_test_site_administrators VALUES(7),(8),(9);");
$doc=['bron'=>'BAG','type'=>'adres','nummeraanduiding_id'=>'0123456789012345','straatnaam'=>'Teststraat',
    'huis_nlt'=>'10','postcode'=>'1234AB','woonplaatsnaam'=>'Teststad','centroide_ll'=>'POINT(4.5 52.1)'];
$lookup=new OfficePdokAddressLookup(static function($url)use(&$doc){return json_encode(['response'=>['numFound'=>1,'docs'=>[$doc]]]);});
$review=new Review($db,$lookup);
$apply=new Apply($db,$review,$lookup);
function context(Review $review,int $actor,string $value,string $choice,?string $buildingId,string $tag):array {
    $id=hash('sha256','proposal-'.$tag);$source=hash('sha256','document-'.$tag);
    $e=['id'=>$id,'source_sha256'=>$source,'value'=>$value];
    $r=$review->review($actor,$e);
    $d=Review::decision($choice,$buildingId,'Bron beoordeeld',Review::fingerprint($r),$r);
    return ['archive_sha256'=>hash('sha256','archive-'.$tag),'evidence'=>$e,
        'record'=>['owner'=>(string)$actor,'proposal_id'=>$id,'source_sha256'=>$source,
        'manifest_sha256'=>hash('sha256','manifest-'.$tag),'record_hash'=>hash('sha256','decision-'.$tag),
        'revision'=>1,'import_authorized'=>false,'canonical_records_created'=>false,'decision'=>$d]];
}
function countRows(PDO $db,string $table):int {return (int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}
$c=context($review,7,'Teststraat 10 1234 AB Teststad','new_candidate',null,'new');
putenv('OFFICE_TEST_ARCHIVE_BUILDING_APPLY_ENABLED=disabled');
reject(fn()=>$apply->apply(7,$c),'address_apply_not_enabled');
putenv('OFFICE_TEST_ARCHIVE_BUILDING_APPLY_ENABLED=enabled');
$r=$apply->apply(7,$c);
check($r['state']==='applied'&&$r['created']===true,'new canonical building');
$id=$r['building_id'];
check(countRows($db,'office_buildings')===1&&countRows($db,'office_building_register_grants')===1&&countRows($db,'office_building_audit_events')===1,'atomic create grant audit');
$row=$db->query('SELECT * FROM office_buildings')->fetch(PDO::FETCH_ASSOC);
check($row['bag_id']===$doc['nummeraanduiding_id']&&$row['building_name']==='Teststraat 10','verified identity');
$event=json_decode($db->query('SELECT after_json FROM office_building_audit_events')->fetchColumn(),true);
check($event['archive_import']['decision_hash']===$c['record']['record_hash'],'source audit');
check($apply->apply(7,$c)===['state'=>'already_applied','building_id'=>$id,'created'=>true],'retry uses committed receipt');
check(countRows($db,'office_building_audit_events')===1,'no duplicate audit');
$changed=$c;$changed['record']['record_hash']=str_repeat('f',64);
reject(fn()=>$apply->apply(7,$changed),'address_apply_receipt_conflict');
// A hidden building is not eligible for new creation even if the review saw no matches.
$hidden=context($review,8,'Teststraat 10 1234 AB Teststad','new_candidate',null,'hidden');
reject(fn()=>$apply->apply(8,$hidden),'building_address_candidate_exists');
check(countRows($db,'office_buildings')===1,'hidden duplicate refused');
$existing=context($review,7,'Teststraat 10 1234 AB Teststad','existing_candidate',$id,'existing');
check($apply->apply(7,$existing)['created']===false,'existing identity confirmed');
check(countRows($db,'office_buildings')===1&&countRows($db,'office_building_audit_events')===2,'confirmation audit only');
check($apply->apply(7,$existing)['state']==='already_applied','existing retry');
$db->exec('DELETE FROM office_building_register_grants WHERE operator_id=7;');
reject(fn()=>$apply->apply(7,$existing),'address_apply_target_unavailable');
$db->exec("INSERT INTO office_building_register_grants VALUES($id,7);");
$notAllowed=context($review,9,'Teststraat 10 1234 AB Teststad','new_candidate',null,'read-only');
reject(fn()=>$apply->apply(9,$notAllowed),'address_apply_forbidden');
$doc['huis_nlt']='11';$doc['nummeraanduiding_id']='0123456789012346';
$new=context($review,7,'Teststraat 11 1234 AB Teststad','new_candidate',null,'rollback');
$db->exec("CREATE TRIGGER reject_audit BEFORE INSERT ON office_building_audit_events BEGIN SELECT RAISE(ABORT,'audit failed'); END;");
try {$apply->apply(7,$new);throw new LogicException('Expected audit failure');}catch(PDOException $e){check(!$db->inTransaction(),'rollback ended');}
check(countRows($db,'office_buildings')===1&&countRows($db,'office_building_register_grants')===1,'failed audit rolls back building and grant');
$db->exec('DROP TRIGGER reject_audit');
$doc['huis_nlt']='12';
reject(fn()=>$apply->apply(7,$new),'address_decision_reverify_required');
$be=['ID'=>10001,'Municipality'=>'Testgemeente','Zipcode'=>'2920','Thoroughfarename'=>'Voorbeeldstraat','Housenumber'=>'37',
    'FormattedAddress'=>'Voorbeeldstraat 37, 2920 Testgemeente','LocationType'=>'basisregisters_huisnummer_afgeleidVanObject',
    'Location'=>['Lat_WGS84'=>51.4,'Lon_WGS84'=>4.5,'X_Lambert72'=>160000,'Y_Lambert72'=>225000]];
$beReview=new Review($db,$lookup,static fn($url)=>json_encode(['LocationResult'=>[$be]]));
$belgian=context($beReview,7,'Voorbeeldstraat 37 2920 Testgemeente België','new_candidate',null,'be');
reject(fn()=>(new Apply($db,$beReview,$lookup))->apply(7,$belgian),'address_apply_new_flemish_not_ready');
check(countRows($db,'office_buildings')===1&&countRows($db,'office_projects')===0&&countRows($db,'office_building_audit_events')===2,'no unrelated mutation');
// An archive folder may point to several existing projects via the same building.
putenv('OFFICE_TEST_ARCHIVE_PROJECT_ASSOCIATION_ENABLED=enabled');
$candidate=hash('sha256','source-folder');
$c['evidence']['candidate_id']=$candidate;
$c['dossier']=['candidate_id'=>$candidate,'source_folder'=>'Archief/Project A','suggested_name'=>'Project A','file_count'=>4,'role_counts'=>['aanvraag'=>1,'tekeningen'=>2,'calculatie'=>1],'nested_candidate'=>false];
$db->exec("INSERT INTO office_projects VALUES(10,'P-10','Renovatie','completed'),(11,'P-11','Onderhoud','open'),(12,'P-12','Verborgen','open'),(13,'P-13','Alleen lezen','completed'),(14,'P-14','Ander gebouw','open');
INSERT INTO office_project_buildings VALUES(10,$id),(11,$id),(12,$id),(13,$id);
INSERT INTO office_project_memberships VALUES(10,7,'manage'),(11,7,'manage'),(12,8,'manage'),(13,7,'read'),(14,7,'manage');");
$p=$apply->projectContext(7,$c);
check(array_column($p['projects'],'id')===['10','11','13'],'only existing scoped project candidates');
check($p['dossier']['role_counts']['tekeningen']===2&&!$p['documents_linked'],'source folder summary, no links');
check(!$p['projects'][2]['can_confirm'],'read only project');
reject(fn()=>$apply->projectContext(7,$c,'13',$p['projects'][2]['fingerprint']),'archive_project_selection_changed_or_forbidden');
reject(fn()=>$apply->projectContext(7,$c,'12',str_repeat('a',64)),'archive_project_selection_changed_or_forbidden');
reject(fn()=>$apply->projectContext(7,$c,'14',str_repeat('a',64)),'archive_project_selection_changed_or_forbidden');
$db->exec("UPDATE office_projects SET title='Nieuwe projectnaam' WHERE id=10");
reject(fn()=>$apply->projectContext(7,$c,'10',$p['projects'][0]['fingerprint']),'archive_project_selection_changed_or_forbidden');
$p=$apply->projectContext(7,$c);
$db->exec("CREATE TRIGGER reject_project_audit BEFORE INSERT ON office_building_audit_events BEGIN SELECT RAISE(ABORT,'audit failed'); END;");
try {$apply->projectContext(7,$c,'10',$p['projects'][0]['fingerprint']);throw new LogicException('Expected audit failure');}catch(PDOException $e){check(!$db->inTransaction(),'project audit rollback');}
$db->exec('DROP TRIGGER reject_project_audit');
check(!$apply->projectContext(7,$c)['association_exists'],'no association on failure');
$associated=$apply->projectContext(7,$c,'10',$p['projects'][0]['fingerprint']);
check($associated['state']==='associated'&&$associated['project_id']==='10'&&!$associated['documents_linked'],'confirmed historical project association');
check($apply->projectContext(7,$c,'10',$p['projects'][0]['fingerprint'])['state']==='already_associated','idempotent association');
reject(fn()=>$apply->projectContext(7,$c,'11',$p['projects'][1]['fingerprint']),'archive_project_already_associated');
check(countRows($db,'office_projects')===5&&countRows($db,'office_project_buildings')===4&&countRows($db,'office_building_audit_events')===3,'no new project or link and one receipt');
$callback=static fn(int $project):array=>['state'=>'fixture','project'=>$project];
check($apply->projectContext(7,$c,'10',$p['projects'][0]['fingerprint'],$callback)===['state'=>'fixture','project'=>10],'document callback only in confirmed project transaction');
reject(fn()=>$apply->projectContext(7,$c,'11',$p['projects'][1]['fingerprint'],$callback),'archive_project_already_associated');
$changedContext=$c;$changedContext['evidence']['candidate_id']=hash('sha256','different-folder');
$changedContext['dossier']['candidate_id']=$changedContext['evidence']['candidate_id'];
$other=$apply->projectContext(7,$changedContext);
reject(fn()=>$apply->projectContext(7,$changedContext,'10',$other['projects'][0]['fingerprint'],$callback),'archive_document_project_required');
$prior=$apply->projectContext(7,$c);
check($prior['associated_project_id']==='10','read back association');
$db->exec('DELETE FROM office_project_memberships WHERE project_id=10 AND operator_id=7;');
$prior=$apply->projectContext(7,$c);
check($prior['association_exists']&&$prior['associated_project_id']===null,'no hidden project identity');
reject(fn()=>$apply->projectContext(7,$c,'10',$p['projects'][0]['fingerprint']),'archive_project_selection_changed_or_forbidden');
$noDossier=$c;unset($noDossier['dossier']);
reject(fn()=>$apply->projectContext(7,$noDossier),'archive_project_dossier_review_required');
$db->exec("UPDATE office_buildings SET street_address='Gewijzigd 1' WHERE id=$id");
reject(fn()=>$apply->projectContext(7,$c),'address_apply_target_changed');
putenv('OFFICE_TEST_ARCHIVE_PROJECT_ASSOCIATION_ENABLED=disabled');
reject(fn()=>$apply->projectContext(7,$c),'archive_project_not_enabled');
echo "OFFICE_ARCHIVE_BUILDING_APPLY_PASS checks=$checks\n";
