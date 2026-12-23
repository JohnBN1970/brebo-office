<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceKnowledge.php';
use Brebo\Office\Maintenance\OfficeMaintenanceKnowledge;

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
 'CREATE TABLE office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,active INTEGER)',
 'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)',
 'CREATE TABLE office_projects(id INTEGER PRIMARY KEY,code TEXT,title TEXT)',
 'CREATE TABLE office_project_buildings(project_id INTEGER,building_id INTEGER)',
 'CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)',
 'CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT)',
 'CREATE TABLE office_ai_knowledge_revisions(knowledge_id TEXT,revision INTEGER,scope_type TEXT,scope_id TEXT,domain_code TEXT,title TEXT,content TEXT,source_reference TEXT,content_sha256 TEXT,authored_by TEXT,status TEXT DEFAULT \'draft\',approved_by TEXT,approved_at TEXT,PRIMARY KEY(knowledge_id,revision))'
 ,'CREATE TABLE brebo_supplier(id INTEGER PRIMARY KEY,name TEXT,active INTEGER)'
 ,'CREATE TABLE brebo_article(id INTEGER PRIMARY KEY,description TEXT,active INTEGER)'
 ,'CREATE TABLE brebo_supplier_article(id INTEGER PRIMARY KEY,supplier_id INTEGER,article_id INTEGER,supplier_article_no TEXT,use_unit TEXT,active INTEGER)'
 ,'CREATE TABLE brebo_catalog_import(id INTEGER PRIMARY KEY,status TEXT)'
 ,'CREATE TABLE brebo_material_import_reviews(catalog_import_id INTEGER PRIMARY KEY,source_sha256 TEXT,reviewed_at TEXT,actor_id TEXT,reviewed_rows_json TEXT)'
 ,'CREATE TABLE brebo_article_price(id INTEGER PRIMARY KEY,supplier_article_id INTEGER,catalog_import_id INTEGER,net_price TEXT,currency TEXT,quantity_from INTEGER,valid_from TEXT,valid_until TEXT)'
] as $sql) $db->exec($sql);
$db->exec("INSERT INTO office_buildings VALUES(1,'CI A','','','',1),(2,'CI B','','','',1),(3,'CI inactive','','','',0)");
$db->exec("INSERT INTO office_operator_accounts VALUES(1,1,1),(2,1,0),(3,0,1)");
$db->exec("INSERT INTO office_projects VALUES(10,'P10','CI inspectie'),(20,'P20','Ander gebouw'),(30,'P30','Afgeschermd')");
$db->exec("INSERT INTO office_project_buildings VALUES(10,1),(20,2),(30,1),(10,3)");
$db->exec("INSERT INTO office_project_memberships VALUES(10,1,'read'),(20,1,'read'),(10,2,'read'),(10,3,'manage')");
$db->exec("INSERT INTO office_module_permissions VALUES(1,'ai_knowledge','read'),(3,'ai_knowledge','read')");
$db->exec("INSERT INTO office_module_permissions VALUES(1,'materials','read')");
$db->exec("INSERT INTO brebo_supplier VALUES(1,'CI Leverancier',1)");
$db->exec("INSERT INTO brebo_article VALUES(1,'CI EPDM-materiaal',1)");
$db->exec("INSERT INTO brebo_supplier_article VALUES(1,1,1,'EPDM-1','m2',1)");
$db->exec("INSERT INTO brebo_catalog_import VALUES(1,'actief')");
$materialHash=str_repeat('a',64);
$review=$db->prepare('INSERT INTO brebo_material_import_reviews VALUES(?,?,?,?,?)');
$review->execute([1,$materialHash,'2026-12-19 00:00:00','9',json_encode([['supplier'=>'CI Leverancier','article_code'=>'EPDM-1','description'=>'CI EPDM-materiaal','price_date'=>'2026-01-01','currency'=>'EUR','unit'=>'m2','net_price'=>'12.34']],JSON_THROW_ON_ERROR)]);
$db->exec("INSERT INTO brebo_article_price VALUES(1,1,1,'12.34','EUR',1,'2026-01-01',NULL)");

putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');
putenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED=enabled');
putenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED=enabled');
$insert=$db->prepare('INSERT INTO office_ai_knowledge_revisions VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
$make=static function(string $id,int $revision,string $project,string $domain,string $status='approved',bool $goodHash=true,string $reviewer='9')use($insert):void{
 $content='Fictieve bron '.$id.' rev '.$revision;
 $insert->execute([$id,$revision,'project',$project,$domain,'CI kennis',$content,'CI bron',$goodHash?hash('sha256',$content):str_repeat('0',64),'8',$status,$reviewer,'2026-12-10']);
};
$id=str_repeat('a',32);$draft=str_repeat('b',32);$withdrawn=str_repeat('c',32);$corrupt=str_repeat('d',32);$other=str_repeat('e',32);$construction=str_repeat('f',32);$self=str_repeat('1',32);
$make($id,1,'10','inspection');$make($draft,1,'10','inspection');$make($draft,2,'10','inspection','draft');
$make($withdrawn,1,'10','inspection','withdrawn');$make($corrupt,1,'10','inspection','approved',false);
$make($other,1,'20','inspection');$make($construction,1,'10','construction');$make($self,1,'10','inspection','approved',true,'8');
$service=new OfficeMaintenanceKnowledge($db,$db);$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
$reject=static function(callable $fn,string $label)use($check):void{try{$fn();}catch(DomainException|RuntimeException $e){$check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);};
$catalogue=$service->catalogue(1,1,10,'inspection');
$check(count($catalogue)===1 && $catalogue[0]['id']===$id,'Only current independently approved, hash-valid inspection knowledge.');
$check(!array_key_exists('content',$catalogue[0]),'Catalogue does not return content.');
$rule=['title'=>'CI onderhoud','source'=>'CI technische bron','classification'=>'31','material'=>'CI hout','description'=>'CI schilderwerk','unit'=>'m2','kind'=>'preventief','defect_code'=>'','cycle_years'=>'6','cycle_basis'=>'maintenance','building_year_fallback'=>'0','unit_cost_euros'=>'123,45','price_year'=>'2026','price_kind'=>'estimate'];
$reject(fn()=>$service->createRule(1,1,10,'inspection',$rule),'Read member cannot create even with building read.');
$db->exec("UPDATE office_project_memberships SET permission='manage' WHERE project_id=10 AND operator_id=1");
$reject(fn()=>$service->createRule(1,1,10,'inspection',$rule),'Project manager without explicit knowledge create grant denied.');
$db->exec("INSERT INTO office_module_permissions VALUES(1,'ai_knowledge','create')");
$draftId=$service->createRule(1,1,10,'inspection',$rule);
$row=$db->query("SELECT * FROM office_ai_knowledge_revisions WHERE knowledge_id='".$draftId."'")->fetch(PDO::FETCH_ASSOC);
$check($row['status']==='draft' && $row['approved_by']===null && $row['content_sha256']===hash('sha256',$row['content']),'New rule is a source-bound unapproved draft.');
$check(json_decode($row['content'],true)['unit_cost_cents']===12345 && json_decode($row['content'],true)['price_kind']==='estimate','Exact price and provenance encoded.');
$check(count($service->catalogue(1,1,10,'inspection'))===1,'Draft excluded from approved knowledge.');
$reject(fn()=>$service->createRule(1,1,20,'inspection',$rule),'Unlinked project denied.');
foreach([['price_year'=>''],['cycle_years'=>''],['price_kind'=>''],['price_kind'=>'invalid']] as $invalid){
    try{$service->createRule(1,1,10,'inspection',array_replace($rule,$invalid));throw new RuntimeException('Invalid rule accepted');}
    catch(InvalidArgumentException $e){$check(true,'Invalid rule rejected');}
}
$check($service->workspace(1,1,['knowledge_project'=>'10'])['can_create']===true,'Create right exposed only for authorized project.');
$reject(fn()=>$service->materialSources(1,1,20,'construction','EPDM'),'Material catalogue selection cannot cross the building/project link.');
$materials=$service->materialSources(1,1,10,'construction','EPDM');
$check(count($materials)===1 && $materials[0]['unit']==='m2' && $materials[0]['net_price']==='12.34'
    && $materials[0]['valid_from']==='2026-01-01','Only current reviewed EUR material price with exact unit and source receipt is offered.');
$priceToken=$materials[0]['token'];
$materialWorkspace=$service->workspace(1,1,['knowledge_project'=>'10','knowledge_domain'=>'construction',
    'material_browse'=>'1','material_search'=>'EPDM','material_source'=>$priceToken]);
$check(count($materialWorkspace['material_sources'])===1 && $materialWorkspace['material_selected']['token']===$priceToken,
    'Authorized workspace exposes only the exact selected reviewed material price.');

$priceDraftId=$service->createMaterialPriceEvidence(1,1,10,'construction',$priceToken);
$priceDraft=$db->query("SELECT * FROM office_ai_knowledge_revisions WHERE knowledge_id='".$priceDraftId."'")->fetch(PDO::FETCH_ASSOC);
$priceContent=json_decode($priceDraft['content'],true);
$check($priceDraft['status']==='draft' && $priceContent['schema']==='mjop_price_evidence_v1'
    && $priceContent['price_kind']==='cost' && $priceContent['net_price']==='12.34'
    && $priceContent['source_sha256']===$materialHash && $priceContent['price_id']===1,
    'Material source saved as immutable project price evidence, never as maintenance estimate.');
$check($priceContent['schema']!=='mjop_advice_v1','Material price evidence cannot become an MJOP maintenance advice rule.');
$check(count($service->catalogue(1,1,10,'construction'))===1
    && $service->catalogue(1,1,10,'construction')[0]['id']===$construction,
    'Unapproved material price evidence is excluded from approved knowledge catalogue.');
$reject(fn()=>$service->createMaterialPriceEvidence(1,1,10,'inspection',$priceToken),'Material price evidence restricted to construction knowledge.');
$db->exec("DELETE FROM office_module_permissions WHERE operator_id=1 AND module='materials' AND permission='read'");
$reject(fn()=>$service->materialSources(1,1,10,'construction','EPDM'),'Materials read grant required for source listing.');
$reject(fn()=>$service->createMaterialPriceEvidence(1,1,10,'construction',$priceToken),'Materials read grant required at evidence creation.');
$deniedWorkspace=$service->workspace(1,1,['knowledge_project'=>'10','knowledge_domain'=>'construction','material_browse'=>'1']);
$check($deniedWorkspace['can_read_materials']===false && $deniedWorkspace['material_sources']===[],
    'Material source picker is hidden when materials.read is revoked.');

$db->exec("INSERT INTO office_module_permissions VALUES(1,'materials','read')");
$db->exec("INSERT INTO brebo_article_price VALUES(2,1,1,'13.00','EUR',1,'2026-12-19',NULL)");
$reject(fn()=>$service->createMaterialPriceEvidence(1,1,10,'construction',$priceToken),'Replaced material price ID is rejected as stale.');
$db->exec("UPDATE office_ai_knowledge_revisions SET status='approved',approved_by='9',approved_at='2026-12-19' WHERE knowledge_id='".$priceDraftId."'");
$approvedEvidence=array_values(array_filter($service->catalogue(1,1,10,'construction'),static fn(array $row):bool=>$row['id']===$priceDraftId));
$check(count($approvedEvidence)===1 && isset($approvedEvidence[0]['price_evidence']) && !isset($approvedEvidence[0]['suggestion']),
    'Approved price evidence remains historical and is not an MJOP suggestion after the article price is superseded.');
// The global validator must preserve ordinary legacy knowledge in every authorized scope.
$sourceValidator=new \Brebo\Office\Documents\OfficeAiKnowledgeSourceValidator($db,$db);
$ordinary=['content'=>'Fictieve bron','source_reference'=>'CI bron','content_sha256'=>hash('sha256','Fictieve bron')];
foreach(['company'=>'brebo','deal'=>'20','project'=>'10'] as $scopeType=>$scopeId){
    $check($sourceValidator('1',$scopeType,$scopeId,'construction',$ordinary),'Ordinary authorized knowledge preserved for '.$scopeType);
}
$check($sourceValidator('1','project','10','construction',$priceDraft),'Exact reviewed historical price is readable via explicitly injected catalog.');
$check(!$sourceValidator('1','company','brebo','construction',$priceDraft),'Reserved price evidence cannot cross to company scope.');
$check(!$sourceValidator('1','deal','20','construction',$priceDraft),'Reserved price evidence cannot cross to deal scope.');
$check(!$sourceValidator('1','project','10','construction',array_replace($priceDraft,['content_sha256'=>str_repeat('0',64)])),'Invalid evidence hash rejected.');
$approvedEvidenceToken=$priceDraftId.':1:'.$approvedEvidence[0]['sha256'];
$selectedEvidence=$service->workspace(1,1,['knowledge_project'=>'10','knowledge_domain'=>'construction','knowledge_source'=>$approvedEvidenceToken]);
$check(($selectedEvidence['selected']['id']??null)===$priceDraftId,
    'Approved material price evidence can be opened from its exact source revision and hash.');

$db->exec("UPDATE brebo_article_price SET net_price='99.00' WHERE id=1");
$check(array_values(array_filter($service->catalogue(1,1,10,'construction'),static fn(array $row):bool=>$row['id']===$priceDraftId))===[],
    'Approved price evidence is hidden if its material row no longer matches the reviewed import receipt.');



$check($service->catalogue(1,1,10,'construction')[0]['id']===$construction,'Construction domain available separately.');
$projects=$service->projects(1,1);
$check(array_column($projects,'id')===[10],'Only authorized linked project is listed.');
$workspace=$service->workspace(1,1,['knowledge_project'=>'10','knowledge_domain'=>'inspection']);
$check($workspace['project']===10 && count($workspace['catalogue'])===1 && $workspace['selected']===null,'Explicit selection returns catalogue without content.');
$token=$id.':1:'.$catalogue[0]['sha256'];
$selected=$service->workspace(1,1,['knowledge_project'=>'10','knowledge_source'=>$token]);
$check($selected['selected']['id']===$id,'Exact source can be read in workspace.');
$reject(fn()=>$service->workspace(1,1,['knowledge_project'=>'20']),'Forged unlinked project rejected.');
$reject(fn()=>$service->workspace(1,1,['knowledge_project'=>['10']]),'Array query rejected.');
$rows=$service->select(1,1,10,'inspection',$catalogue);
$check(count($rows)===1 && $rows[0]['id']===$id && $rows[0]['revision']===1 && $rows[0]['sha256']===$catalogue[0]['sha256'],'Exact selected source and revision.');
$reject(fn()=>$service->catalogue(1,1,20,'inspection'),'Unrelated project even when actor can read it.');
$reject(fn()=>$service->catalogue(1,1,30,'inspection'),'Building permission is not project knowledge permission.');
$reject(fn()=>$service->catalogue(2,1,10,'inspection'),'Missing AI knowledge permission.');
$reject(fn()=>$service->catalogue(3,1,10,'inspection'),'Inactive actor.');
$reject(fn()=>$service->catalogue(1,3,10,'inspection'),'Inactive building.');
$reject(fn()=>$service->catalogue(1,1,10,'calculation'),'Unrelated domain.');
$reject(fn()=>$service->select(1,1,10,'inspection',[$catalogue[0],$catalogue[0]]),'Duplicate source.');
$reject(fn()=>$service->select(1,1,10,'inspection',[array_replace($catalogue[0],['sha256'=>str_repeat('0',64)])]),'Changed content hash.');
$reject(fn()=>$service->select(1,1,10,'inspection',[array_replace($catalogue[0],['id'=>$other])]),'Cross-project source.');
$make($id,2,'10','inspection');
$reject(fn()=>$service->select(1,1,10,'inspection',$catalogue),'Old revision cannot silently become new revision.');
$stale=$service->workspace(1,1,['knowledge_project'=>'10','knowledge_source'=>$token]);
$check($stale['selected']===null && $stale['error']!=='','Stale source never silently changes revision.');
$latest=$service->catalogue(1,1,10,'inspection');$check($latest[0]['revision']===2,'New approved revision can be deliberately selected.');
$db->exec("UPDATE office_ai_knowledge_revisions SET status='withdrawn' WHERE knowledge_id='".$id."' AND revision=2");
$reject(fn()=>$service->select(1,1,10,'inspection',$latest),'Withdrawn knowledge rejected.');
$check($service->catalogue(1,1,10,'inspection')===[],'No fallback to old approved revision.');
putenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED=disabled');
$reject(fn()=>$service->catalogue(1,1,10,'construction'),'Disabled flag fails closed.');
echo "MJOP_APPROVED_KNOWLEDGE_CONTRACTS_PASS checks=$n\n";
