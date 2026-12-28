<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Intake/OfficeMount.php';
require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceBankPanel.php';
require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceView.php';
use Brebo\Office\Finance\OfficeFinanceView;
set_error_handler(static function(int $severity, string $message): never { throw new RuntimeException($message); });
putenv('OFFICE_BASE_PATH=/office-test');
$keys = array_keys(OfficeFinanceView::QUEUES);
$data = ['counts'=>array_fill_keys($keys, 0), 'amounts_inc_vat'=>array_fill_keys($keys,'0.00'),
  'queues'=>array_fill_keys($keys, []), 'generated_at'=>1];
$data['counts']['to_approve'] = 2;
$data['counts']['ready_to_pay'] = 3;
$data['amounts_inc_vat']['ready_to_pay'] = '1234.56';
$html = OfficeFinanceView::render($data, 'dashboard');
foreach (['Omzet YTD', 'Brutomarge', 'Bedrijfsresultaat YTD', 'Resterende contractwaarde', 'Conceptfacturen', 'Vervallen verkoopfacturen', '30 dagen', '60 dagen', '90 dagen', 'Niet beschikbaar', 'Goedgekeurde vrijgave', '1.234,56', 'queue=ready_to_pay', 'Geen bewijs van bankbetaling.'] as $expected) {
  if (!str_contains($html, $expected)) throw new RuntimeException('Missing overview evidence: '.$expected);
}
if (str_contains($html,'<span>Te factureren</span>')) throw new RuntimeException('Contract balance is not immediately invoiceable');
if (str_contains($html, '<span>Bankpositie</span>')) throw new RuntimeException('Bank KPI without permission');
foreach ([false, 1, 'true', null] as $grant) {
  $data['bank_read_allowed'] = $grant;
  if (str_contains(OfficeFinanceView::render($data, 'dashboard'), '<span>Bankpositie</span>')) throw new RuntimeException('Non-boolean bank grant');
}
$data['bank_read_allowed'] = true;
$data['bank_snapshot'] = null;
if (!str_contains(OfficeFinanceView::render($data, 'dashboard'), 'nog niet verbonden')) throw new RuntimeException('Offline bank suppressed');
$data['finance_unlinked_project'] = true;
$data['project'] = ['office_project_id'=>4,'title'=>'<script>bad</script>'];
$html = OfficeFinanceView::render($data, 'dashboard');
if (str_contains($html, '<span>Bankpositie</span>') || str_contains($html,'<script>bad</script>')) throw new RuntimeException('Project scope or escaping');
putenv('OFFICE_BASE_PATH=/office');
$html = OfficeFinanceView::render($data, 'dashboard');
if (str_contains($html, 'Financiële stuurinformatie') || str_contains($html,'aria-label="Bankgegevens"')) throw new RuntimeException('Test overview in production');
putenv('OFFICE_BASE_PATH=/office-test');
$dossier=['registered_dossier'=>['invoice'=>['id'=>42,'invoice_number'=>'SYNTH-42','supplier_name'=>'<script>supplier</script>','invoice_date'=>'2026-12-01','due_date'=>'2026-12-31','currency'=>'EUR','project_ids'=>[4],'subtotal'=>'100.00','vat_total'=>'21.00','total'=>'121.00'],'documents'=>[[]],'lines'=>[],'events'=>[]],'can_edit_dossier'=>true,'upload_csrf'=>'fixture','editable_projects'=>[]];
$detail=OfficeFinanceView::render($dossier,'dossier');
$questionsDown=OfficeFinanceView::render($dossier+['invoice_questions_unavailable'=>true,'invoice_questions'=>[['subject'=>'MUST NOT RENDER']]],'dossier');
if(!str_contains($questionsDown,'Vragen en opmerkingen zijn tijdelijk niet beschikbaar')
  ||!str_contains($questionsDown,'Originele factuur bekijken')
  ||str_contains($questionsDown,'name="action" value="create_question"')
  ||str_contains($questionsDown,'name="action" value="reply_question"')
  ||str_contains($questionsDown,'Er zijn nog geen vragen of opmerkingen')
  ||str_contains($questionsDown,'MUST NOT RENDER'))throw new RuntimeException('Missing optional conversation store must not hide native dossier or enable question actions');

foreach(['finance-dossier-layout','finance-dossier-header-grid','finance-dossier-total','document=1','Terug naar inkoopregister','name="action" value="save_header"','name="action" value="save_lines"'] as $expected)if(!str_contains($detail,$expected))throw new RuntimeException('Missing purchase detail: '.$expected);
if(str_contains($detail,'<script>supplier</script>')||strpos($detail,'finance-dossier-pdf')>strpos($detail,'finance-dossier-details'))throw new RuntimeException('Purchase detail escaping or pane order');
$dossier['can_edit_dossier']=false;
if(str_contains(OfficeFinanceView::render($dossier,'dossier'),'name="action" value="save_header"'))throw new RuntimeException('Read-only dossier exposed write action');
require_once dirname(__DIR__).'/src/Finance/OfficeFinanceUploadBatch.php';
$uploadClass=\Brebo\Office\Finance\OfficeFinanceUploadBatch::class;
$files=$uploadClass::files(['name'=>['one.pdf','two.pdf'],'tmp_name'=>['/tmp/one','/tmp/two'],'error'=>[0,0],'size'=>[5,6]]);
if(count($files)!==2||$files[1]['size']!==6)throw new RuntimeException('Upload list normalization');
$root=sys_get_temp_dir().'/finance-upload-test-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
  $tmp=$root.'/fixture.pdf';file_put_contents($tmp,"%PDF-1.4\n%%EOF\n");
  $file=['name'=>'fixture.pdf','tmp_name'=>$tmp,'error'=>UPLOAD_ERR_OK,'size'=>filesize($tmp)];
  $bad=array_replace($file,['error'=>UPLOAD_ERR_PARTIAL]);
  $results=$uploadClass::store([$file,$file,$bad],$root,'1',is_file(...),copy(...));
  if(array_column($results,'status')!==['stored','duplicate','error']||$results[0]['id']!==$results[1]['id']||count(glob($root.'/*.json'))!==1)throw new RuntimeException('Bulk storage or duplicate result');
  $other=$uploadClass::store([$file],$root,'2',is_file(...),copy(...));
  if($other[0]['status']!=='stored'||$other[0]['id']===$results[0]['id'])throw new RuntimeException('Cross-operator duplicate disclosure');
  $html=OfficeFinanceView::render(['upload_csrf'=>'fixture','can_upload_drafts'=>true,'upload_batch_results'=>[['name'=>'<script>bad</script>','message'=>'Opgeslagen','id'=>$results[0]['id']]]],'new');
  if(!str_contains($html,'name="invoice_file[]"')||!str_contains($html,'multiple required')||!str_contains($html,'Concept openen')||str_contains($html,'<script>bad</script>'))throw new RuntimeException('Bulk upload UI');
}finally{foreach(array_merge(glob($root.'/*')?:[],glob($root.'/.finance-*')?:[]) as $path)if(is_file($path))unlink($path);rmdir($root);}
$mailHtml=OfficeFinanceView::render(['upload_csrf'=>'fixture','can_upload_drafts'=>true,'finance_mail_candidates'=>[['id'=>12,'filename'=>'<script>mail</script>','subject'=>'Factuur','received_at'=>'2026-12-14']]],'new');
if(!str_contains($mailHtml,'name="mail_attachment_ids[]" value="12"')||!str_contains($mailHtml,'value="import_mail"')||str_contains($mailHtml,'<script>mail</script>'))throw new RuntimeException('Mail candidate selection and escaping');
if(str_contains(OfficeFinanceView::render(['upload_csrf'=>'fixture','can_upload_drafts'=>false,'finance_mail_candidates'=>[['id'=>12]]],'new'),'name="mail_attachment_ids[]"'))throw new RuntimeException('Read-only mail import UI');
require_once dirname(__DIR__).'/src/Finance/OfficeFinanceMailIntake.php';
$fixtureDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$fixtureDb->exec("CREATE TABLE office_operator_accounts(id INTEGER,active INTEGER);INSERT INTO office_operator_accounts VALUES(1,1),(2,1);CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);INSERT INTO office_module_permissions VALUES(1,'finance','read'),(1,'finance','draft_edit'),(2,'finance','read'),(2,'finance','draft_edit');CREATE TABLE office_mail_mailboxes(id INTEGER,active INTEGER,mailbox_type TEXT);INSERT INTO office_mail_mailboxes VALUES(1,1,'functional'),(2,1,'personal');CREATE TABLE office_mail_mailbox_access(mailbox_id INTEGER,operator_id INTEGER,can_read INTEGER);INSERT INTO office_mail_mailbox_access VALUES(1,1,1),(2,1,1);CREATE TABLE office_mail_messages(id INTEGER,mailbox_id INTEGER,received_at TEXT,subject TEXT);INSERT INTO office_mail_messages VALUES(1,1,'2026-12-14','Invoice'),(2,2,'2026-12-14','Private');CREATE TABLE office_mail_attachments(id INTEGER,message_id INTEGER,filename TEXT,byte_size INTEGER,sha256 TEXT,private_storage_key TEXT,content_type TEXT);INSERT INTO office_mail_attachments VALUES(1,1,'invoice.pdf',12,'hash','key','application/pdf'),(2,2,'private.pdf',12,'hash','key','application/pdf')");
$oldFlag=getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED');putenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED=enabled');
$mailIntake=new \Brebo\Office\Finance\OfficeFinanceMailIntake($fixtureDb);
$candidates=$mailIntake->candidates('1');
if(count($candidates)!==1||(int)$candidates[0]['id']!==1||isset($candidates[0]['private_storage_key'])||$mailIntake->candidates('2')!==[])throw new RuntimeException('Mail functional ACL and private locator isolation');
putenv($oldFlag===false?'OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED':'OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED='.$oldFlag);
require_once dirname(__DIR__).'/src/Finance/OfficeFinanceDraftExtraction.php';
$extractor=\Brebo\Office\Finance\OfficeFinanceDraftExtraction::class;
$root=sys_get_temp_dir().'/finance-extract-test-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
  $id=str_repeat('a',32);$other=str_repeat('b',32);$file=str_repeat('c',48).'.pdf';$bytes="%PDF-1.4\n%%EOF\n";
  file_put_contents($root.'/'.$file,$bytes);
  $record=['id'=>$id,'operator_id'=>'1','file'=>$file,'mime'=>'application/pdf','sha256'=>hash('sha256',$bytes),'review'=>['supplier_name'=>'Handmatig'],'status'=>'manual_review_complete'];
  file_put_contents($root.'/'.$id.'.json',json_encode($record,JSON_THROW_ON_ERROR));
  file_put_contents($root.'/'.$other.'.json',json_encode(array_replace($record,['id'=>$other,'operator_id'=>'2']),JSON_THROW_ON_ERROR));
  $calls=0;$transport=static function()use(&$calls):array{$calls++;return ['status'=>'extracted','text'=>'Factuur 123'];};
  $results=$extractor::batch($root,'1',[$id,$other],$transport);
  if(array_column($results,'status')!==['extracted','error']||isset($results[1]['id'])||$calls!==1)throw new RuntimeException('Extraction batch owner isolation');
  $saved=$extractor::record($root,$id,'1');
  if($saved['review']!==$record['review']||$saved['status']!==$record['status']||$saved['extraction']['source_sha256']!==$record['sha256'])throw new RuntimeException('Extraction overwrote manual review or lost source');
  if($extractor::batch($root,'1',[$id],$transport)[0]['status']!=='already_extracted'||$calls!==1)throw new RuntimeException('Extraction retry not idempotent');
  $retry=str_repeat('d',32);
  $retryRecord=array_replace($record,['id'=>$retry]);
  file_put_contents($root.'/'.$retry.'.json',json_encode($retryRecord,JSON_THROW_ON_ERROR));
  $before=file_get_contents($root.'/'.$retry.'.json');
  $failed=$extractor::batch($root,'1',[$retry],static function():array{throw new RuntimeException('Fictieve extractiestoring');});
  if($failed[0]['status']!=='error'||file_get_contents($root.'/'.$retry.'.json')!==$before)throw new RuntimeException('Failed extraction changed original concept');
  $empty=$extractor::batch($root,'1',[$retry],static fn():array=>['status'=>'no_text','text'=>'']);
  if($empty[0]['status']!=='no_text'||$extractor::record($root,$retry,'1')['review']!==$retryRecord['review'])throw new RuntimeException('No-text result lost manual review');
  if($extractor::batch($root,'1',[$retry],$transport)[0]['status']!=='extracted'||$calls!==2)throw new RuntimeException('No-text extraction not retryable');
  $html=OfficeFinanceView::render(['upload_csrf'=>'fixture','can_upload_drafts'=>true,'drafts'=>[['id'=>$id,'original_name'=>'fixture.pdf','created_at'=>'2026-12-14','mime'=>'application/pdf','status'=>'manual_review_complete','extraction_status'=>'extracted']]],'new');
  if(!str_contains($html,'name="draft_ids[]"')||!str_contains($html,'value="extract_batch"')||!str_contains($html,'Uitgelezen'))throw new RuntimeException('Batch extraction UI');
}finally{foreach(array_merge(glob($root.'/*')?:[],glob($root.'/.draft-*')?:[])as$path)if(is_file($path))unlink($path);rmdir($root);}
require_once dirname(__DIR__).'/src/Finance/OfficeFinanceExtractionQueue.php';
$queue=\Brebo\Office\Finance\OfficeFinanceExtractionQueue::class;
$root=sys_get_temp_dir().'/finance-queue-test-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
  $ids=[str_repeat('1',32),str_repeat('2',32),str_repeat('3',32),str_repeat('4',32)];
  $file=str_repeat('e',48).'.pdf';$bytes="%PDF-1.4\n%%EOF\n";file_put_contents($root.'/'.$file,$bytes);
  foreach($ids as$i=>$id)file_put_contents($root.'/'.$id.'.json',json_encode(['id'=>$id,'operator_id'=>$i===3?'2':'1','file'=>$file,'mime'=>'application/pdf','sha256'=>hash('sha256',$bytes),'review'=>['supplier_name'=>'Handmatig']],JSON_THROW_ON_ERROR));
  $result=$queue::enqueue($root,'1',$ids);
  if(array_column($result,'status')!==['queued','queued','queued','error']||isset($result[3]['id']))throw new RuntimeException('Queue ownership boundary');
  if($queue::enqueue($root,'1',[$ids[0]])[0]['status']!=='queued')throw new RuntimeException('Queue idempotent enqueue');
  $calls=0;$transport=static function()use(&$calls):array{$calls++;return ['status'=>'extracted','text'=>'Factuur'];};
  $deny=static fn(string $actor,array $record):bool=>$record['id']!==$ids[1];
  $counts=$queue::work($root,$deny,$transport);
  if($counts['processed']!==2||$counts['extracted']!==1||$counts['denied']!==1||$calls!==1)throw new RuntimeException('Queue authorization or bounded worker');
  $record=$extractor::record($root,$ids[0],'1');
  if($record['extraction_queue']['state']!=='extracted'||$record['review']['supplier_name']!=='Handmatig')throw new RuntimeException('Queue extraction lost review');
  $record=$extractor::record($root,$ids[2],'1');$record['extraction_queue']['state']='running';
  file_put_contents($root.'/'.$ids[2].'.json',json_encode($record,JSON_THROW_ON_ERROR));
  $counts=$queue::work($root,$deny,$transport);
  if($counts['interrupted']!==1||$calls!==1)throw new RuntimeException('Uncertain request replayed');
  $queue::enqueue($root,'1',[$ids[2]]);
  $counts=$queue::work($root,$deny,$transport);
  if($counts['extracted']!==1||$calls!==2)throw new RuntimeException('Explicit retry unavailable');
  $html=OfficeFinanceView::render(['upload_csrf'=>'fixture','can_upload_drafts'=>true,'extraction_queue_enabled'=>true,'drafts'=>[['id'=>$ids[0],'created_at'=>'2026-12-14','mime'=>'application/pdf','status'=>'uploaded_not_processed','queue_state'=>'queued']]],'new');
  if(!str_contains($html,'In wachtrij')||!str_contains($html,'max. 20'))throw new RuntimeException('Durable queue UI');
}finally{foreach(array_merge(glob($root.'/*')?:[],glob($root.'/.draft-*')?:[])as$path)if(is_file($path))unlink($path);rmdir($root);}
require_once dirname(__DIR__).'/src/Finance/OfficeFinanceMoneybirdRoundTrip.php';
$round=\Brebo\Office\Finance\OfficeFinanceMoneybirdRoundTrip::class;
$root=sys_get_temp_dir().'/finance-moneybird-test-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
  $id=str_repeat('a',32);$file=str_repeat('c',48).'.pdf';$bytes="%PDF-1.4\n%%EOF\n";$sha=hash('sha256',$bytes);
  file_put_contents($root.'/'.$file,$bytes);
  $record=['id'=>$id,'operator_id'=>'1','file'=>$file,'mime'=>'application/pdf','sha256'=>$sha,'status'=>'uploaded_not_processed',
    'created_at'=>gmdate('c'),'source'=>['kind'=>'functional_mail_attachment','automatic_intake'=>true,'sha256'=>$sha]];
  $extractor::saveLocked($root,$record);
  $authorize=static fn()=>true;$calls=0;
  $request=static function($method,$path,$payload)use(&$calls,$sha,$bytes){
    $calls++;
    if($method==='POST'){
      if(base64_decode($payload['content_base64'],true)!==$bytes||$payload['expected_administration_id']!=='999')throw new RuntimeException('Incorrect submission source');
      return ['status'=>'ok','provider'=>'moneybird','document'=>['provider'=>'moneybird','source_sha256'=>$sha,
        'provider_administration_id'=>'999','provider_document_id'=>'100','provider_attachment_id'=>'900','status'=>'uploaded_untyped']];
    }
    return ['status'=>'recognized','provider'=>'moneybird','source_sha256'=>$sha,'source_bytes_verified'=>true,
      'provider_administration_id'=>'999','provider_document_id'=>'100','provider_attachment_id'=>'900','proposal'=>[
        'supplier_name'=>'Test','reference'=>'TEST','net'=>'100.00','gross'=>'121.00','currency'=>'EUR',
        'lines'=>[['provider_line_id'=>'10','description'=>'Test','quantity'=>'2','unit_price'=>'50','net_amount'=>'100',
          'tax_rate_id'=>'5','tax_percentage'=>'21','ledger_account_id'=>'6','ledger_name'=>'Inkoop diensten']]]];
  };
  if($round::work($root,'999',time()-60,$authorize,$request,str_repeat('0',64))['processed']!==0||$calls!==0)throw new RuntimeException('Unexpected sandbox source accepted');
  $counts=$round::work($root,'999',time()-60,static fn()=>false,$request,$sha);
  if($counts['denied']!==1||$calls!==0)throw new RuntimeException('Moneybird missing authorization');
  $denied=$extractor::record($root,$id,'1');
  if(($denied['moneybird_recognition']['next_at']??0)<=time()||$round::work($root,'999',time()-60,$authorize,$request,$sha)['processed']!==0)throw new RuntimeException('Denied work monopolizes worker');
  $denied['moneybird_recognition']['next_at']=0;$extractor::saveLocked($root,$denied);
  if($round::work($root,'999',time()-60,$authorize,$request,$sha)['waiting']!==1||$calls!==1)throw new RuntimeException('Moneybird submission missing');
  $saved=$extractor::record($root,$id,'1');
  if($saved['moneybird_recognition']['state']!=='waiting'||$saved['status']!==$record['status'])throw new RuntimeException('Moneybird receipt lost');
  $round::work($root,'999',time()-60,$authorize,$request,$sha);
  if($calls!==1)throw new RuntimeException('Moneybird poll delay missing');
  $saved['moneybird_recognition']['next_at']=0;$extractor::saveLocked($root,$saved);
  if($round::work($root,'999',time()-60,$authorize,$request,$sha)['recognized']!==1||$calls!==2)throw new RuntimeException('Moneybird return missing');
  $saved=$extractor::record($root,$id,'1');
  if(isset($saved['review'])||$saved['status']!==$record['status']||$saved['moneybird_recognition']['proposal']['lines'][0]['ledger_name']!=='Inkoop diensten')throw new RuntimeException('Moneybird overwrote review or lost rubrication');
  $round::work($root,'999',time()-60,$authorize,$request,$sha);
  if($calls!==2)throw new RuntimeException('Moneybird repeated completed document');
  $saved['moneybird_recognition']['state']='submitting';$saved['moneybird_recognition']['next_at']=0;
  $extractor::saveLocked($root,$saved);
  if($round::work($root,'999',time()-60,$authorize,$request,$sha)['reconciliation']!==1||$calls!==2)throw new RuntimeException('Moneybird replayed uncertain write');
}finally{foreach(array_merge(glob($root.'/*')?:[],glob($root.'/.draft-*')?:[])as$path)if(is_file($path))unlink($path);rmdir($root);}
require_once dirname(__DIR__).'/src/Finance/OfficeFinanceAutomaticMailIntake.php';
$autoClass=\Brebo\Office\Finance\OfficeFinanceAutomaticMailIntake::class;
if(!$autoClass::looksLikeInvoice(['filename'=>'factuur123.pdf','subject'=>'Levering'])||
  $autoClass::looksLikeInvoice(['filename'=>'factuur123.pdf','subject'=>'Betalingsherinnering'])||
  $autoClass::looksLikeInvoice(['filename'=>'voorwaarden.pdf','subject'=>'Documenten'])||
  $autoClass::looksLikeInvoice(['filename'=>'factuur.zip','subject'=>'Factuur']))throw new RuntimeException('Automatic mail conservative recognition');
$fixtureDb->exec("ALTER TABLE office_mail_messages ADD COLUMN classification_status TEXT DEFAULT 'unprocessed';
  CREATE TABLE office_mail_board_routes(message_id INTEGER,module_key TEXT,suggested_module TEXT,suggestion_reason TEXT,changed_by_operator_id INTEGER);
  INSERT INTO office_mail_board_routes VALUES(1,'finance','finance','Voorstel op basis van gecontroleerde Zoho-map',NULL),(2,'finance','finance','Voorstel op basis van gecontroleerde Zoho-map',NULL)");
$nativeSchemaFixture=<<<'SQL'
  CREATE TABLE office_development_migrations(migration_id TEXT PRIMARY KEY,checksum TEXT NOT NULL);
  CREATE TABLE office_finance_invoices(id INTEGER PRIMARY KEY,supplier_id INTEGER,supplier_name VARCHAR(255) NOT NULL COLLATE NOCASE,invoice_number VARCHAR(128) NOT NULL COLLATE NOCASE,invoice_date TEXT,due_date TEXT,currency TEXT,subtotal TEXT,vat_total TEXT,total TEXT,status TEXT,created_by TEXT);
  CREATE TABLE office_finance_invoice_documents(id INTEGER PRIMARY KEY,invoice_id INTEGER NOT NULL,document_id INTEGER,document_reference TEXT,created_at TEXT,sha256 CHAR(64) NOT NULL,storage_reference VARCHAR(255) NOT NULL,mime_type VARCHAR(64) NOT NULL);
  CREATE TABLE office_finance_invoice_lines(id INTEGER PRIMARY KEY,invoice_id INTEGER,line_number INTEGER,description TEXT,quantity TEXT,unit TEXT,unit_price TEXT,net_amount TEXT,vat_rate TEXT,vat_amount TEXT,office_project_id INTEGER);
  CREATE TABLE office_finance_invoice_events(id INTEGER PRIMARY KEY,invoice_id INTEGER,event_type TEXT,operator_id TEXT,event_data TEXT);
  CREATE UNIQUE INDEX uq_finance_original_sha256 ON office_finance_invoice_documents(sha256);
  CREATE UNIQUE INDEX uq_finance_original_invoice ON office_finance_invoice_documents(invoice_id);
  CREATE UNIQUE INDEX uq_finance_supplier_invoice ON office_finance_invoices(supplier_name,invoice_number);
  CREATE TABLE office_projects(id INTEGER,title TEXT);
  INSERT INTO office_projects VALUES(10,'Fixture A'),(20,'Fixture B');
  CREATE TABLE office_project_memberships(operator_id INTEGER,project_id INTEGER,permission TEXT);
  INSERT INTO office_project_memberships VALUES(1,10,'manage'),(2,20,'manage');
  CREATE TABLE fixture_registration_failure(enabled INTEGER);
  INSERT INTO fixture_registration_failure VALUES(0);
  CREATE TRIGGER fixture_fail_event BEFORE INSERT ON office_finance_invoice_events
    WHEN (SELECT enabled FROM fixture_registration_failure)=1 BEGIN SELECT RAISE(ABORT,'fixture'); END;
SQL;
$fixtureDb->exec($nativeSchemaFixture);
$auto=new $autoClass($fixtureDb,'1',1,'2026-12-01');
$nativeSchema=\Brebo\Office\Finance\OfficeFinanceNativeSourceSchema::class;
$blocked=static function(callable $fn):void{
  try{$fn();}catch(\DomainException|\InvalidArgumentException|\OutOfBoundsException|\RuntimeException $error){return;}
  throw new \LogicException('Unsafe native registration unexpectedly succeeded');
};
$blocked(fn()=>$auto->preflight()); // Even intact columns alone are not verified.
$fixtureDb->prepare('INSERT INTO office_development_migrations VALUES(?,?)')->execute([$nativeSchema::ID,$nativeSchema::checksum()]);
$auto->preflight();
// Use an independent database: Xdebug may retain a read statement from preflight.
$missingIndexDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$missingIndexDb->exec(str_replace('CREATE UNIQUE INDEX uq_finance_original_sha256 ON office_finance_invoice_documents(sha256);','',$nativeSchemaFixture));
$missingIndexDb->prepare('INSERT INTO office_development_migrations VALUES(?,?)')->execute([$nativeSchema::ID,$nativeSchema::checksum()]);
$blocked(fn()=>$nativeSchema::requireVerified($missingIndexDb));

require_once dirname(__DIR__).'/src/Finance/OfficeFinanceNativeRegistration.php';
$registration=new \Brebo\Office\Finance\OfficeFinanceNativeRegistration($fixtureDb);
$nativeRegistration=\Brebo\Office\Finance\OfficeFinanceNativeRegistration::class;
$root=sys_get_temp_dir().'/finance-register-'.bin2hex(random_bytes(6));mkdir($root,0700);
try{
  $bytes="%PDF-1.4\n% Fixture purchase\n%%EOF\n";
  $file=str_repeat('a',48).'.pdf';$id=str_repeat('b',32);file_put_contents($root.'/'.$file,$bytes);
  $sha=hash('sha256',$bytes);
  $fixtureDb->prepare('UPDATE office_mail_attachments SET sha256=? WHERE id=1')->execute([$sha]);
  $record=['id'=>$id,'operator_id'=>'1','file'=>$file,'mime'=>'application/pdf','sha256'=>$sha,
    'status'=>'manual_review_complete','created_at'=>'2026-12-18T12:00:00Z','reviewed_by'=>'1','reviewed_at'=>'2026-12-18T12:00:00Z','office_project_id'=>10,
    'source'=>['kind'=>'functional_mail_attachment','attachment_id'=>1,'message_id'=>1,'sha256'=>$sha],
    'review'=>['supplier_name'=>'Fixture Supplier','invoice_number'=>'SYNTH-42','invoice_date'=>'2026-12-18','due_date'=>'','amount_inc_vat'=>'121.00','vat_amount'=>'21.00'],
    'review_lines'=>[['description'=>'Fixture materials','quantity'=>'1','unit'=>'stuk','unit_price'=>'100.00','line_total'=>'100.00','vat_rate'=>'21']]];
  $write=static function(array $row)use($root):void{file_put_contents($root.'/'.$row['id'].'.json',json_encode($row,JSON_THROW_ON_ERROR));};
  $attempt=static function(array $row,string $actor)use($registration,$root,$nativeRegistration):int{
    $lock=\Brebo\Office\Finance\OfficeFinanceDraftExtraction::lock($root,$row['id']);
    try{return $registration->registerLocked($actor,$root,$row['id'],$nativeRegistration::reviewToken($row));}
    finally{fclose($lock);}
  };
  $write($record);
  $blocked(fn()=>$attempt($record,'2'));
  $bad=$record;$bad['office_project_id']=20;$write($bad);$blocked(fn()=>$attempt($bad,'1'));$write($record);
  $fixtureDb->exec('UPDATE office_mail_mailbox_access SET can_read=0 WHERE mailbox_id=1');
  $blocked(fn()=>$attempt($record,'1'));
  $fixtureDb->exec('UPDATE office_mail_mailbox_access SET can_read=1 WHERE mailbox_id=1');
  $bad=$record;$bad['review']['amount_inc_vat']='121.01';$write($bad);$blocked(fn()=>$attempt($bad,'1'));$write($record);
  $bad=$record;$bad['status']='manual_review_incomplete';$write($bad);$blocked(fn()=>$attempt($bad,'1'));$write($record);
  $blocked(fn()=>$registration->registerLocked('1',$root,$id,str_repeat('0',64)));
  file_put_contents($root.'/'.$file,$bytes.'changed');$blocked(fn()=>$attempt($record,'1'));file_put_contents($root.'/'.$file,$bytes);
  if((int)$fixtureDb->query('SELECT COUNT(*) FROM office_finance_invoices')->fetchColumn()!==0)throw new RuntimeException('Rejected attempts created a native invoice');
  // Force the last write to fail: header, lines and document must all roll back.
  $fixtureDb->exec('UPDATE fixture_registration_failure SET enabled=1');
  $blocked(fn()=>$attempt($record,'1'));
  foreach(['invoices','invoice_lines','invoice_documents','invoice_events'] as $table)
    if((int)$fixtureDb->query('SELECT COUNT(*) FROM office_finance_'.$table)->fetchColumn()!==0)throw new RuntimeException('Partial registration');
  $fixtureDb->exec('UPDATE fixture_registration_failure SET enabled=0');
  $native=$attempt($record,'1');
  if($attempt($record,'1')!==$native||$registration->registeredId('1',$record)!==$native)throw new RuntimeException('Same original replay duplicated');
  $d=(new \Brebo\Office\Finance\OfficeFinanceDraftRegister($fixtureDb))->findVisible('1',$native);
  if($d['invoice']['status']!=='draft'||$d['invoice']['supplier_id']!==null||$d['invoice']['total']!=='121.00'
    ||count($d['lines'])!==1||$d['lines'][0]['net_amount']!=='100.00'||$d['lines'][0]['vat_amount']!=='21.00'
    ||$d['documents'][0]['sha256']!==$sha||$d['documents'][0]['storage_reference']!==$file
    ||$d['events'][0]['event_type']!=='native_draft_registered')throw new RuntimeException('Native dossier/amounts/source not preserved');
  $blocked(fn()=>(new \Brebo\Office\Finance\OfficeFinanceDraftRegister($fixtureDb))->findVisible('2',$native));
  $other=$record;unset($other['source']);$other['id']=str_repeat('c',32);$other['operator_id']='2';$other['reviewed_by']='2';$other['office_project_id']=20;
  $write($other);$blocked(fn()=>$attempt($other,'2'));
  $other['file']=str_repeat('d',48).'.pdf';file_put_contents($root.'/'.$other['file'],$bytes.'Other');
  $other['sha256']=hash_file('sha256',$root.'/'.$other['file']);$other['review']['supplier_name']='fixture supplier';
  $write($other);$blocked(fn()=>$attempt($other,'2'));
  if((int)$fixtureDb->query('SELECT COUNT(*) FROM office_finance_invoices')->fetchColumn()!==1)throw new RuntimeException('Cross-operator duplicate inserted');
  $auto->preflight();
  $html=OfficeFinanceView::render(['upload_csrf'=>'fixture','draft'=>$record+['project_choices'=>[10=>'Fixture A'],'registration_available'=>true,'review_token'=>$nativeRegistration::reviewToken($record)]],'draft');
  if(!str_contains($html,'value="register_native"')||!str_contains($html,'confirm_original_eur'))throw new RuntimeException('Explicit review registration action absent');
  $html=OfficeFinanceView::render(['upload_csrf'=>'fixture','draft'=>$record+['registered'=>true,'registered_invoice_id'=>$native]],'draft');
  if(str_contains($html,'value="register_native"')||!str_contains($html,'Naar geregistreerd inkoopconcept'))throw new RuntimeException('Registered original remained editable');
}finally{foreach(array_merge(glob($root.'/*')?:[],glob($root.'/.draft-*')?:[])as$path)if(is_file($path))unlink($path);rmdir($root);}

if(!$auto->eligible(1)||$auto->eligible(2))throw new RuntimeException('Automatic mail explicit mailbox and route');
$fixtureDb->exec("UPDATE office_mail_board_routes SET suggestion_reason='Voorlopige trefwoordherkenning' WHERE message_id=1");
if($auto->eligible(1))throw new RuntimeException('Keyword route alone allowed automatic intake');
$fixtureDb->exec("UPDATE office_mail_board_routes SET changed_by_operator_id=1 WHERE message_id=1");
if(!$auto->eligible(1))throw new RuntimeException('Explicit manual Finance route');
$fixtureDb->exec("INSERT INTO office_mail_attachments VALUES(3,1,'extra.pdf',12,'hash','key','application/pdf')");
if($auto->eligible(1))throw new RuntimeException('Multiple attachments must remain manual');
$fixtureDb->exec("DELETE FROM office_mail_attachments WHERE id=3;UPDATE office_mail_board_routes SET module_key='crm' WHERE message_id=1");
if($auto->eligible(1))throw new RuntimeException('Rerouted source not revoked');
$fixtureDb->exec("UPDATE office_mail_board_routes SET module_key='finance' WHERE message_id=1;UPDATE office_mail_messages SET classification_status='rejected' WHERE id=1");
if($auto->eligible(1))throw new RuntimeException('Rejected mail intake allowed');
echo "OFFICE_FINANCE_OVERVIEW_OK\n";
