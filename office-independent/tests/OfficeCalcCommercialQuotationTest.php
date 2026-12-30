<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Quotation/OfficeCalculationQuotationDraft.php';
require_once __DIR__.'/../src/Quotation/OfficeIssuedQuotationPdf.php';
use Brebo\Office\Calculation\{OfficeCalcCommercialRepository,OfficeCalcDraftCollaboration};
use Brebo\Office\Quotation\{OfficeCalculationQuotationDraft,OfficeIssuedQuotationPdf};

$dsn = getenv('OFFICE_CALC_COMMERCIAL_TEST_DSN') ?: 'sqlite::memory:';
$db = new PDO($dsn, getenv('OFFICE_CALC_COMMERCIAL_TEST_USER') ?: null, getenv('OFFICE_CALC_COMMERCIAL_TEST_PASSWORD') ?: null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
$expect=static function(bool $value,string $message):void { if (!$value) throw new RuntimeException($message); };
$reject=static function(callable $action,string $message):void { try {$action();} catch (DomainException) {return;} throw new RuntimeException($message); };
if ($mysql) {
    $expect($db->query('SELECT DATABASE()')->fetchColumn()==='commercial_chain_ci','Only the disposable commercial_chain_ci database is supported');
    $expect((int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()===0,'Disposable database must be empty');
}
$auto = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$id = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
$decimal = $mysql ? 'DECIMAL(22,8)' : 'TEXT';
$cost = $mysql ? 'DECIMAL(18,4)' : 'TEXT';
$tables = [
    "office_operator_accounts(id $id PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)",
    "office_crm_opportunities(id $id PRIMARY KEY,revision INTEGER,stage VARCHAR(32),status VARCHAR(32),relation_id $id,contact_id $id,title VARCHAR(255),currency VARCHAR(3))",
    "office_calc_crm_drafts(id $id PRIMARY KEY,opportunity_id $id,crm_revision INTEGER,project_id $id,created_by $id,calculation_id $id)",
    "office_calc_crm_draft_collaborators(draft_id $id,operator_id $id)",
    "office_calc_crm_draft_changes(id $auto,draft_id $id,actor_id $id,event_kind VARCHAR(32),reason TEXT,before_json TEXT,after_json TEXT,content_hash VARCHAR(64),created_at DATETIME)",
    "calculations(id $id PRIMARY KEY,office_project_id $id,office_calculation_id $id,status VARCHAR(24))",
    "calculation_versions(id $id PRIMARY KEY,calculation_id $id,version_no INTEGER,status VARCHAR(24),direct_cost $decimal)",
    "calculation_lines(id $id PRIMARY KEY,version_id $id,sort_order INTEGER,line_type VARCHAR(24),code VARCHAR(191),description VARCHAR(255),quantity $cost,labour_unit_cost $cost DEFAULT 0,material_unit_cost $cost DEFAULT 0,equipment_unit_cost $cost DEFAULT 0,subcontracting_unit_cost $cost DEFAULT 0,other_unit_cost $cost DEFAULT 0,source_details TEXT)",
    "office_quotations(id $auto,relation_id $id,opportunity_id $id,contact_id $id,calculation_id $id,calculation_version INTEGER,quotation_type VARCHAR(32),title VARCHAR(255),status VARCHAR(24),currency VARCHAR(3),version INTEGER,created_by $id,amount_ex_vat_cents BIGINT DEFAULT 0,updated_at DATETIME,approved_by $id,approved_at DATETIME)",
    "office_quotation_versions(quotation_id $id,version INTEGER,snapshot_json TEXT,snapshot_sha256 VARCHAR(64),created_by $id,PRIMARY KEY(quotation_id,version))",
    "office_quotation_budget_bindings(quotation_id $id,quotation_version INTEGER,opportunity_id $id,draft_id $id,calculation_version INTEGER,cost_json TEXT,cost_sha256 VARCHAR(64),PRIMARY KEY(quotation_id,quotation_version))",
];
foreach ($tables as $table) $db->exec('CREATE TABLE '.$table.($mysql?' ENGINE=InnoDB':''));
if ($mysql) {
    $sql = preg_replace('/^--[^\n]*$/m', '', file_get_contents(__DIR__.'/../deployment/vps/sql/office-calc-commercial-20261209.sql'));
    foreach ([1,2] as $_) foreach (explode(';',$sql) as $statement) if(trim($statement)!=='') $db->exec($statement);
} else {
    foreach (['general_cost_pct','risk_pct','profit_pct','commercial_adjustment'] as $field) $db->exec('ALTER TABLE calculation_versions ADD COLUMN '.$field." TEXT NOT NULL DEFAULT '0'");
    $db->exec('ALTER TABLE calculation_versions ADD COLUMN sales_price TEXT');
    $db->exec('CREATE TABLE office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id TEXT,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT,updated_by INTEGER,updated_at TEXT,PRIMARY KEY(version_id,recipe_instance_id))');
}
$db->exec("INSERT INTO office_operator_accounts VALUES(7,1,1),(8,1,1),(9,1,1);
INSERT INTO office_crm_opportunities VALUES(11,1,'proposal','open',1,NULL,'Commerciële calculatie','EUR');
INSERT INTO office_calc_crm_drafts VALUES(12,11,1,NULL,7,456);
INSERT INTO office_calc_crm_draft_collaborators VALUES(12,8);
INSERT INTO calculations VALUES(55,NULL,456,'draft');
INSERT INTO calculation_versions(id,calculation_id,version_no,status,direct_cost,general_cost_pct,risk_pct,profit_pct,commercial_adjustment) VALUES(21,55,1,'draft',1000,8,3,5,-50)");
$db->prepare("INSERT INTO calculation_lines(id,version_id,sort_order,line_type,code,description,quantity,material_unit_cost,source_details) VALUES(61,21,1,'item','M:rcp-frame-material','Kozijnen','16','62.5000',?)")
    ->execute([json_encode(['_office_recipe_v1'=>['instance_id'=>'frame','name'=>'Kozijnen']],JSON_THROW_ON_ERROR)]);
foreach (['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$quote=OfficeCalculationQuotationDraft::create($db,11,12,1,7);
$expect($quote>0 && OfficeCalculationQuotationDraft::create($db,11,12,1,7)===$quote,'Idempotent commercial quotation creation');
$header=$db->query('SELECT version,amount_ex_vat_cents FROM office_quotations')->fetch(PDO::FETCH_ASSOC);
$expect((int)$header['version']===1 && (int)$header['amount_ex_vat_cents']===111802,'Calculated sale immediately in quotation header');
$row=$db->query('SELECT * FROM office_quotation_versions WHERE version=1')->fetch(PDO::FETCH_ASSOC);
$original=$row;
$snapshot=json_decode($row['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
$expect($snapshot['commercial_sale_price_ex_vat']==='1118.02' && $snapshot['amount_ex_vat_cents']===111802,'Cent-exact sales price copied from calculation');
$expect($snapshot['commercial_breakdown']['totals']['direct_cents']===100000 && $snapshot['commercial_breakdown']['totals']['commercial_adjustment_cents']===-5000,'Costs and commercial correction separately recorded');
$reject(fn()=>OfficeCalculationQuotationDraft::setSalePrice($db,11,$quote,1,7,'1200'),'Cannot create a second manual price truth');
$next=OfficeCalculationQuotationDraft::setSalePrice($db,11,$quote,1,7,'1118.02',"20% Bij opdracht\n80% Bij oplevering",['scope'=>'Vervanging van de bestaande kozijnen.','technical'=>'Bestaande aansluitingen controleren.'],true);
$expect($next===2,'Exact sale supports existing instalment version flow');
$generated=json_decode($db->query('SELECT snapshot_json FROM office_quotation_versions WHERE version=2')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$expect(str_contains($generated['customer_text']['introduction']??'',$generated['title']),'Local draft uses the exact quotation title');
$expect(($generated['customer_text']['scope']??null)==='Vervanging van de bestaande kozijnen.' && !isset($generated['customer_text']['warranty']) && !isset($generated['customer_text']['planning']),'Local draft preserves human text and invents no terms');
$expect($db->query('SELECT cost_sha256 FROM office_quotation_budget_bindings WHERE quotation_version=1')->fetchColumn()===$db->query('SELECT cost_sha256 FROM office_quotation_budget_bindings WHERE quotation_version=2')->fetchColumn(),'Customer prose cannot change cost binding');
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$quote,2,7),'Self approval remains forbidden');
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$quote,2,9),'Unassigned reviewer remains forbidden');
$repo=new OfficeCalcCommercialRepository($db);
$collab=new OfficeCalcDraftCollaboration($db);
$rights=static fn(PDO $db,int $actor,int $deal):bool=>$deal===11 && $collab->canEdit($actor,12);
$current=$repo->read(12,7,$rights);
$repo->saveRecipeOverrides(12,7,'frame',['risk'=>'6'],$rights,$current['token']);
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$quote,2,8),'Changed recipe override invalidates quotation approval');
$expect(OfficeCalculationQuotationDraft::create($db,11,12,1,7)===$quote,'Refresh keeps existing quotation identity');
$expect((int)$db->query('SELECT version FROM office_quotations')->fetchColumn()===3,'Refresh writes a new quotation revision');
$expect($db->query('SELECT * FROM office_quotation_versions WHERE version=1')->fetch(PDO::FETCH_ASSOC)===$original,'Original quotation snapshot remains byte-identical');
$latest=json_decode($db->query('SELECT snapshot_json FROM office_quotation_versions WHERE version=3')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$expect($latest['amount_ex_vat_cents']===115204 && count($latest['term_schedule'])===2,'Override propagated once with prior instalment schedule');
$expect(OfficeCalculationQuotationDraft::create($db,11,12,1,7)===$quote && (int)$db->query('SELECT version FROM office_quotations')->fetchColumn()===3,'Unchanged refresh creates no extra version');
$db->exec("UPDATE calculation_lines SET quantity='8.0000',material_unit_cost='125.0000' WHERE id=61");
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$quote,3,8),'Equal totals cannot hide changed source quantities or prices');
$db->exec("UPDATE calculation_lines SET quantity='16.0000',material_unit_cost='62.5000' WHERE id=61");
// SQLite text fixtures preserve entered scale; restore its original lexical quantity.
if (!$mysql) $db->exec("UPDATE calculation_lines SET quantity='16' WHERE id=61");
$previewPdf=OfficeIssuedQuotationPdf::previewDraft($db,11,$quote,3,8);
$expect(str_starts_with($previewPdf,'%PDF') && str_contains($previewPdf,'CONCEPT-DEAL-11')
    && str_contains($previewPdf,'1.152,04'),'Authorized current draft produces a non-persistent customer PDF preview');
$expect((string)$db->query('SELECT status FROM office_quotations')->fetchColumn()==='draft','PDF preview does not approve or issue the quotation');
OfficeCalculationQuotationDraft::approve($db,11,$quote,3,8);
$expect((string)$db->query('SELECT status FROM office_quotations')->fetchColumn()==='approved','Second authorized actor approves exact current calculation');
$render=new ReflectionMethod(OfficeIssuedQuotationPdf::class,'render');
$expect(($latest['customer_text']['scope']??null)==='Vervanging van de bestaande kozijnen.','Reviewed draft text survives calculation refresh for renewed approval');
$document=['snapshot'=>$latest,'deal_id'=>11,'calculation_version'=>1,'quotation_version'=>3,'document_number'=>'O-CI-0001'];
$pdf=$render->invoke(null,$document);
$expect(str_starts_with($pdf,'%PDF') && str_contains($pdf,'1.152,04'),'Issued PDF accepts protected commercial snapshot and exact sale');
$expect(!str_contains($pdf,'Risico') && !str_contains($pdf,'direct_cents'),'Customer PDF does not expose internal costs or margin');
foreach ([$previewPdf,$pdf] as $output) {
    $expect(str_contains($output,'241,93') && str_contains($output,'1.393,97')
        && str_contains($output,'Vervanging van de bestaande kozijnen.'),'Draft and issue include VAT, gross sale and reviewed scope');
}
$sample=['source'=>[],'amount_ex_vat_cents'=>50,'lines'=>[['vat_percent'=>'21'],['vat_percent'=>'21.00'],['rule_type'=>'option','vat_percent'=>'9']]];
$expect(OfficeIssuedQuotationPdf::nativeVat($sample)===['vat'=>11,'inclusive'=>61],'Half cents round up once, options excluded');
$sample['lines'][]=['vat_percent'=>'9'];
$expect(OfficeIssuedQuotationPdf::nativeVat($sample)===null,'Mixed rates cannot use one rate');
$sample['lines']=[['vat_percent'=>'0']];
$expect(OfficeIssuedQuotationPdf::nativeVat($sample)===['vat'=>0,'inclusive'=>50],'Explicit zero rate');
$sample['commercial_breakdown']=['method'=>'external_confirmed_source'];
$expect(OfficeIssuedQuotationPdf::nativeVat($sample)===null,'Preserve external VAT');
$sample['lines']=[[]];unset($sample['commercial_breakdown']);
$expect(OfficeIssuedQuotationPdf::nativeVat($sample)===null,'Never assume VAT on legacy lines');
$wrong=$document;
$wrong['snapshot']['commercial_breakdown']['amount_ex_vat_cents']++;
$reject(fn()=>$render->invoke(null,$wrong),'PDF rejects inconsistent commercial snapshot');
// Existing manually priced quotation variants stay unchanged when the feature activates.
$db->exec("UPDATE office_quotations SET status='draft'");
$legacy=$latest;
unset($legacy['commercial_breakdown']);
$legacy['commercial_sale_price_ex_vat']='1300.00';
$legacy['amount_ex_vat_cents']=130000;
$json=json_encode($legacy,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$db->prepare('UPDATE office_quotation_versions SET snapshot_json=?,snapshot_sha256=? WHERE quotation_id=? AND version=3')->execute([$json,hash('sha256',$json),$quote]);
$expect(OfficeCalculationQuotationDraft::create($db,11,12,1,7)===$quote && $db->query('SELECT snapshot_json FROM office_quotation_versions WHERE version=3')->fetchColumn()===$json,'Legacy snapshot is not silently converted or repriced');
$expect(OfficeCalculationQuotationDraft::setSalePrice($db,11,$quote,3,7,'1300.00')===4,'Existing manual commercial flow remains available');

// Guarded AI proposal and reviewed text-only revision on the existing disposable fixture.
// The injected provider receives only the explicitly previewed projection; no external request.
$aiFlags=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_TEST_AI_PROPOSALS_ENABLED'=>'enabled',
    'OFFICE_TEST_AI_CALCULATION_ENABLED'=>'enabled','OFFICE_TEST_AI_QUOTATION_ENABLED'=>'enabled',
    'OFFICE_TEST_AI_QUOTATION_PRIVACY_VERIFIED'=>'enabled'];
$oldFlags=[];
foreach ($aiFlags as $flag=>$value) {$oldFlags[$flag]=getenv($flag);putenv($flag.'='.$value);}
try {
    $source=OfficeCalculationQuotationDraft::customerAiContext($db,11,$quote,4,7);
    $hash=$source['snapshot_sha256'];
    $expect(array_keys($source)===['draft_id','snapshot_sha256','lines'] && count($source['lines'])===1
        && array_keys($source['lines'][0])===['description','quantity'],'Only a bounded customer-facing projection is exposed');
    $calls=0;
    $provider=static function(int $actor,int $draft,string $task) use (&$calls,$expect,$source):array {
        $calls++;
        $data=json_decode($task,true,16,JSON_THROW_ON_ERROR);
        $expect($actor===7 && $draft===12 && $data['lines']===$source['lines'],'Exact previewed context and authorized draft reach the provider');
        $expect(array_keys($data)===['task','lines'] && !str_contains($task,'1300.00') && !str_contains($task,'direct_cents')
            && !str_contains($task,'Commerciële calculatie'),'No separate price, internal cost or client title leaves the quotation');
        return ['humanReviewRequired'=>true,'suggestedTools'=>[],'calculationProposals'=>[],'recipeProposals'=>[],
            'text'=>json_encode(['introduction'=>'Dank voor uw aanvraag.','scope'=>'De offerte betreft werkzaamheden aan de kozijnen.'],JSON_THROW_ON_ERROR)];
    };
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,false,$provider),'No provider call without explicit consent');
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,9,$hash,true,$provider),'Unassigned operator cannot send quotation data');
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,str_repeat('0',64),true,$provider),'Stale preview cannot be sent');
    putenv('OFFICE_TEST_AI_QUOTATION_PRIVACY_VERIFIED=disabled');
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,$provider),'Privacy flag is mandatory');
    putenv('OFFICE_TEST_AI_QUOTATION_PRIVACY_VERIFIED=enabled');
    $expect($calls===0,'All denied proposals remain local');
    $result=OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,$provider);
    $expect($calls===1 && $result['snapshot_sha256']===$hash && isset($result['text']['scope']),'Proposal received for exact version');
    $reviewNotice='Dit concept is bedoeld voor menselijke beoordeling.';
    $clean=OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,
        static fn()=>['humanReviewRequired'=>true,'suggestedTools'=>[],'text'=>json_encode([
            'introduction'=>'Dank voor uw aanvraag. '.$reviewNotice,'scope'=>'Werkzaamheden aan de kozijnen.',
            'technical'=>'Controleer de aansluiting.'],JSON_THROW_ON_ERROR)]);
    $expect($clean['text']['introduction']==='Dank voor uw aanvraag.' && $clean['text']['technical']==='Controleer de aansluiting.',
        'Omit internal review notice while preserving technical instructions');
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,
        static fn()=>['humanReviewRequired'=>true,'suggestedTools'=>[],'text'=>json_encode([
            'introduction'=>'Dank voor uw aanvraag.','scope'=>$reviewNotice],JSON_THROW_ON_ERROR)]),'Reject empty cleaned scope');
    // Empty optional technical text must not invalidate a proposal.
    $required=[
        'introduction'=>'Dank voor uw aanvraag.',
        'scope'=>'Werkzaamheden aan de kozijnen.',
    ];
    $propose=static function(array $fields, bool $humanReview=true)
        use ($db,$quote,$hash):array {
        return OfficeCalculationQuotationDraft::proposeCustomerText(
            $db,11,$quote,4,7,$hash,true,
            static fn()=>[
                'humanReviewRequired'=>$humanReview,
                'suggestedTools'=>[],
                'text'=>json_encode($fields,JSON_THROW_ON_ERROR),
            ]);
    };
    $snapshotBefore=$db->query(
        'SELECT snapshot_json FROM office_quotation_versions WHERE version=4'
    )->fetchColumn();
    $expect($propose($required)['text']===$required,
        'Missing optional technical field accepted');
    foreach (['','   ',$reviewNotice] as $emptyTechnical) {
        $optional=$propose($required+['technical'=>$emptyTechnical]);
        $expect($optional['text']===$required,
            'Empty optional technical field omitted');
        $expect($optional['snapshot_sha256']===$hash,
            'Optional technical cleanup retains source identity');
    }
    $validTechnical='Controleer de aansluiting.';
    foreach ([$validTechnical,$validTechnical.' '.$reviewNotice] as $technical) {
        $expect($propose($required+['technical'=>$technical])['text']['technical']
            ===$validTechnical,'Valid technical text preserved');
    }
    foreach (['introduction','scope'] as $field) {
        foreach (['','   ',$reviewNotice] as $emptyRequired) {
            $invalid=$required;
            $invalid[$field]=$emptyRequired;
            $reject(fn()=>$propose($invalid),
                'Reject empty required field: '.$field);
        }
    }
    $reject(fn()=>$propose($required+[
        'technical'=>'Menselijke beoordeling is noodzakelijk.'
    ]),'Reject remaining internal review notice');
    $reject(fn()=>$propose($required+['technical'=>''],false),
        'Optional cleanup cannot bypass human review');
    $expect($db->query(
        'SELECT snapshot_json FROM office_quotation_versions WHERE version=4'
    )->fetchColumn()===$snapshotBefore,
        'Proposal cleanup cannot modify quotation snapshot');

    $technicalProposal=OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,
        static fn()=>['humanReviewRequired'=>true,'suggestedTools'=>[],'text'=>json_encode(['introduction'=>'Dank voor uw aanvraag.','scope'=>'Werkzaamheden aan de kozijnen.','technical'=>'Controleer de beschreven aansluiting.'],JSON_THROW_ON_ERROR)]);
    $expect(isset($technicalProposal['text']['technical']),'Specialist may propose explicitly sourced technical text for review');
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,
        static fn()=>['humanReviewRequired'=>true,'suggestedTools'=>[],'text'=>json_encode(['introduction'=>'Dank.','scope'=>'Kozijnen.','planning'=>'Morgen.'],JSON_THROW_ON_ERROR)]),'Specialist may not propose unconfirmed planning');
    $expect((int)$db->query('SELECT version FROM office_quotations')->fetchColumn()===4,'Proposal does not save or approve any quotation');
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,
        static fn()=>['humanReviewRequired'=>true,'suggestedTools'=>['send'],'text'=>'{}']),'Reject AI tool suggestions');
    $reject(fn()=>OfficeCalculationQuotationDraft::proposeCustomerText($db,11,$quote,4,7,$hash,true,
        static fn()=>throw new RuntimeException('provider unavailable')),'AI failure leaves manual flow available');
    $reject(fn()=>OfficeCalculationQuotationDraft::reviewAiCustomerText($db,11,$quote,4,7,$hash,$result['text'],false),'Explicit human review required');
    $reject(fn()=>OfficeCalculationQuotationDraft::reviewAiCustomerText($db,11,$quote,4,9,$hash,$result['text'],true),'Unauthorized reviewer cannot save');
    $reject(fn()=>OfficeCalculationQuotationDraft::reviewAiCustomerText($db,11,$quote,4,7,$hash,$result['text']+['planning'=>'Tomorrow'],true),'AI review cannot modify other conditions');
    $before=$db->query('SELECT snapshot_json FROM office_quotation_versions WHERE version=4')->fetchColumn();
    $reviewed=$result['text'];$reviewed['scope']='Door medewerker gecontroleerde werkzaamheden aan de kozijnen.';
    $expect(OfficeCalculationQuotationDraft::reviewAiCustomerText($db,11,$quote,4,7,$hash,$reviewed,true)===5,'Explicit review creates one new draft revision');
    $after=json_decode($db->query('SELECT snapshot_json FROM office_quotation_versions WHERE version=5')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
    $previous=json_decode($before,true,512,JSON_THROW_ON_ERROR);
    $expect($after['customer_text']['scope']===$reviewed['scope']
        && $after['customer_text']['technical']===$previous['customer_text']['technical'],'Reviewed wording and unrelated sections preserved');
    unset($after['customer_text'],$previous['customer_text']);
    $expect($after===$previous,'AI review cannot modify commercial price, terms, quantities or other snapshot data');
    $expect($db->query('SELECT cost_sha256 FROM office_quotation_budget_bindings WHERE quotation_version=4')->fetchColumn()
        ===$db->query('SELECT cost_sha256 FROM office_quotation_budget_bindings WHERE quotation_version=5')->fetchColumn(),'AI review retains exact cost evidence');
    $expect($db->query('SELECT status FROM office_quotations')->fetchColumn()==='draft','Independent approval still required');
    $reject(fn()=>OfficeCalculationQuotationDraft::reviewAiCustomerText($db,11,$quote,4,7,$hash,$reviewed,true),'Old proposal cannot overwrite newer version');
} finally {
    foreach ($oldFlags as $flag=>$value) putenv($value===false?$flag:$flag.'='.$value);
}
echo 'OFFICE_CALC_COMMERCIAL_QUOTATION='.($mysql?'MARIADB':'SQLITE')."_PASS\n";


require_once __DIR__.'/OfficeCalcExternalConfirmationTest.php';
