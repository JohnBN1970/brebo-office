<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeBuildingDocumentTakeoff.php';
use Brebo\Office\Documents\{OfficeBuildingDocumentTakeoff,OfficeDocumentTakeoffParser,OfficePrivateFileStorage};
use Brebo\Office\Calculation\OfficeCalcDraftCollaboration;

$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); };
$reject=static function(callable $run,string $message):void { try { $run(); } catch (DomainException|RuntimeException $error) { return; } throw new LogicException($message); };
$parsed=OfficeDocumentTakeoffParser::parse("Merk;Omschrijving;Aantal;Breedte (mm);Hoogte (mm);Pagina\nK01;Kozijn;16;1200;1500;3\nK02;Nulregel;0;1000;1200;3\nK03;Ontbrekend;;1000;1200;4");
$assert(count($parsed['rows'])===3&&$parsed['rows'][0]['width_m']==='1.20000000'&&$parsed['rows'][0]['quantity']==='16.0000','Explicit schedule dimensions/quantity');
$assert($parsed['rows'][1]['quantity']==='0.0000'&&$parsed['rows'][2]['quantity']===''&&$parsed['rows'][2]['issues']!==[],'Zero and unknown differ');
$unknown=OfficeDocumentTakeoffParser::parse("| Positie | Aantal | Breedte | Hoogte |\n|---|---|---|---|\n| A | 2 | 1200 | 1,5 m |");
$assert($unknown['rows'][0]['width_m']===''&&$unknown['rows'][0]['height_m']==='1.50000000','No guessing millimetres');
$assert(OfficeDocumentTakeoffParser::parse('K01 x16 1200x1500')['rows']===[],'Unstructured text cannot silently become facts');
$ambiguous=OfficeDocumentTakeoffParser::parse("Merk;Aantal;Qty;Breedte (m);Breedte (mm)\nK01;2;20;1;1000");
$assert($ambiguous['rows']===[]&&$ambiguous['issues']!==[],'Duplicate quantity or dimension columns cannot silently select one source');
$reordered=OfficeDocumentTakeoffParser::parse("Merk;Aantal;Omschrijving\nK01;2;Eerste\nOmschrijving;Aantal;Merk\nTweede;3;K02");
$assert(count($reordered['rows'])===2&&$reordered['rows'][1]['position']==='K02'&&$reordered['rows'][1]['quantity']==='3.0000','A second explicit table header replaces its previous column positions');
$reject(fn()=>OfficeDocumentTakeoffParser::review(['position'=>'X','description'=>'X','quantity'=>'1.000,00','width_m'=>'1','height_m'=>'1','classification'=>'31']),'Ambiguous number accepted');

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
    'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)',
    'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
    'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER)',
    'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER)',
    'CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,status TEXT)',
    'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT)',
    'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,sort_order INTEGER,quantity TEXT,unit_cost TEXT)',
    'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY,draft_id INTEGER)',
    'CREATE TABLE office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,active INTEGER)',
    'CREATE TABLE office_crm_deal_buildings(opportunity_id INTEGER,building_id INTEGER)',
    'CREATE TABLE office_building_element_grants(operator_id INTEGER,building_id INTEGER,opportunity_id INTEGER)',
    'CREATE TABLE office_building_register_grants(operator_id INTEGER,building_id INTEGER)',
    'CREATE TABLE office_building_elements(id INTEGER PRIMARY KEY AUTOINCREMENT,building_id INTEGER,housing_type_id INTEGER,classification_code TEXT,element_code TEXT,description TEXT,unit TEXT,quantity TEXT,source_kind TEXT,source_reference TEXT,revision INTEGER DEFAULT 1)',
    'CREATE TABLE office_housing_types(id INTEGER PRIMARY KEY,building_id INTEGER)',
    'CREATE TABLE office_projects(id INTEGER PRIMARY KEY)',
    'CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)',
    'CREATE TABLE office_project_buildings(project_id INTEGER,building_id INTEGER)',
    'CREATE TABLE office_document_originals(id INTEGER PRIMARY KEY,sha256 TEXT,storage_provider TEXT,storage_key TEXT,byte_size INTEGER)',
    'CREATE TABLE office_documents(id INTEGER PRIMARY KEY,original_id INTEGER,title TEXT,original_filename TEXT,mime_type TEXT,lifecycle_status TEXT)',
    'CREATE TABLE office_document_contexts(document_id INTEGER,context_type TEXT,context_id TEXT)',
    'CREATE TABLE office_building_audit_events(id INTEGER PRIMARY KEY AUTOINCREMENT,building_id INTEGER,operator_id INTEGER,event_type TEXT,context_type TEXT,context_id INTEGER,before_json TEXT,after_json TEXT)',
] as $sql) $db->exec($sql);
$db->exec("INSERT INTO office_operator_accounts VALUES(7,1,1),(8,1,1); INSERT INTO office_crm_opportunities VALUES(11,4,'proposal','open');
    INSERT INTO office_calc_crm_drafts VALUES(1,11,4,NULL,7,101); INSERT INTO office_calc_crm_draft_collaborators VALUES(1,8);
    INSERT INTO calculations VALUES(51,NULL,101,'draft'); INSERT INTO calculation_versions VALUES(61,51,1,'draft','1200.00000000');
    INSERT INTO calculation_lines VALUES(71,61,1,'16.0000','75.0000'); INSERT INTO office_buildings VALUES(4,'Gebouw A',1),(5,'Gebouw B',1);
    INSERT INTO office_crm_deal_buildings VALUES(11,4); INSERT INTO office_building_element_grants VALUES(7,4,11);
    INSERT INTO office_building_register_grants VALUES(7,4); INSERT INTO office_projects VALUES(10),(99);
    INSERT INTO office_project_memberships VALUES(10,7,'read'); INSERT INTO office_project_buildings VALUES(10,4),(99,5)");
foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED',
    'OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED','OFFICE_BUILDING_ELEMENT_GRANTS_SCHEMA_VERIFIED','OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED',
    'OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED=');putenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED=');
$root=sys_get_temp_dir().'/office-takeoff-'.bin2hex(random_bytes(6));mkdir($root,0700);
$rights=static fn(PDO $db,int $actor,int $deal):bool=>in_array($actor,[7,8],true)&&$deal===11;
$audit=new OfficeCalcDraftCollaboration($db);$token=static fn():string=>$audit->token($audit->state(1));
try {
    $storage=new OfficePrivateFileStorage($root);
    $register=static function(int $id,string $content,string $mime='text/plain')use($db,$storage,$root):void {
        $file=$root.'/input-'.$id;file_put_contents($file,$content);$stored=$storage->put($file);
        $q=$db->prepare('INSERT INTO office_document_originals VALUES(?,?,?,?,?)');$q->execute([$id,$stored['sha256'],$stored['storage_provider'],$stored['storage_key'],$stored['size']]);
        $q=$db->prepare('INSERT INTO office_documents VALUES(?,?,?,?,?,?)');$q->execute([$id,$id,'Fictief document '.$id,'bron-'.$id.'.txt',$mime,'active']);
    };
    $register(1,"Merk;Omschrijving;Aantal;Breedte (mm);Hoogte (mm);Pagina\nK01;Kozijn A;16;1200;1500;3");
    $register(2,"Merk;Aantal\nGEHEIM;100");$register(3,"Merk;Aantal\nANDER;1");
    $db->exec("INSERT INTO office_document_contexts VALUES(1,'project','10'),(2,'building','4'),(2,'project','99'),(3,'building','5')");
    $service=new OfficeBuildingDocumentTakeoff($db,$rights,$storage);$before=$audit->state(1);
    $assert(array_column($service->candidates(7,1,4),'id')===[1],'Filter every linked context before exposing document names');
    $reject(fn()=>$service->propose(8,1,4,[1],$token()),'Draft collaborator gained building write');
    $reject(fn()=>$service->propose(7,1,5,[3],$token()),'Other building accepted');
    $reject(fn()=>$service->propose(7,1,4,[2],$token()),'Extra unauthorized project accepted');
    $proposal=$service->propose(7,1,4,[1],$token());
    $assert($service->validatePendingReview(7,1,$proposal)===$proposal,'Authorized pending review can display its cached original evidence');
    $reject(fn()=>$service->validatePendingReview(8,1,$proposal),'Pending source disclosure accepted for a different operator');
    $reject(fn()=>$service->validatePendingReview(7,1,array_replace($proposal,['expires'=>time()-1])),'Expired cached evidence remained available');
    $assert($before===$audit->state(1)&&(int)$db->query('SELECT COUNT(*) FROM office_building_elements')->fetchColumn()===0,'Extraction changed canonical facts');
    $row=['reviewed'=>'1','position'=>'K01','description'=>'Kozijn A gecontroleerd','quantity'=>'17','width_m'=>'1.2','height_m'=>'1.5','classification'=>'31'];
    $reject(fn()=>$service->publish(7,1,$proposal,[0=>array_replace($row,['reviewed'=>'0'])],'Controle'),'Missing review accepted');
    $result=$service->publish(7,1,$proposal,[0=>$row],'Aantal handmatig gecontroleerd op tekening');$element=$result['elements'][0];
    $assert($result['status']==='published'&&$element['quantity']==='17.0000'&&$element['area_m2']==='30.60000000'&&$element['perimeter_m']==='91.80000000','Reviewed exact takeoff');
    $assert($element['source']['quantity']==='16.0000'&&$element['source']['source_page']===3,'Detected values and page preserved');
    $assert($before===$audit->state(1),'Building publication changed financial rows or calculation history');
    $geometry=$service->reviewedGeometry(7,1,4,$element['element_id']);
    $assert($geometry['width_m']==='1.20000000'&&$geometry['source_page']===3&&$geometry['element_revision']===1&&$geometry['quantity']==='17.0000','Exact reviewed geometry available');
    // Real reviewed document and material import receipts, with a synthetic
    // authorized recipe projection. No client-supplied price or geometry.
    foreach(['MaterialImportRows','MaterialCatalogStore','MaterialCatalogPublisher','PdoMaterialCatalogStore','MaterialCatalogReadModel','OfficeMaterialAccess'] as $class)
        require_once __DIR__.'/../src/Materials/'.$class.'.php';
    foreach(['OfficeCalcDraftMaterialSource','OfficeCalcReviewedCuttingPreview','OfficeCalcBuildingRecipe'] as $class)
        require_once __DIR__.'/../src/Calculation/'.$class.'.php';
    $db->exec("CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);
        INSERT INTO office_module_permissions VALUES(7,'materials','read'),(8,'materials','read');
        CREATE TABLE brebo_supplier(id INTEGER PRIMARY KEY,name TEXT,active INTEGER);
        CREATE TABLE brebo_article(id INTEGER PRIMARY KEY AUTOINCREMENT,code TEXT UNIQUE,description TEXT,search_text TEXT,base_unit TEXT,cost_category TEXT,active INTEGER,created INTEGER,changed INTEGER);
        CREATE TABLE brebo_supplier_article(id INTEGER PRIMARY KEY AUTOINCREMENT,article_id INTEGER,supplier_id INTEGER,supplier_article_no TEXT,order_unit TEXT,use_unit TEXT,conversion_factor TEXT,minimum_order TEXT,active INTEGER);
        CREATE TABLE brebo_catalog_import(id INTEGER PRIMARY KEY AUTOINCREMENT,supplier_id INTEGER,standard TEXT,source_name TEXT,source_hash TEXT UNIQUE,price_date TEXT,status TEXT,record_count INTEGER,created INTEGER);
        CREATE TABLE brebo_article_price(id INTEGER PRIMARY KEY AUTOINCREMENT,supplier_article_id INTEGER,catalog_import_id INTEGER,valid_from TEXT,valid_until TEXT,quantity_from INTEGER,net_price TEXT,currency TEXT);
        CREATE TABLE brebo_material_import_reviews(catalog_import_id INTEGER PRIMARY KEY,actor_id TEXT,source_sha256 TEXT,source_reference TEXT,source_json TEXT,reviewed_rows_json TEXT,reviewed_at INTEGER);
        INSERT INTO brebo_supplier VALUES(1,'Fictief',1)");
    $publisher=new \Brebo\Office\Materials\MaterialCatalogPublisher(new \Brebo\Office\Materials\PdoMaterialCatalogStore($db),
        new \Brebo\Office\Materials\MaterialImportRows(),static fn(string $actor):bool=>$actor==='7');
    $article=['supplier'=>'Fictief','article_code'=>'P4000','description'=>'Fictief profiel 44x69','unit'=>'m','price'=>'20','price_quantity'=>'1',
        'discount_percentage'=>'0','price_date'=>'2026-12-01','currency'=>'EUR','approved'=>true,'price_is_ex_vat'=>true,
        'source_price_unit'=>'handelslengte','use_per_price_unit'=>'4','stock_profile_key'=>'wood-44x69','stock_length_mm'=>'4000',
        'stock_pack_size'=>'1','stock_price_basis'=>'stock'];
    $publisher->publish('7',1,['sha256'=>str_repeat('b',64),'reference'=>'fixture:catalog'],[$article,
        array_replace($article,['article_code'=>'P6000','stock_length_mm'=>'6000','use_per_price_unit'=>'6','price'=>'22']),
        array_replace($article,['article_code'=>'OTHER','stock_profile_key'=>'other-profile'])],1000);
    $materialSource=new \Brebo\Office\Calculation\OfficeCalcDraftMaterialSource(new \Brebo\Office\Materials\MaterialCatalogReadModel($db),
        new \Brebo\Office\Materials\OfficeMaterialAccess($db));
    $articleIds=$db->query("SELECT sa.supplier_article_no,sa.id,p.id AS price_id FROM brebo_supplier_article sa JOIN brebo_article_price p ON p.supplier_article_id=sa.id")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $anchorId=(int)$articleIds['P4000']['id'];$anchorPrice=(int)$articleIds['P4000']['price_id'];
    $alternativeId=(int)$articleIds['P6000']['id'];$alternativePrice=(int)$articleIds['P6000']['price_id'];
    $otherId=(int)$articleIds['OTHER']['id'];$otherPrice=(int)$articleIds['OTHER']['price_id'];
    $price=$materialSource->choose('7',$anchorId,$anchorPrice,'2026-12-12');
    $source=['id'=>$element['element_id'],'building_id'=>4,'revision'=>1,'housing_type_id'=>null,'quantity'=>'17.0000','unit'=>'st',
        'source_kind'=>'drawing','source_reference'=>$geometry['source_reference']];
    $group=\Brebo\Office\Calculation\OfficeCalcBuildingRecipe::calculate([
        'recipe_instance_id'=>'test','recipe_name'=>'Omtrekprofiel','width_m'=>'1.2','height_m'=>'1.5',
        'lines'=>[['key'=>'wood','description'=>'Profiel','cost_type'=>'material','unit'=>'m','basis'=>'perimeter_m','factor'=>'1','unit_cost'=>'5','loss_pct'=>'10']]
    ],$source,['wood'=>$price]);
    $group['requires_recalculation']=false;$group['snapshot_hash']='fixture';
    $group['lines'][0]+= ['requires_recalculation'=>false,'actual_quantity'=>null,'included'=>true,'rule_type'=>'normal'];
    $group['canonical_lines']=[['line_id'=>'rcp-test-wood','source_building_id'=>4,'building_element_id'=>$element['element_id'],'building_element_revision'=>1,
        'price_source_type'=>'article','source_reference'=>'sales:price:'.$anchorPrice,'cost_components'=>$group['lines'][0]['cost_components'],'direct_total'=>$group['lines'][0]['cost_total']]];
    $resolve=static fn(array $groups):array=>\Brebo\Office\Calculation\OfficeCalcReviewedCuttingPreview::resolve($service,$materialSource,7,1,$groups,'test:wood','2026-12-12');
    $resolved=$resolve([$group]);
    $cutSourceHash=$proposal['documents'][1]['sha256'];
    $cutOriginalPath=$storage->authorizedPath('originals/'.substr($cutSourceHash,0,2).'/'.$cutSourceHash);
    $cutOriginalBytes=file_get_contents($cutOriginalPath);
    $assert(is_string($cutOriginalBytes)&&$resolved['geometry']['document_context_hash']===$proposal['documents'][1]['context_hash'],'Cutting confirmation retains the verified original context');
    try {
        file_put_contents($cutOriginalPath,str_repeat('x',strlen($cutOriginalBytes)));
        $reject(fn()=>$resolve([$group]),'Same-size corrupted original bytes must block cutting proposals');
    } finally {
        file_put_contents($cutOriginalPath,$cutOriginalBytes);
    }
    $assert($resolve([$group])['token']===$resolved['token'],'Restored verified source retains the same proposal token');
    $parameters=['kerf_mm'=>3,'end_trim_mm'=>5,'min_reusable_mm'=>300,'max_handling_mm'=>6500];
    $cut=static fn(array $r,array $variants=[],?string $token=null,bool $confirmed=true):array=>\Brebo\Office\Calculation\OfficeCalcReviewedCuttingPreview::propose($materialSource,7,$r,$variants,$parameters,'2026-12-12',$token??$r['token'],$confirmed);
    $result=$cut($resolved,[$alternativeId.':'.$alternativePrice]);
    $assert($result['prepared']['net_quantity_m']==='91.8000'&&$result['budgeted']['required_quantity']===$group['lines'][0]['required_quantity']
        &&$result['budgeted_material_cents']==='50490'&&$result['cutting_plan']['chosen']['net_mm']===91800,'Real document-to-catalogue cutting preview reconciles budget');
    $assert($result['cutting_plan']['chosen']['variant']['price_id']===$alternativePrice&&$result['cutting_plan']['global_optimum_proven']===false,'Compare reviewed compatible article variants');
    $reject(fn()=>$cut($resolved,[$otherId.':'.$otherPrice]),'Incompatible profile used');
    $reject(fn()=>$cut($resolved,[$alternativeId.':'.$anchorPrice]),'Forged price revision used');
    $reject(fn()=>$cut($resolved,[],'invalid-token'),'Stale selection used');
    $reject(fn()=>$cut($resolved,[],null,false),'Unconfirmed straight geometry used');
    $reject(fn()=>$resolve([array_replace($group,['quantity_override'=>'18.0000'])]),'Scope override used');
    $bad=$group;$bad['input']['width_m']='1.2001';
    $reject(fn()=>$resolve([$bad]),'Rounded or changed cutting dimension used');
    $reject(fn()=>\Brebo\Office\Calculation\OfficeCalcReviewedCuttingPreview::resolve($service,$materialSource,8,1,[$group],'test:wood','2026-12-12'),'Unauthorized reviewed source used');
    $db->exec('UPDATE office_building_elements SET revision=2');
    $reject(fn()=>$resolve([$group]),'Superseded measurement used');
    $db->exec('UPDATE office_building_elements SET revision=1');
    $assert($before===$audit->state(1),'Cutting preview changed financial state');
    echo "OFFICE_CALC_REVIEWED_CUTTING_PREVIEW=PASS\n";
    $assert($service->receipt(7,1,4,$proposal['id'])['review_hash']!==null,'Accepted review receipt');
    $assert($service->publish(7,1,$proposal,[0=>$row],'Aantal handmatig gecontroleerd op tekening')['status']==='already_imported','Replay duplicates sources');
    $reject(fn()=>$service->publish(7,1,$proposal,[0=>array_replace($row,['quantity'=>'18'])],'Aantal handmatig gecontroleerd op tekening'),'Changed replay accepted');
    $assert((int)$db->query('SELECT COUNT(*) FROM office_building_elements')->fetchColumn()===1,'Replay created element');
    $second=$service->propose(7,1,4,[1],$token());
    $reject(fn()=>$service->publish(7,1,$second,[0=>$row],'Nieuwe review'),'Duplicate mark without explicit target accepted');
    $updated=array_replace($row,['quantity'=>'18','target_id'=>(string)$element['element_id'],'target_revision'=>'1']);
    $service->publish(7,1,$second,[0=>$updated],'Bestaand bouwdeel expliciet herzien');
    $assert((int)$db->query('SELECT revision FROM office_building_elements')->fetchColumn()===2,'Existing source revision not advanced');
    $assert($service->reviewedGeometry(7,1,4,$element['element_id'])['area_m2']==='32.40000000','Revised geometry provenance');
    $db->exec("INSERT INTO office_housing_types VALUES(7,4); INSERT INTO office_building_elements(id,building_id,housing_type_id,classification_code,element_code,description,unit,quantity,source_kind,source_reference,revision)
        VALUES(90,4,7,'31','TYPE','Per woningtype','st','2.0000','manual','native-type-source',1),(91,4,NULL,'31','BESTAAND','Ander gebouwmerk','st','5.0000','manual','native-source',1)");
    $bounded=$service->propose(7,1,4,[1],$token());
    $assert(!in_array(90,array_map('intval',array_column($bounded['existing_elements'],'id')),true),'A building-total review must not offer a per-type source as a replacement target');
    $readSources=static fn():array=>$db->query('SELECT * FROM office_building_elements ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $intact=$readSources();$auditCount=(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn();
    $reject(fn()=>$service->publish(7,1,$bounded,[0=>array_replace($row,['target_id'=>'90','target_revision'=>'1'])],'Gebouwtotaal'),'A guessed type target changed per-dwelling quantities');
    $reject(fn()=>$service->publish(7,1,$bounded,[0=>array_replace($row,['position'=>'BESTAAND','target_id'=>(string)$element['element_id'],'target_revision'=>'2'])],'Hernoemen'),'An update created a duplicate building-level mark');
    $reject(fn()=>$service->publish(7,1,$bounded,[0=>array_replace($row,['position'=>'NIEUW-A']),'00'=>array_replace($row,['position'=>'NIEUW-B'])],'Dubbel bronnummer'),'Two aliases selected the same detected source row twice');
    $assert($readSources()===$intact&&(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()===$auditCount,'Rejected source scopes and collisions are atomic');
    $db->exec('DELETE FROM office_building_elements WHERE id IN (90,91); DELETE FROM office_housing_types WHERE id=7');
    $pending=$service->propose(7,1,4,[1],$token());
    $db->exec("UPDATE calculation_lines SET quantity='19.0000'");
    $reject(fn()=>$service->publish(7,1,$pending,[0=>array_replace($row,['position'=>'K02'])],'Controle'),'Stale calculation accepted');
    $db->exec("UPDATE calculation_lines SET quantity='16.0000'");
    $pending=$service->propose(7,1,4,[1],$token());
    $db->exec("INSERT INTO office_document_contexts VALUES(1,'project','99')");
    $reject(fn()=>$service->validatePendingReview(7,1,$pending),'Cached review leaked source text after adding an unauthorized document context');
    $reject(fn()=>$service->publish(7,1,$pending,[0=>array_replace($row,['position'=>'K02'])],'Controle'),'Revoked source access accepted');
    $db->exec("DELETE FROM office_document_contexts WHERE document_id=1 AND context_id='99'");
    $db->exec("UPDATE office_documents SET lifecycle_status='withdrawn' WHERE id=1");
    $reject(fn()=>$service->validatePendingReview(7,1,$pending),'Cached review leaked a withdrawn original');
    $db->exec("UPDATE office_documents SET lifecycle_status='active' WHERE id=1");
    $sourceHash=$pending['documents'][1]['sha256'];
    $db->prepare('UPDATE office_document_originals SET sha256=? WHERE id=1')->execute([str_repeat('0',64)]);
    $reject(fn()=>$service->validatePendingReview(7,1,$pending),'Changed document identity reused cached recognition');
    $db->prepare('UPDATE office_document_originals SET sha256=? WHERE id=1')->execute([$sourceHash]);
    $db->exec('DELETE FROM office_building_element_grants');
    $reject(fn()=>$service->validatePendingReview(7,1,$pending),'Cached source disclosed after building access withdrawal');
    $reject(fn()=>$service->publish(7,1,$pending,[0=>array_replace($row,['position'=>'K02'])],'Controle'),'Revoked building write accepted');
    $db->exec('INSERT INTO office_building_element_grants VALUES(7,4,11)');
    $db->exec("CREATE TRIGGER reject_document_audit BEFORE INSERT ON office_building_audit_events BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
    $reject(fn()=>$service->publish(7,1,$pending,[0=>array_replace($row,['position'=>'K02'])],'Controle'),'Audit failure accepted');
    $assert((int)$db->query('SELECT COUNT(*) FROM office_building_elements')->fetchColumn()===1&&$before===$audit->state(1),'Audit failure did not roll back');
    $db->exec('DROP TRIGGER reject_document_audit');
    $staleSource=$service->propose(7,1,4,[1],$token());$db->exec("UPDATE office_building_elements SET revision=revision+1");
    $reject(fn()=>$service->publish(7,1,$staleSource,[0=>array_replace($row,['position'=>'K02'])],'Controle'),'Stale building accepted');
    $assert($service->reviewedGeometry(7,1,4,$element['element_id'])===null,'Changed source reused old geometry');
    $originalPath=$storage->authorizedPath('originals/'.substr($sourceHash,0,2).'/'.$sourceHash);
    $originalBytes=file_get_contents($originalPath);file_put_contents($originalPath,'FICTIEF beschadigd origineel');
    $reject(fn()=>$service->propose(7,1,4,[1],$token()),'Corrupted original bytes produced proposals');
    file_put_contents($originalPath,$originalBytes);
    $register(4,'%PDF-fictitious-test','application/pdf');$db->exec("INSERT INTO office_document_contexts VALUES(4,'building','4')");
    $reject(fn()=>$service->propose(7,1,4,[4],$token()),'Missing extractor fabricated facts');
    $extractCalls=0;$extracted=new OfficeBuildingDocumentTakeoff($db,$rights,$storage,static function(string $bytes,string $mime,string $name)use(&$extractCalls):array {
        $extractCalls++;return ['status'=>'extracted','text'=>"| Merk | Aantal | Breedte (m) | Hoogte (m) |\n| X | 1 | 1.2356 | 2.3456 |",'extractor'=>'fixture_existing_contract'];
    });
    $pdfProposal=$extracted->propose(7,1,4,[4],$token());
    $assert($extractCalls===1&&$pdfProposal['rows'][0]['width_m']==='1.23560000','Existing managed extraction adapter not connected');
    echo "OFFICE_BUILDING_DOCUMENT_TAKEOFF=PASS\n";
} finally {
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
    rmdir($root);
}
