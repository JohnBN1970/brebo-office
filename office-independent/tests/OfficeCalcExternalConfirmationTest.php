<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Calculation/OfficeCalcExternalHistoryStore.php';
require_once __DIR__.'/../src/Quotation/OfficeCalculationQuotationDraft.php';
require_once __DIR__.'/../src/Quotation/OfficeIssuedQuotationPdf.php';
use Brebo\Office\Calculation\{OfficeCalcExternalHistoryStore,OfficeCalcDraftCollaboration};
use Brebo\Office\Quotation\{OfficeCalculationQuotationDraft,OfficeIssuedQuotationPdf};

// Standalone disposable fixture; private evidence is synthetic unless injected
// by a deliberately private local runtime probe. No actual database is used.
function exerciseExternalConfirmation(?array $structure=null):void
{
    $flags=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED'=>'enabled',
        'OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED'=>'enabled','OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED'=>'enabled','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED'=>'enabled','OFFICE_CALC_LABOR_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED'=>'disabled','OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED'=>'disabled'];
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
CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,status TEXT);
INSERT INTO calculations VALUES(1,NULL,1,'draft');
CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT,sales_price TEXT);
INSERT INTO calculation_versions VALUES(1,1,1,'draft','0.00000000','0.00');
CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT,material_unit_cost TEXT,equipment_unit_cost TEXT,subcontracting_unit_cost TEXT,other_unit_cost TEXT,calc_labor_norm TEXT,calc_labor_hours TEXT,calc_labor_hourly_rate TEXT,calc_labor_driver TEXT,source_details TEXT);
CREATE TABLE office_calc_external_version_sources(version_id INTEGER PRIMARY KEY,calculation_id INTEGER,source_sha256 TEXT,source_manifest_sha256 TEXT,modified_at_utc TEXT,modified_origin TEXT,mapping_version TEXT,review_sha256 TEXT,commercial_json TEXT,commercial_sha256 TEXT,reviewed_by INTEGER,confirmed_by INTEGER,confirmed_at TEXT,confirmed_rows_sha256 TEXT,created_at TEXT,UNIQUE(calculation_id,source_sha256));
CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT);
CREATE TABLE office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id INTEGER,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT);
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
    } finally {foreach($prior as $key=>$value)putenv($value===false?$key:$key.'='.$value);}
}

exerciseExternalConfirmation();
