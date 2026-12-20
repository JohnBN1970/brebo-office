<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Calculation/OfficeCalcExternalHistoryStore.php';
require_once __DIR__.'/../src/Quotation/OfficeCalculationQuotationDraft.php';
require_once __DIR__.'/../src/Quotation/OfficeIssuedQuotationPdf.php';
use Brebo\Office\Calculation\{OfficeCalcExternalHistoryStore,OfficeCalcDraftCollaboration};
use Brebo\Office\Quotation\{OfficeCalculationQuotationDraft,OfficeIssuedQuotationPdf};

// Standalone disposable fixture; private evidence is synthetic unless injected
// by a deliberately private local runtime probe. No actual database is used.
function exerciseExternalConfirmation(?array $structure=null,?array $realUpload=null):void
{
    $flags=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED'=>'enabled',
        'OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED'=>'enabled','OFFICE_TEST_CALC_EXTERNAL_PREVIEW_ENABLED'=>'enabled',
        'OFFICE_CALC_CRM_SCHEMA_VERIFIED'=>'enabled','OFFICE_QUOTATIONS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED'=>'enabled','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED'=>'enabled','OFFICE_CALC_LABOR_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED'=>'disabled','OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED'=>'enabled'];
    $prior=[];foreach($flags as $key=>$value){$prior[$key]=getenv($key);putenv($key.'='.$value);}
    $ok=static function(bool $value,string $label):void {if(!$value)throw new RuntimeException($label);echo 'EXTERNAL_CONFIRM_PASS='.$label.PHP_EOL;};
    $reject=static function(callable $fn,string $label)use($ok):void{try{$fn();}catch(DomainException $e){$ok(true,$label);return;}$ok(false,$label);};
    try {
        $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec(<<<'SQL'
CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
INSERT INTO office_operator_accounts VALUES(1,1,1),(2,1,1),(3,1,1);
CREATE TABLE office_test_site_administrators(operator_id INTEGER PRIMARY KEY);
INSERT INTO office_test_site_administrators VALUES(1);
CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT,relation_id INTEGER,contact_id INTEGER,title TEXT,currency TEXT);
INSERT INTO office_crm_opportunities VALUES(1,1,'proposal','open',1,NULL,'FICTIEF','EUR');
CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,calculation_id INTEGER,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER);
INSERT INTO office_calc_crm_drafts VALUES(1,1,1,1,NULL,1);
CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER);
INSERT INTO office_calc_crm_draft_collaborators VALUES(1,2);
CREATE TABLE office_calc_calculations(id INTEGER PRIMARY KEY,project_id INTEGER);
INSERT INTO office_calc_calculations VALUES(1,NULL);
CREATE TABLE office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER UNIQUE);
INSERT INTO office_order_number_series VALUES(1,1);
CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,status TEXT,code TEXT,title TEXT);
INSERT INTO calculations VALUES(1,NULL,1,'draft','FICTIEF','FICTIEF');
CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT DEFAULT '0.00000000',sales_price TEXT DEFAULT '0.00');
INSERT INTO calculation_versions VALUES(1,1,1,'draft','0.00000000','0.00');
CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT,material_unit_cost TEXT,equipment_unit_cost TEXT,subcontracting_unit_cost TEXT,other_unit_cost TEXT,calc_labor_norm TEXT,calc_labor_hours TEXT,calc_labor_hourly_rate TEXT,calc_labor_driver TEXT,source_details TEXT,price_source_type TEXT DEFAULT 'manual',office_source_id TEXT,source_reference TEXT,source_supplier TEXT,source_unit_price TEXT,source_price_date TEXT,source_document_id TEXT);
CREATE TABLE office_calc_external_version_sources(version_id INTEGER PRIMARY KEY,calculation_id INTEGER,source_sha256 TEXT,source_manifest_sha256 TEXT,modified_at_utc TEXT,modified_origin TEXT,mapping_version TEXT,review_sha256 TEXT,commercial_json TEXT,commercial_sha256 TEXT,reviewed_by INTEGER,confirmed_by INTEGER,confirmed_at TEXT,confirmed_rows_sha256 TEXT,created_at TEXT,UNIQUE(calculation_id,source_sha256));
CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT);
CREATE TABLE office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id INTEGER,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT);
CREATE TABLE office_calc_version_headings(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,code_system TEXT,heading_code TEXT,title TEXT,sort_order INTEGER,parent_heading_id INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,UNIQUE(version_id,code_system,heading_code));
CREATE TABLE office_calc_heading_line_links(heading_id INTEGER,calculation_line_id INTEGER PRIMARY KEY);
CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,relation_id INTEGER,opportunity_id INTEGER,contact_id INTEGER,calculation_id INTEGER,calculation_version INTEGER,quotation_type TEXT,title TEXT,status TEXT,currency TEXT,version INTEGER,created_by INTEGER,amount_ex_vat_cents INTEGER DEFAULT 0,updated_at TEXT,approved_by INTEGER,approved_at TEXT);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT,created_by INTEGER,PRIMARY KEY(quotation_id,version));
CREATE TABLE office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,opportunity_id INTEGER,draft_id INTEGER,calculation_version INTEGER,cost_json TEXT,cost_sha256 TEXT,PRIMARY KEY(quotation_id,quotation_version));
SQL);
        $sha=str_repeat('a',64);$msha=str_repeat('f',64);
        $row=['line_type'=>'item','description'=>'FICTIEF prijsregel','unit'=>'st','quantity'=>'2.0000',
            'labour_unit_cost'=>'20.0000','material_unit_cost'=>'3.0000','equipment_unit_cost'=>'0.0000','subcontracting_unit_cost'=>'0.0000','other_unit_cost'=>'0.0000',
            'calc_labor_norm'=>'0.5000','calc_labor_hours'=>'1.0000','calc_labor_hourly_rate'=>'40.0000','calc_labor_driver'=>'norm',
            'source_details'=>'{"_office_rule_v1":{"type":"normal","vat_percent":"21.00"}}'];
        $components=['labor'=>'40','material'=>'6','equipment'=>'0','subcontract'=>'0','other'=>'0'];
        $tail=[['itemtype'=>'32','loon'=>'40','materiaal'=>'6','totaal'=>'46'],['itemtype'=>'1','percentage'=>'0.10','loon'=>'4','materiaal'=>'0.60','subtotaal'=>'4.60'],
            ['itemtype'=>'4','totaal'=>'50.60'],['itemtype'=>'64','totaal'=>'50.60'],['itemtype'=>'256','bedrag'=>'50.60','percentage'=>'0.21','subtotaal'=>'10.63'],
            ['itemtype'=>'512','bedrag'=>'0','percentage'=>'0.09','subtotaal'=>'0'],['itemtype'=>'128','bedrag'=>'50.60','subtotaal'=>'10.63','totaal'=>'61.23']];
        $candidate=['contract'=>'office-calc-access-native-candidate-v1','mapping_version'=>'access-v29-simple-direct-candidate-v1','source_sha256'=>$sha,
            'pairs'=>[['source_key'=>'data:1','row'=>$row,'evidence'=>['source_key'=>'data:1','quantity'=>'2','unit'=>'st','rule_type'=>'normal','vat_percent'=>'21',
                'entered_component_totals'=>$components,'direct_total'=>'46','option_total'=>'0','labor_hours'=>'1','labor_norm'=>'0.5','labor_hourly_rate'=>'40','labor_driver'=>'norm']]],
            'source_totals'=>['component_totals'=>$components,'direct_total'=>'46','options_total'=>'0','labor_hours'=>'1','option_labor_hours'=>'0'],
            'source_row_count'=>1,'unprojected_data_ordinals'=>[],'rate_scope'=>'file_level_candidate_only','source_identity_verified'=>false,'source_rule_semantics_verified'=>false,
            'commercial_reconciled'=>false,'canonical_import_performed'=>false,'import_approved'=>false,'source_commercial_evidence'=>[
                'contract'=>'office-calc-access-commercial-evidence-v1','source_sha256'=>$sha,'tail_rows'=>$tail,'direct_source_decimal'=>'46','sale_ex_vat_display'=>'50.60',
                'vat_display'=>'10.63','sale_incl_vat_display'=>'61.23','source_commercial_trace_reconciled'=>true,'native_commercial_binding_verified'=>false,
                'source_identity_verified'=>false,'canonical_import_performed'=>false,'import_approved'=>false]];
        if($structure!==null){$candidate=$structure['native_candidate'];$sha=$structure['source_sha256'];$msha=$structure['source_manifest_sha256'];}
        $review=['contract'=>'office-calc-confirmed-external-review-v1','draft_id'=>1,'native_calculation_id'=>1,'reviewed_by'=>1,'source_retained'=>true,
            'identity_confirmed'=>true,'mapping_complete'=>true,'source_manifest_sha256'=>$msha,
            'revision'=>['calculation_id'=>1,'source_sha256'=>$sha,'modified_at_utc'=>'2026-01-01T00:00:00Z','modified_origin'=>'embedded_modified'],'candidate'=>$candidate];
        if($structure!==null){unset($review['candidate']);$review['contract']='office-calc-confirmed-external-structure-archive-v1';$review['mapping_complete']=false;
            $review['archive_only']=true;$review['structure_archive_confirmed']=true;$review['structure_evidence']=$structure;}
        $raw=json_encode($review,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$reviewSha=hash('sha256',$raw);
        $store=new OfficeCalcExternalHistoryStore($db);$audit=new OfficeCalcDraftCollaboration($db);
        $rights=static fn(PDO $db,int $actor,int $deal):bool=>in_array($actor,[1,2],true)&&$deal===1;
        $token=static fn():string=>$audit->token($audit->state(1));$load=static fn()=>$raw;
        $saved=$store->append(1,1,$token(),$reviewSha,$rights,$load);
        $version=$saved['version_id'];$versionNo=$saved['version_no'];$sale=$candidate['source_commercial_evidence']['sale_ex_vat_display'];
        $confirm=static fn(?string $price=null,int $actor=1,?string $rev=null,?callable $loader=null)=>$store->confirmForQuotation(1,$actor,$version,$rev??$token(),$reviewSha,$price??$sale,$rights,$loader??$load);
        $reject(fn()=>OfficeCalculationQuotationDraft::create($db,1,1,$versionNo,1),'unconfirmed_revision_not_quotable');
        $reject(fn()=>$confirm(bcadd($sale,'0.01',2)),'wrong_price_rejected');
        $reject(fn()=>$confirm(null,2),'non_admin_rejected');
        $reject(fn()=>$confirm(null,1,str_repeat('0',64)),'stale_revision_rejected');
        $reject(fn()=>$confirm(null,1,null,static fn()=>$raw.' '),'changed_review_rejected');
        putenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED=disabled');$reject(fn()=>$confirm(),'disabled_gate_rejected');putenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED=enabled');
        $ok($audit->state(1)['version']['status']==='draft'&&(int)$db->query('SELECT COUNT(*) FROM office_calc_crm_draft_changes')->fetchColumn()===1,'failed_confirmation_no_writes');
        $result=$confirm();$ok($result['active_version_changed']&&!$result['customer_accepted']&&!$result['approved_for_execution'],'confirmed_financial_basis_not_customer_acceptance');
        $ok((int)$audit->state(1)['version']['id']===$version&&$audit->state(1)['version']['status']==='external_confirmed','native_revision_active_read_only');
        $commercial=new \Brebo\Office\Calculation\OfficeCalcCommercialRepository($db);
        $reject(fn()=>$commercial->saveDefaults(1,1,['ak'=>'5','risk'=>'1','profit'=>'2'],$rights,$token()),'native_commercial_edit_rejected');
        require_once __DIR__.'/../src/Calculation/OfficeCalcCrmDraftLineRepository.php';
        $nativeLines=new \Brebo\Office\Calculation\OfficeCalcCrmDraftLineRepository($db);
        $reject(fn()=>$nativeLines->save(1,1,'change','material','FICTIEF wijziging',1,100,null,$rights,$token()),'native_line_edit_rejected');
        $quote=OfficeCalculationQuotationDraft::create($db,1,1,$versionNo,1);
        $snapshot=json_decode($db->query('SELECT snapshot_json FROM office_quotation_versions')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
        $ok($snapshot['commercial_breakdown']['method']==='external_confirmed_source'&&$snapshot['commercial_sale_price_ex_vat']===bcadd($sale,'0',2)
            &&$snapshot['amount_ex_vat_cents']===(int)bcmul($sale,'100',0),'exact_original_price_in_existing_quote');
        $ok(OfficeCalculationQuotationDraft::create($db,1,1,$versionNo,1)===$quote&&(int)$db->query('SELECT COUNT(*) FROM office_quotation_versions')->fetchColumn()===1,'idempotent_quote');
        $reject(fn()=>OfficeCalculationQuotationDraft::setSalePrice($db,1,$quote,1,1,bcadd($sale,'0.01',2)),'quote_cannot_override_source_price');
        $reject(fn()=>OfficeCalculationQuotationDraft::approve($db,1,$quote,1,1),'four_eyes_preserved');
        $original=$db->query('SELECT id,description FROM calculation_lines ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $q=$db->prepare('UPDATE calculation_lines SET description=? WHERE id=?');$q->execute(['FICTIEF gewijzigd',$original['id']]);
        $reject(fn()=>OfficeCalculationQuotationDraft::approve($db,1,$quote,1,2),'changed_native_line_rejected');
        $reject(fn()=>OfficeCalculationQuotationDraft::create($db,1,1,$versionNo,1),'changed_native_line_cannot_refresh_quote');
        $q->execute([$original['description'],$original['id']]);
        OfficeCalculationQuotationDraft::approve($db,1,$quote,1,2);
        $ok($db->query('SELECT status FROM office_quotations')->fetchColumn()==='approved','existing_separate_approval');
        $render=new ReflectionMethod(OfficeIssuedQuotationPdf::class,'render');
        $pdf=$render->invoke(null,['snapshot'=>$snapshot,'deal_id'=>1,'calculation_version'=>$versionNo,'quotation_version'=>1,'document_number'=>'O-CI-0001']);
        $ok(str_starts_with($pdf,'%PDF')&&!str_contains($pdf,'external_confirmed_source')&&!str_contains($pdf,$sha),'customer_pdf_no_internal_source_binding');
        $ok($result['work_budget_line_count']===count(json_decode($db->query('SELECT cost_json FROM office_quotation_budget_bindings')->fetchColumn(),true,512,JSON_THROW_ON_ERROR)['lines']),'existing_quote_budget_line_count_matches_projection');
        // Verify the exact existing issued-cost reader accepts the explicit
        // project scope; no invented building assignment is allowed.
        $db->exec("CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,calculation_version INTEGER,series_id INTEGER)");
        $db->prepare('INSERT INTO office_order_quotation_numbers VALUES(?,1,?,1)')->execute([$quote,$versionNo]);
        require_once __DIR__.'/../src/Quotation/OfficeIssuedQuotationCosts.php';
        $db->beginTransaction();
        $acceptedLines=\Brebo\Office\Quotation\OfficeIssuedQuotationCosts::read($db,1,$quote,1);
        $db->rollBack();
        $scopeOk=count($acceptedLines)===$result['work_budget_line_count'];
        foreach($acceptedLines as $line)$scopeOk=$scopeOk&&array_key_exists('building_id',$line)&&$line['building_id']===null;
        $ok($scopeOk,'existing_issued_cost_reader_project_scope_no_guessed_building');
        // A completely new Deal now uses the same canonical identities and
        // retained upload; no editor/launch flag or existing native draft.
        require_once __DIR__.'/../src/Documents/OfficeArchiveUpload.php';
        $db->exec("INSERT INTO office_crm_opportunities VALUES(2,1,'proposal','open',1,NULL,'FICTIEF upload','EUR')");
        if($realUpload!==null) {
            // Deliberately private local acceptance harness only, never CI input.
            $uploads=new \Brebo\Office\Documents\OfficeArchiveUpload($realUpload['root'],static fn()=>200*1024**3);
            $job=$realUpload['job'];$status=$uploads->status('1',$job);$previewSha=$status['inventory']['review_sha256'];
            $right2=static fn(PDO $db,int $actor,int $deal):bool=>$actor===1&&$deal===2;
            $activated=$store->importConfirmedUpload(2,1,1,$job,$previewSha,'',$sale,$right2,$uploads);
            $ok($activated['status']==='external_confirmed'&&$activated['work_budget_line_count']===$result['work_budget_line_count'],
                'actual_private_upload_creates_native_financial_revision_fixture_only');
            $quote2=OfficeCalculationQuotationDraft::create($db,2,$activated['draft_id'],$activated['version_no'],1);
            $ok($quote2>0,'actual_private_upload_creates_existing_quote_fixture_only');
            $ok(count(glob($realUpload['root'].'/'.$job.'/calc-review/confirmation-*.json'))===1,'actual_private_upload_confirmation_retained');
            return;
        }
        $root=sys_get_temp_dir().'/office-calc-confirm-'.bin2hex(random_bytes(10));
        mkdir($root,0700);
        $cleanup=function(string $path)use(&$cleanup):void{if(is_dir($path)){foreach(new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $entry)$cleanup($entry->getPathname());rmdir($path);}else unlink($path);};
        try {
            $uploads=new \Brebo\Office\Documents\OfficeArchiveUpload($root,static fn()=>200*1024**3);
            $bytes="\x00\x01\x00\x00Standard Jet DB".str_repeat('x',100);
            $sourceSha=hash('sha256',$bytes);
            $fixture=$uploads->beginCalcPreview('1','FICTIEF.calc',strlen($bytes),2,1);
            $job=$fixture['id'];$uploads->chunk('1',$job,0,$bytes,$sourceSha);
            $write=static function(string $p,string $bytes):void{file_put_contents($p,$bytes);chmod($p,0600);};
            $write($root.'/.inventory-worker.lock','');
            $dir=$root.'/'.$job.'/calc-review';mkdir($dir,0700);mkdir($dir.'/package',0700);
            $write($dir.'/package/source.calc',$bytes);$schema='fixture schema';$csv="gewijzigd,aangemaakt\n2026-01-02T13:00:00,2026-01-01\n";
            $write($dir.'/package/schema-review.txt',$schema);$write($dir.'/package/table-0001.raw-csv',$csv);
            $manifest=json_encode(['contract'=>'office-calc-access-review-v1','source'=>['file'=>'source.calc','sha256'=>$sourceSha],
                'schema'=>['file'=>'schema-review.txt','sha256'=>hash('sha256',$schema),'bytes'=>strlen($schema)],
                'tables'=>[['table'=>'calculaties','file'=>'table-0001.raw-csv','sha256'=>hash('sha256',$csv),'bytes'=>strlen($csv)]]],JSON_THROW_ON_ERROR);
            $write($dir.'/package/manifest.json',$manifest);$manifestSha=hash('sha256',$manifest);
            // Deliberately synthetic reader package; production worker behavior
            // is separately tested by the actual private original-source probe.
            if($structure===null) {
                $candidate['source_row_count']=6;$candidate['unprojected_data_ordinals']=[1,2,4,5,6];
                $candidate['pairs'][0]['source_key']='data:3';$candidate['pairs'][0]['evidence']['source_key']='data:3';
                $base=['groep'=>'G','paragraaf'=>'P','aantal'=>'0','prijs'=>'0','kosteneh'=>'0','norm'=>'0','minuten'=>'0'];
                $structure=['contract'=>'office-calc-access-structure-evidence-v1','records'=>[
                    ['ordinal'=>1,'parent_ordinal'=>null,'kind'=>'group_candidate'],['ordinal'=>2,'parent_ordinal'=>1,'kind'=>'paragraph_candidate'],
                    ['ordinal'=>3,'parent_ordinal'=>2,'kind'=>'priced_leaf'],['ordinal'=>4,'parent_ordinal'=>1,'kind'=>'closure_candidate'],['ordinal'=>5,'parent_ordinal'=>2,'kind'=>'nonfinancial_leaf_candidate'],['ordinal'=>6,'parent_ordinal'=>2,'kind'=>'nonfinancial_leaf_candidate']],
                    'source_records'=>[array_merge($base,['rectype'=>'8','omschrijving'=>'FICTIEF groep','stuurcode'=>'__OFFICE_NULL_REVIEW__','memotekst'=>'__OFFICE_NULL_REVIEW__']),array_merge($base,['rectype'=>'4','omschrijving'=>'FICTIEF paragraaf']),
                        array_merge($base,['rectype'=>'0','volgnr'=>'1','tabs'=>'0','aantal'=>'2','prijs'=>'3','kosteneh'=>'23','norm'=>'0.5','minuten'=>'30','omschrijving'=>$candidate['pairs'][0]['row']['description'],'eenheid'=>'st']),
                        array_merge($base,['rectype'=>'16']),
                        array_merge($base,['rectype'=>'0','volgnr'=>'0','tabs'=>'0','omschrijving'=>'FICTIEF tekst A','eenheid'=>'bron-eenheid','stuurcode'=>'/','memotekst'=>'FICTIEF memo']),
                        array_merge($base,['rectype'=>'0','volgnr'=>'2','tabs'=>'0','omschrijving'=>str_repeat('é',1001),'stuurcode'=>chr(92)])],
                    'structure_semantics_verified'=>false,'canonical_import_performed'=>false,'import_approved'=>false];
            }
            $candidate['source_sha256']=$sourceSha;$candidate['source_commercial_evidence']['source_sha256']=$sourceSha;
            $candidate['source_totals']['direct_total']=bcadd($candidate['source_totals']['direct_total'],'0',8);
            $candidate['source_totals']['labor_hours']=bcadd($candidate['source_totals']['labor_hours'],'0',4);
            $structure['source_sha256']=$sourceSha;$structure['source_manifest_sha256']=$manifestSha;$structure['native_candidate']=$candidate;
            $payload=json_encode($structure,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$previewSha=hash('sha256',$payload);
            $write($dir.'/evidence.json',$payload);$tail=$candidate['source_commercial_evidence'];$totals=$candidate['source_totals'];
            $summary=['contract'=>'office-archive-upload-inventory-v1','kind'=>'calc_preview','state'=>'calc_preview_ready','job_id'=>$job,'owner'=>'1',
                'deal_id'=>2,'deal_revision'=>1,'bytes'=>strlen($bytes),'chunk_commitment'=>hash('sha256',$sourceSha),'updated_at'=>time(),
                'canonical_records_created'=>false,'knowledge_approved'=>false,'source_sha256'=>$sourceSha,'source_manifest_sha256'=>$manifestSha,'review_sha256'=>$previewSha,
                'record_count'=>count($structure['records']),'line_count'=>count($candidate['pairs']),'work_budget_line_count'=>$result['work_budget_line_count'],
                'source_retained'=>true,'direct_total'=>bcadd($totals['direct_total'],'0',8),'labor_hours'=>bcadd($totals['labor_hours'],'0',4),
                'sale_ex_vat'=>bcadd($tail['sale_ex_vat_display'],'0',2),'vat_amount'=>bcadd($tail['vat_display'],'0',2),'sale_incl_vat'=>bcadd($tail['sale_incl_vat_display'],'0',2),
                'budget_persisted'=>false,'structure_semantics_verified'=>false,'commercial_reconciled'=>false,'import_approved'=>false];
            $write($root.'/'.$job.'/inventory-status.json',json_encode($summary,JSON_THROW_ON_ERROR));
            $right2=static fn(PDO $db,int $actor,int $deal):bool=>$actor===1&&$deal===2;
            $import=static fn(string $price,string $date='',int $rev=1,int $actor=1)=>$store->importConfirmedUpload(2,$rev,$actor,$job,$previewSha,$date,$price,$right2,$uploads);
            $reject(fn()=>$import(bcadd($sale,'0.01',2)),'upload_price_rejected');
            $reject(fn()=>$import($sale,'invalid'),'upload_invalid_date_rollback');
            $reject(fn()=>$import($sale,'2026-01-01T00:00:00Z',2),'upload_changed_deal_rejected');
            $reject(fn()=>$import($sale,'2026-01-01T00:00:00Z',1,2),'upload_wrong_actor_rejected');
            $ok((int)$db->query('SELECT COUNT(*) FROM office_calc_crm_drafts WHERE opportunity_id=2')->fetchColumn()===0,'new_deal_rejected_imports_no_identity_writes');
            $activated=$import($sale);
            $ok($activated['status']==='external_confirmed'&&$activated['work_budget_line_count']===$result['work_budget_line_count']&&!(bool)$activated['customer_accepted'],'upload_creates_native_financial_revision_without_editor');
            $ok(count(glob($dir.'/confirmation-*.json'))===1,'exact_confirmation_private_retention');
            $view=OfficeCalcExternalHistoryStore::confirmedWorkbench($db,$activated['draft_id'],1,$right2,$uploads);
            $ok($view!==null&&count($view['source_history'])===1
                &&$view['source_history'][0]['status']==='external_confirmed','confirmed_source_history_visible');
            $ok($view!==null&&count($view['lines'])===count($candidate['pairs'])
                &&$view['revision']['modified_origin']==='embedded_modified'
                &&$view['revision']['modified_at_utc']==='2026-01-02T12:00:00.000000Z'
                &&bccomp($view['hours'],$candidate['source_totals']['labor_hours'],4)===0,'automatic_embedded_revision_and_read_only_workbench');
            $ok($view['tail']===$candidate['source_commercial_evidence']['tail_rows']
                &&!array_key_exists('commercial_json',$view['revision']),'workbench_exact_confirmed_tail_rows');
            $ok($view['structure']!==null&&count($view['structure'])===count($structure['records'])-count(array_filter($structure['records'],static fn($r)=>$r['kind']==='closure_candidate'))
                &&count(array_filter($view['structure'],static fn($r)=>$r['financial']!==null))===count($candidate['pairs']),'workbench_complete_source_structure_no_double_count');
            $ok($view['structure'][0]['kind']==='group_candidate'&&$view['structure'][1]['kind']==='paragraph_candidate','workbench_chapter_paragraph_order');
            $rootHours='0.0000';
            foreach($view['structure'] as $node){
                if($node['kind']==='group_candidate')$rootHours=bcadd($rootHours,$node['hours'],4);
            }
            $ok(bccomp($rootHours,$view['hours'],4)===0,'workbench_chapter_hours_reconcile');
            if(count($structure['records'])===6){
                $ok($view['structure'][2]['source_code']==='/'&&$view['structure'][2]['memo']==='FICTIEF memo'
                    &&$view['structure'][3]['kind']==='priced_leaf'&&$view['structure'][4]['source_code']===chr(92),'workbench_text_codes_memos_position');
            }
            $file=glob($dir.'/confirmation-*.json')[0];$original=file_get_contents($file);
            chmod($file,0600);file_put_contents($file,$original.' ');chmod($file,0400);
            $damaged=OfficeCalcExternalHistoryStore::confirmedWorkbench($db,$activated['draft_id'],1,$right2,$uploads);
            $ok($damaged['structure']===null&&$damaged['summary']===$view['summary'],'workbench_tampered_structure_not_displayed');
            chmod($file,0600);file_put_contents($file,$original);chmod($file,0400);
            $reject(fn()=>OfficeCalcExternalHistoryStore::confirmedWorkbench($db,$activated['draft_id'],2,$right2),'workbench_unauthorized');
            $q2=OfficeCalculationQuotationDraft::create($db,2,$activated['draft_id'],$activated['version_no'],1);
            $ok($q2>0&&(int)$db->query('SELECT COUNT(*) FROM office_calc_crm_drafts WHERE opportunity_id=2')->fetchColumn()===1,'new_deal_existing_quote_path');

            require_once __DIR__.'/../src/Calculation/OfficeCalcExternalRevisionPromoter.php';
            require_once __DIR__.'/../src/Calculation/OfficeCalcCrmDraftLineRepository.php';
            $audit2=new OfficeCalcDraftCollaboration($db);
            $token2=static fn():string=>$audit2->token($audit2->state($activated['draft_id']));
            $promoter=new \Brebo\Office\Calculation\OfficeCalcExternalRevisionPromoter($db);
            $sourcePackage=$dir.'/package/source.calc';$sourceBytes=file_get_contents($sourcePackage);
            file_put_contents($sourcePackage,$sourceBytes.'tampered');
            $beforePromotionVersions=(int)$db->query('SELECT COUNT(*) FROM calculation_versions')->fetchColumn();
            $reject(fn()=>$promoter->promote($activated['draft_id'],1,$activated['version_id'],$token2(),$right2,$uploads),
                'changed_original_calc_package_blocks_native_promotion');
            $ok((int)$db->query('SELECT COUNT(*) FROM calculation_versions')->fetchColumn()===$beforePromotionVersions
                &&$audit2->state($activated['draft_id'])['version']['status']==='external_confirmed',
                'tampered_source_promotion_rolls_back_without_active_version_change');
            file_put_contents($sourcePackage,$sourceBytes);
            // The source review has no fractional seconds; the registry has
            // exactly six. Equivalent UTC precision must not block promotion,
            // but even a one-microsecond drift in the binding must be rejected.
            $storedDate=$view['revision']['modified_at_utc'];
            $dateUpdate=$db->prepare('UPDATE office_calc_external_version_sources SET modified_at_utc=? WHERE version_id=?');
            $dateUpdate->execute(['2026-01-02T12:00:00.000001Z',$activated['version_id']]);
            $reject(fn()=>$promoter->promote($activated['draft_id'],1,$activated['version_id'],$token2(),$right2,$uploads),
                'changed_source_timestamp_blocks_native_promotion');
            $ok((int)$db->query('SELECT COUNT(*) FROM calculation_versions')->fetchColumn()===$beforePromotionVersions
                &&$audit2->state($activated['draft_id'])['version']['status']==='external_confirmed',
                'changed_source_timestamp_rolls_back_without_active_version_change');
            $dateUpdate->execute([$storedDate,$activated['version_id']]);
            $promoted=$promoter->promote($activated['draft_id'],1,$activated['version_id'],$token2(),$right2,$uploads);
            $state2=$audit2->state($activated['draft_id']);
            $ok($promoted['status']==='native_revision_created'&&$promoted['version_no']>$activated['version_no']
                &&$state2['version']['status']==='draft'&&(int)$state2['version']['id']===$promoted['version_id'],
                'selected_external_source_promoted_to_editable_native_revision');
            $q=$db->prepare('SELECT status,direct_cost,sales_price FROM calculation_versions WHERE id=?');
            $q->execute([$promoted['version_id']]);$nativeVersion=$q->fetch(PDO::FETCH_ASSOC);
            $ok($nativeVersion['status']==='draft'&&bccomp($nativeVersion['direct_cost'],'46',8)===0
                &&$nativeVersion['sales_price']===null,'native_revision_keeps_costs_but_not_source_sale_price');
            $q=$db->prepare('SELECT COUNT(*) FROM calculation_lines WHERE version_id=?');$q->execute([$promoted['version_id']]);
            $ok((int)$q->fetchColumn()===5&&$promoted['note_count']===2&&$promoted['note_fragment_count']===4,'native_revision_contains_priced_row_and_two_editable_source_notes');
            $q=$db->prepare('SELECT COUNT(*) FROM office_calc_version_headings WHERE version_id=?');$q->execute([$promoted['version_id']]);
            $ok((int)$q->fetchColumn()===2,'native_revision_contains_chapter_and_paragraph');
            $q=$db->prepare('SELECT title FROM office_calc_version_headings WHERE version_id=? ORDER BY sort_order');$q->execute([$promoted['version_id']]);
            $titles=$q->fetchAll(PDO::FETCH_COLUMN);
            $ok(count($titles)===2&&!str_contains(implode(' ',$titles),'__OFFICE_NULL_REVIEW__')
                &&str_contains($titles[0],'FICTIEF groep'),'native_heading_omits_raw_null_marker');
            $q=$db->prepare('SELECT COUNT(*) FROM office_calc_heading_line_links WHERE calculation_line_id IN (SELECT id FROM calculation_lines WHERE version_id=?)');
            $q->execute([$promoted['version_id']]);$ok((int)$q->fetchColumn()===5,'native_revision_links_all_rows_to_paragraph');
            $nativeRepo=new \Brebo\Office\Calculation\OfficeCalcCrmDraftLineRepository($db);
            $nativeList=$nativeRepo->list($activated['draft_id'],1,$right2);
            $notes=array_values(array_filter($nativeList,static fn(array $line):bool=>$line['rule_type']==='note'));
            $ok(count($nativeList)===5&&count($notes)===4
                &&($notes[0]['external_source']['memo']??null)==='FICTIEF memo'
                &&($notes[0]['external_source']['source_code']??null)==='/'
                &&($notes[0]['external_source']['source_unit']??null)==='bron-eenheid'
                &&($notes[0]['external_source']['source_quantity']??null)==='0',
                'native_revision_preserves_note_text_memo_and_source_code');
            $pieces=array_values(array_filter($notes,static fn(array $line):bool=>($line['external_source']['source_ordinal']??null)===6));
            $ok(count($pieces)===3
                &&implode('',array_column($pieces,'description'))===str_repeat('é',1001)
                &&array_column(array_column($pieces,'external_source'),'source_fragment_index')===[1,2,3]
                &&array_column(array_column($pieces,'external_source'),'source_fragment_count')===[3,3,3]
                &&count(array_unique(array_column($pieces,'line_id')))===3
                &&count(array_filter($pieces,static fn(array $line):bool=>!$line['included']&&$line['direct_total']==='0.00000000'))===3,
                'long_unicode_source_note_preserved_as_ordered_nonfinancial_fragments');
            // The normal native edit path may replace price provenance; it
            // must keep the original .calc binding and nonfinancial rule type.
            $oldMaterials=getenv('OFFICE_CALC_DRAFT_MATERIALS_ENABLED');
            putenv('OFFICE_CALC_DRAFT_MATERIALS_ENABLED=enabled');
            try {
                $nativeRepo->save($activated['draft_id'],1,$pieces[1]['line_id'],'material','FICTIEF bewerkte notitie',1,0,null,
                    $right2,$token2(),exactQuantity:'1.0000',exactUnitCost:'0.0000',unit:'tekst');
            } finally {putenv($oldMaterials===false?'OFFICE_CALC_DRAFT_MATERIALS_ENABLED':'OFFICE_CALC_DRAFT_MATERIALS_ENABLED='.$oldMaterials);}
            $updated=array_values(array_filter($nativeRepo->list($activated['draft_id'],1,$right2),
                static fn(array $line):bool=>$line['line_id']===$pieces[1]['line_id']))[0];
            $ok($updated['description']==='FICTIEF bewerkte notitie'&&$updated['rule_type']==='note'
                &&$updated['external_source']===$pieces[1]['external_source']
                &&$updated['direct_total']==='0.00000000'
                &&bccomp((string)$db->query('SELECT direct_cost FROM calculation_versions WHERE id='.(int)$promoted['version_id'])->fetchColumn(),'46',8)===0,
                'native_note_is_editable_without_losing_source_or_changing_cost');
            // Component-only corrections must also be editable after native promotion.
            $priceLine=array_values(array_filter($nativeList,static fn(array $line):bool=>$line['rule_type']==='normal'))[0];
            $flags3=['OFFICE_CALC_COMPONENT_ADJUSTMENTS_ENABLED','OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_MATERIALS_ENABLED'];
            $prior3=[];foreach($flags3 as $flag){$prior3[$flag]=getenv($flag);putenv($flag.'=enabled');}
            try {
                foreach(['calc_net_quantity','calc_material_loss_percent','calc_extra_labor_hours','calc_quantity_source','calc_quantity_source_ref'] as $col)
                    $db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$col.' TEXT');
                $base=['labor'=>'20.0000','material'=>'3.0000','equipment'=>'0.0000','subcontract'=>'0.0000','other'=>'0.0000'];
                $labor=['driver'=>'norm','input'=>'0.5000','hourly_rate'=>'40.0000','rate_code'=>''];
                $correction=\Brebo\Office\Calculation\OfficeCalcComponentAdjustments::apply('2.0000',$base,$labor,'10.00','0.5000');
                $kind=$priceLine['cost_type'];$corrected=$correction['components'][$kind];
                $nativeRepo->save($activated['draft_id'],1,$priceLine['line_id'],$kind,$priceLine['description'],2,(int)bcmul($corrected,'100',0),null,
                    $right2,$token2(),exactQuantity:'2.0000',exactUnitCost:$corrected,unit:'st',labor:$correction['labor'],
                    costComponents:$correction['components'],componentAdjustment:$correction['metadata']);
                $adjusted=array_values(array_filter($nativeRepo->list($activated['draft_id'],1,$right2),static fn(array $line):bool=>$line['line_id']===$priceLine['line_id']))[0];
                $ok($adjusted['external_source']===$priceLine['external_source']&&$adjusted['component_adjustment']===$correction['metadata']
                    &&bccomp($adjusted['direct_total'],'66.60',8)===0,'native_promoted_components_can_be_corrected_without_losing_source');
                $nativeRepo->save($activated['draft_id'],1,$priceLine['line_id'],$kind,$priceLine['description'],2,(int)bcmul($base[$kind],'100',0),null,
                    $right2,$token2(),exactQuantity:'2.0000',exactUnitCost:$base[$kind],unit:'st',labor:$labor,
                    costComponents:$base,componentAdjustment:[]);
                $reset=array_values(array_filter($nativeRepo->list($activated['draft_id'],1,$right2),static fn(array $line):bool=>$line['line_id']===$priceLine['line_id']))[0];
                $ok($reset['external_source']===$priceLine['external_source']&&$reset['component_adjustment']===null
                    &&bccomp($reset['direct_total'],'46',8)===0,'native_promoted_component_correction_can_be_removed_without_losing_source');
            } finally {foreach($prior3 as $flag=>$old)putenv($old===false?$flag:$flag.'='.$old);}
            $q=$db->prepare('SELECT calculation_version FROM office_quotation_budget_bindings WHERE quotation_id=?');
            $q->execute([$q2]);$ok((int)$q->fetchColumn()===$activated['version_no'],'existing_quote_remains_bound_to_original_source_revision');
            $reject(fn()=>$promoter->promote($activated['draft_id'],1,$activated['version_id'],$token2(),$right2,$uploads),
                'same_source_revision_cannot_be_promoted_twice');
            $repeat=$import($sale);
            $ok($repeat['status']==='already_registered'&&$repeat['draft_id']===$activated['draft_id'],
                'repeat_upload_after_quote_is_idempotent');
            $ok((int)$db->query('SELECT COUNT(*) FROM office_calc_crm_drafts WHERE opportunity_id=2')->fetchColumn()===1,
                'repeat_upload_no_duplicate_identity');
        } finally {$cleanup($root);}
    } finally {foreach($prior as $key=>$value)putenv($value===false?$key:$key.'='.$value);}
}

exerciseExternalConfirmation();
