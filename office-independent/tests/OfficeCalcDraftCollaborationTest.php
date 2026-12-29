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
$reject=static function(callable $operation):void{try{$operation();}catch(DomainException){return;}throw new RuntimeException('Expected denied action');};
$initial=$collab->read(1,7,$rights,$repo);$expect(!$collab->canEdit(8,1),'No implicit editor rights');
$collab->grant(1,7,8,false,$initial['token'],$rights);$expect($collab->canEdit(8,1)&&!$collab->canEdit(8,2),'Per-draft rights only');
$state=$collab->read(1,7,$rights,$repo);$ownerToken=$state['token'];$editorToken=$collab->read(1,8,$rights,$repo)['token'];
$repo->save(1,7,'first','labor','Montage',2,4500,null,$rights,$ownerToken,'Arbeid toegevoegd');
$denied=false;try{$repo->save(1,8,'first','labor','Verouderd',3,4600,null,$rights,$editorToken,'Oude invoer');}catch(OfficeCalcDraftConflict){$denied=true;}$expect($denied,'Second writer gets conflict');
$expect($repo->list(1,8,$rights)[0]['quantity']===2,'Conflict cannot overwrite');
$current=$collab->read(1,8,$rights,$repo);$collab->checkpoint(1,8,'Controle na kozijnstaat',$current['token'],$rights);$history=$collab->history(1,7,$rights);$id=(int)$history[0]['id'];$detail=$collab->detail(1,7,$id,$rights);$hash=$detail['content_hash'];
$next=$collab->read(1,8,$rights,$repo);$repo->save(1,8,'first','material','Montage aangepast',4,5000,null,$rights,$next['token'],'Nieuwe bronprijs');
$expect($collab->detail(1,7,$id,$rights)['content_hash']===$hash,'Revision snapshot immutable');$expect((string)$collab->history(1,7,$rights)[0]['actor_id']==='8','Authenticated author');
$reject(fn()=>$collab->grant(1,8,9,false,$collab->read(1,8,$rights,$repo)['token'],$rights));
$reject(fn()=>$collab->grant(1,7,10,false,$collab->read(1,7,$rights,$repo)['token'],$rights));
$current=$collab->read(1,7,$rights,$repo);$collab->grant(1,7,8,true,$current['token'],$rights);$expect(!$collab->canEdit(8,1),'Revocation immediate');$reject(fn()=>$collab->read(1,8,$rights,$repo));
$expect($collab->detail(2,9,$id,static fn(PDO $db,int $actor,int $opp):bool=>$actor===9)===null,'Audit is draft-scoped');
$current=$collab->read(1,7,$rights,$repo);$repo->save(1,7,'precision','material','Schroeven exact',1,40,null,$rights,$current['token'],'Prijs per stuk', '12.5','0.4050','st');
$precision=$db->query("SELECT quantity,material_unit_cost,unit FROM calculation_lines WHERE code='M:precision'")->fetch(PDO::FETCH_ASSOC);
$expect((float)$precision['quantity']===12.5&&(float)$precision['material_unit_cost']===0.405&&$precision['unit']==='st','Fractional quantities and four-decimal material prices');
// A database audit failure must roll back the financial change too.
$current=$collab->read(1,7,$rights,$repo);$db->exec("CREATE TRIGGER fail_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'fixture audit failure'); END");
$failed=false;try{$repo->save(1,7,'first','material','Should roll back',9,9999,null,$rights,$current['token'],'Audit failure');}catch(PDOException){$failed=true;}$expect($failed&&$repo->list(1,7,$rights)[0]['quantity']===4,'Audit and canonical lines atomic');
echo "OFFICE_CALC_DRAFT_COLLABORATION=PASS\n";

$db->exec("DROP TRIGGER fail_audit;
    CREATE TABLE office_building_elements(id INTEGER PRIMARY KEY,building_id INTEGER,revision INTEGER,quantity TEXT,unit TEXT,description TEXT,classification_code TEXT,housing_type_id INTEGER);
    CREATE TABLE office_crm_deal_buildings(opportunity_id INTEGER,building_id INTEGER);
    CREATE TABLE office_calc_line_building_sources(calculation_line_id INTEGER PRIMARY KEY,building_id INTEGER,building_element_id INTEGER,building_element_revision INTEGER);
    INSERT INTO office_crm_deal_buildings VALUES(11,4);
    INSERT INTO office_building_elements VALUES(19,4,2,'10.5000','m2','Kunststof kozijnen','31',NULL),(20,5,2,'10','m2','Ander gebouw','31',NULL)");
foreach (['OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$input=['hours_factor'=>'1,5','hourly_rate'=>'50','seal_factor'=>'2','seal_price'=>'3.25'];
$token=$collab->token($collab->state(1));
$apply=static fn(int $id,int $revision,int $actor,array $values,string $expected)=>$repo->applyMontageRecipe(1,$actor,$id,$revision,$values,$rights,$expected);
$reject(fn()=>$apply(20,2,7,$input,$token));
$reject(fn()=>$apply(19,1,7,$input,$token));
$reject(fn()=>$apply(19,2,8,$input,$token));
$reject(fn()=>$apply(19,2,7,array_replace($input,['seal_factor'=>'999999']),$token));
$expect((int)$db->query('SELECT COUNT(*) FROM office_calc_line_building_sources')->fetchColumn()===0,'Second recipe line failure rolls back first source');
$expect($collab->token($collab->state(1))===$token,'Failed recipe preserves revision');
$initialCost=(float)$db->query('SELECT direct_cost FROM calculation_versions LIMIT 1')->fetchColumn();
$apply(19,2,7,$input,$token);
$lines=$db->query("SELECT code,quantity FROM calculation_lines WHERE code LIKE '%:recipe1-19-%' ORDER BY sort_order")->fetchAll(PDO::FETCH_KEY_PAIR);
$expect((float)$lines['L:recipe1-19-montage']===15.75 && (float)$lines['M:recipe1-19-afdichting']===21.0,'Recipe quantities derived from measured building total');
$expect(abs((float)$db->query('SELECT direct_cost FROM calculation_versions LIMIT 1')->fetchColumn()-$initialCost-855.75)<0.00001,'Both recipe lines included in direct cost');
$reject(fn()=>$apply(19,2,7,$input,$collab->token($collab->state(1))));
$expect((int)$db->query('SELECT COUNT(*) FROM office_calc_line_building_sources WHERE building_element_revision=2')->fetchColumn()===2,'Retry preserves exactly two traceable lines');
echo "OFFICE_CALC_MONTAGE_RECIPE=PASS\n";

putenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED=enabled');
$revision=fn():string=>$collab->token($collab->state(1));
$parts=['labor'=>'0.1234','material'=>'2.4321','equipment'=>'0','subcontract'=>'0','other'=>'0'];
$repo->save(1,7,'mixed','material','Gemengd',1,243,null,$rights,$revision(),'Nieuwe gemengde regel','1.2345','2.4321','st',null,null,null,$parts);
$old=$revision();
$repo->save(1,7,'mixed','labor','Herindeling',1,12,null,$rights,$old,'Primaire kostensoort gewijzigd','1.2345','0.1234','st',null,null,null,$parts);
$reject(fn()=>$repo->remove(1,7,'mixed',$old,'Verouderde revisie',$rights));
$reject(fn()=>$repo->remove(1,8,'mixed',$revision(),'Geen toegang',$rights));
$repo->remove(1,7,'mixed',$revision(),'Vervallen',$rights);
$entry=$collab->history(1,7,$rights)[0];
$detail=$collab->detail(1,7,(int)$entry['id'],$rights);
$before=json_decode($detail['before_json'],true,512,JSON_THROW_ON_ERROR);
$after=json_decode($detail['after_json'],true,512,JSON_THROW_ON_ERROR);
$previous=array_values(array_filter($before['lines'],fn($line)=>$line['code']==='L:mixed'))[0];
$expect($previous['labour_unit_cost']==0.1234 && $previous['material_unit_cost']==2.4321 && $previous['quantity']==1.2345,'Exacte kosten en hoeveelheid in revisie');
$expect($entry['event_kind']==='line_deleted' && $entry['reason']==='Vervallen' && count($before['lines'])===count($after['lines'])+1,'Verwijderhistorie');
$expect(abs(($before['version']['direct_cost']-$after['version']['direct_cost'])-1.2345*(0.1234+2.4321))<0.000001,'Totaal na verwijderen');
echo "OFFICE_CALC_GRID_MUTATIONS=PASS\n";

$db->exec("UPDATE office_crm_opportunities SET revision=5 WHERE id=11");
$state=$collab->read(1,7,$rights,$repo);
$repo->save(1,7,'revision-drift','labor','Controle gewijzigde deal',1,4500,null,$rights,$state['token'],'Scopecontrole');
$expect((int)$db->query('SELECT crm_revision FROM office_calc_crm_drafts WHERE id=1')->fetchColumn()===4,'Original Deal revision preserved');
$reject(fn()=>$collab->read(1,8,$rights,$repo));
$db->exec("UPDATE office_crm_opportunities SET status='closed' WHERE id=11");
$reject(fn()=>$collab->read(1,7,$rights,$repo));
echo "OFFICE_CALC_DEAL_REVISION_ACCESS=PASS\n";

// The same central collaboration check covers worksheet revision conflicts.
(static function (): void {
    require __DIR__.'/OfficeCalcWorksheetTest.php';
})();
