<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceSchema.php';
use Brebo\Office\Maintenance\OfficeMaintenanceSchema;

$dsn = (string)(getenv('MJOP_SCHEMA_CI_DSN') ?: '');
if (!str_starts_with($dsn, 'mysql:host=127.0.0.1;port=3306;dbname=brebo_office_test;')
    || getenv('MJOP_SCHEMA_CI_USER') !== 'root') {
    throw new RuntimeException('Dedicated disposable MJOP MariaDB fixture required');
}
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root',
    (string)getenv('MJOP_SCHEMA_CI_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$admin->exec('CREATE DATABASE brebo_office_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db = new PDO($dsn, 'root', (string)getenv('MJOP_SCHEMA_CI_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec("CREATE TABLE office_buildings (
 id BIGINT UNSIGNED NOT NULL PRIMARY KEY, building_name VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT INTO office_buildings VALUES (10,'CI fictief onderhoudsgebouw')");
$assert = static function(bool $truth, string $reason): void {
    if (!$truth) throw new RuntimeException('MJOP_MARIADB: '.$reason);
};
$assert(!OfficeMaintenanceSchema::ready($db), 'maintenance must start uninstalled');
OfficeMaintenanceSchema::migrate($db);
$assert(OfficeMaintenanceSchema::ready($db), 'real database migration applies');
OfficeMaintenanceSchema::migrate($db);
$assert(count(OfficeMaintenanceSchema::COLUMNS) === 3, 'exactly three additive tables');
$expected = [
  'office_maintenance_dossiers'=>'office_buildings',
  'office_maintenance_revisions'=>'office_maintenance_dossiers',
  'office_maintenance_reports'=>'office_maintenance_dossiers',
];
foreach ($expected as $child=>$parent) {
    $q=$db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME=?");
    $q->execute([$child,$parent]);
    $assert((int)$q->fetchColumn() === 1, 'FK from '.$child.' to '.$parent);
}
$db->exec("INSERT INTO office_maintenance_dossiers
 (building_id,revision,payload,created_by_operator_id,updated_by_operator_id)
 VALUES (10,1,'{}',1,1)");
$db->exec("INSERT INTO office_maintenance_revisions
 (building_id,revision,payload,action,actor_operator_id)
 VALUES (10,1,'{}','initial',1)");
$rejected=false;
try {
    $db->exec("INSERT INTO office_maintenance_dossiers
        (building_id,revision,payload,created_by_operator_id,updated_by_operator_id)
        VALUES (999,1,'{}',1,1)");
} catch (PDOException $e) { $rejected=true; }
$assert($rejected, 'foreign key prevents orphan maintenance dossier');
$expectedHash=hash('sha256',implode(";\n",OfficeMaintenanceSchema::statements()));
$q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$q->execute([OfficeMaintenanceSchema::MIGRATION]);
$assert(hash_equals($expectedHash,(string)$q->fetchColumn()),'migration ledger checksum');
$db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64)
    WHERE migration_id='building-maintenance-v1'");
$rejected=false;
try { OfficeMaintenanceSchema::migrate($db); }
catch (RuntimeException $e) { $rejected=str_contains($e->getMessage(),'MAINTENANCE_MIGRATION_CHECKSUM_CHANGED'); }
$assert($rejected,'changed migration checksum must fail closed');
echo "MJOP_MARIADB_SCHEMA_LEDGER_FK=PASS\n";


// The existing disposable MariaDB fixture also exercises the real document registry.
// No changes to the immutable schema migration checksum or runtime installer.
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceRepository.php';
require_once dirname(__DIR__).'/src/Documents/OfficeDocumentRegistry.php';
use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenanceRepository;
use Brebo\Office\Documents\OfficeDocumentRegistry;

$db->exec("ALTER TABLE office_buildings ADD street_address VARCHAR(200) NOT NULL DEFAULT '',
    ADD postal_code VARCHAR(20) NOT NULL DEFAULT '',ADD city VARCHAR(100) NOT NULL DEFAULT '',ADD active INTEGER NOT NULL DEFAULT 1");
$db->exec("INSERT INTO office_buildings (id,building_name) VALUES (20,'CI PDF archiefgebouw')");
foreach([
    'CREATE TABLE office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY,active INTEGER NOT NULL,can_edit_crm INTEGER NOT NULL)',
    'CREATE TABLE office_projects (id BIGINT UNSIGNED PRIMARY KEY)',
    'CREATE TABLE office_project_buildings (project_id BIGINT UNSIGNED NOT NULL,building_id BIGINT UNSIGNED NOT NULL)',
    'CREATE TABLE office_project_memberships (project_id BIGINT UNSIGNED NOT NULL,operator_id BIGINT UNSIGNED NOT NULL,permission VARCHAR(20) NOT NULL)',
] as $statement)$db->exec($statement);
$db->exec("INSERT INTO office_operator_accounts VALUES (1,1,1),(2,1,0),(3,1,0)");
$db->exec("INSERT INTO office_projects VALUES (100),(200)");
$db->exec("INSERT INTO office_project_buildings VALUES (100,10),(200,20)");
$db->exec("INSERT INTO office_project_memberships VALUES (200,1,'manage'),(200,2,'read'),(100,3,'read')");
foreach(OfficeDocumentRegistry::schema() as $statement)$db->exec($statement);

$env=['OFFICE_BASE_PATH','OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED','OFFICE_DOCUMENT_STORAGE_ROOT','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED',
    'OFFICE_MAIL_OUTBOUND_ENABLED','OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED','OFFICE_TEST_BUILDING_REPORT_MAIL_SCHEMA_VERIFIED',
    'OFFICE_TEST_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_VERIFIED','OFFICE_TEST_REPORT_ADMINISTRATION_CODE',
    'OFFICE_TEST_REPORT_APPROVAL_ENABLED','OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED','OFFICE_TEST_BUILDING_REPORT_APPROVAL_SCHEMA_VERIFIED'];
$old=[];foreach($env as $name)$old[$name]=getenv($name);
$root=sys_get_temp_dir().'/mjop-archive-ci-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
    putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=enabled');
    putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root);putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');
    $repo=new OfficeMaintenanceRepository($db);
    $d=OfficeMaintenanceInput::defaults(2027);$d['settings']['horizon']=3;
    $assert($repo->save(1,20,$d,0,'save_settings')===1,'archive fixture revision');
    $report=$repo->issue(1,20,1,'basis');$snapshot=$repo->report(2,20,$report);$archive=$snapshot['pdf_archive'];
    $bytes=$repo->reportPdf(2,20,$report);
    $assert(str_starts_with($bytes,'%PDF-')&&hash('sha256',$bytes)===$archive['sha256']&&strlen($bytes)===$archive['byte_size'],'exact archived PDF retrieved');
    $q=$db->prepare("SELECT COUNT(*) FROM office_document_contexts WHERE document_id=? AND context_type='building' AND context_id='20' AND relation_role='durable'");$q->execute([$archive['document_id']]);
    $assert((int)$q->fetchColumn()===1,'canonical building document registered');
    $assert((int)$db->query("SELECT COUNT(*) FROM office_document_sources WHERE source_system='maintenance_report_pdf'")->fetchColumn()===1,'single immutable source');
    $blocked=false;try{$repo->reportPdf(3,20,$report);}catch(DomainException $e){$blocked=true;}$assert($blocked,'cross-building read rejected');
    $blocked=false;try{$repo->issue(2,20,1,'basis');}catch(DomainException $e){$blocked=true;}$assert($blocked,'reader cannot archive reports');
    putenv('OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=disabled');
    $assert($repo->reportPdf(2,20,$report)===$bytes,'read exact PDF after flag disabled');
    $legacy=$repo->issue(1,20,1,'basis');$assert(!isset($repo->report(2,20,$legacy)['pdf_archive'])&&str_starts_with($repo->reportPdf(2,20,$legacy),'%PDF-'),'historical snapshot-only path preserved');
    putenv('OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=enabled');
    $q=$db->prepare("INSERT INTO office_document_contexts(document_id,context_type,context_id,relation_role) VALUES (?,'building','10','durable')");$q->execute([$archive['document_id']]);
    $blocked=false;try{$repo->reportPdf(2,20,$report);}catch(RuntimeException $e){$blocked=true;}$assert($blocked,'unexpected additional document context fails closed');
    $q=$db->prepare("DELETE FROM office_document_contexts WHERE document_id=? AND context_id='10'");$q->execute([$archive['document_id']]);
    $path=$root.'/originals/'.substr($archive['sha256'],0,2).'/'.$archive['sha256'];
    file_put_contents($path,'altered');$blocked=false;try{$repo->reportPdf(2,20,$report);}catch(RuntimeException $e){$blocked=true;}$assert($blocked,'altered PDF refused, never regenerated');
    file_put_contents($path,$bytes);clearstatcache(true,$path);
    $assert($repo->reportPdf(2,20,$report)===$bytes,'fixture restoration exact');
    $before=(int)$db->query('SELECT COUNT(*) FROM office_maintenance_reports')->fetchColumn();
    $docBefore=(int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn();
    putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root.'/missing');
    $blocked=false;try{$repo->issue(1,20,1,'basis');}catch(RuntimeException $e){$blocked=true;}
    $assert($blocked&&(int)$db->query('SELECT COUNT(*) FROM office_maintenance_reports')->fetchColumn()===$before
        &&(int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn()===$docBefore,'storage failure rolls back report and registry');
    echo "MJOP_MARIADB_IMMUTABLE_PDF_ARCHIVE=PASS\n";

    // Existing central report approval schema, additive context migration,
    // immutable PDF and exact snapshot digest; no additional decision table.
    putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root);
    require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceReportApproval.php';
    $schema=\Brebo\Office\Documents\OfficeReportBuildingApprovalSchema::class;
    $db->exec(file_get_contents(dirname(__DIR__).'/sql/20261207_report_approvals.sql'));
    $db->exec("INSERT INTO office_report_approvals (context_type,context_id,report_id,revision,status,snapshot_hash,submitted_by,submitted_at)
        VALUES ('project','12','CI-PROJECT',1,'submitted',REPEAT('a',64),'1',UTC_TIMESTAMP(6))");
    $assert(!$schema::ready($db),'original project schema does not authorize buildings');
    $schema::migrate($db);$schema::migrate($db);
    $assert($schema::ready($db),'verified migration ledger and extended context constraint');
    $assert((int)$db->query("SELECT COUNT(*) FROM office_report_approvals WHERE context_type='project' AND report_id='CI-PROJECT'")->fetchColumn()===1,'existing project submission unchanged');
    $blocked=false;try{$db->exec("INSERT INTO office_report_approvals(context_type,context_id,report_id,revision,status,snapshot_hash,submitted_by,submitted_at)
        VALUES ('unknown','20','CI-BAD',1,'submitted',REPEAT('a',64),'1',UTC_TIMESTAMP(6))");}catch(PDOException $e){$blocked=true;}
    $assert($blocked,'unknown contexts still refused by SQL');
    $db->exec("CREATE TABLE office_module_permissions (operator_id BIGINT UNSIGNED NOT NULL,module VARCHAR(32) NOT NULL,permission VARCHAR(32) NOT NULL)");
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'reports','read'),(1,'reports','submit'),(1,'reports','review'),
        (2,'reports','read'),(2,'reports','review'),(3,'reports','read'),(3,'reports','review')");
    foreach(array_slice($env,-4) as $flag)putenv($flag.'=enabled');
    $service=new \Brebo\Office\Maintenance\OfficeMaintenanceReportApproval($db);
    $assert($service->available()&&$service->canRead(1,20)&&!$service->canRead(3,20),'central permissions and building membership combined');
    $context=$service->context(1,20,$report,1);
    $assert($context['pdf_hash']===$archive['sha256']&&$context['approval']['status']==='draft'&&$context['permissions']['submit'],'submitter sees exact archive');
    $csrf=bin2hex(random_bytes(32));
    $post=['csrf'=>$csrf,'approval_action'=>'submit','revision'=>'1','snapshot_hash'=>$context['snapshot_hash']];
    $render=static fn(array $data):string=>\Brebo\Office\Maintenance\OfficeMaintenanceReportApproval::render($data,'/office-test/onderhoud?building_id=20','/office-test/onderhoud?report='.$report,$csrf);
    $html=$render($context);
    $assert(str_contains($html,'Exacte PDF openen')&&str_contains($html,$archive['sha256'])&&str_contains($html,'name="snapshot_hash"')&&str_contains($html,'Indienen ter beoordeling'),'review form exposes immutable report digest and PDF');
    $call=static fn(int $actor,array $data,?string $id=null,int $building=20):array=>$service->handle($actor,$building,$id??$report,$data,$csrf);
    $assert($call(1,array_replace($post,['csrf'=>'invalid']))[0]===403,'approval CSRF required');
    $assert($call(1,array_replace($post,['snapshot_hash'=>str_repeat('0',64)]))[0]===409,'unseen snapshot digest refused');
    $assert($call(2,$post)[0]===403,'read-only reviewer may not submit');
    $assert($call(3,$post)[0]===403,'unrelated building reviewer denied');
    $assert($call(1,$post,$legacy)[0]===409,'historical snapshot-only report cannot be submitted');
    $assert($call(1,$post)[0]===200&&$call(1,$post)[0]===409,'central submission recorded once');
    $review=array_replace($post,['approval_action'=>'approve']);
    $assert($call(1,$review)[0]===403,'author cannot approve own report even with review permission');
    $reviewContext=$service->context(2,20,$report,1);
    $assert($reviewContext['permissions']['review']&&!$reviewContext['permissions']['submit']&&str_contains($render($reviewContext),'Goedkeuren'),'independent building reader with review grant sees review action');
    $assert(!str_contains($render($service->context(1,20,$report,1)),'value="approve"'),'self-review control hidden');
    $assert($call(2,array_replace($review,['approval_action'=>'reject']))[0]===400,'rejection requires motivation');
    file_put_contents($path,'altered');clearstatcache(true,$path);
    $assert($call(2,$review)[0]===503,'changed archived PDF blocks review');
    file_put_contents($path,$bytes);clearstatcache(true,$path);
    $approved=$call(2,$review);
    $assert($approved[0]===200&&$approved[1]['status']==='approved'&&$approved[1]['reviewed_by']==='2','independent approval of exact immutable archive');
    $assert($call(2,$review)[0]===409,'second review blocked');
    $assert($repo->reportPdf(2,20,$report)===$bytes,'approval does not regenerate PDF');
    $assert((int)$db->query("SELECT COUNT(*) FROM office_report_approvals WHERE context_type='building' AND status='approved'")->fetchColumn()===1,'existing central decision table holds approval');
    // Same central report number series for existing project and building reports.
    foreach(['20261207_report_numbering.sql','20261207_report_issuances.sql'] as $file){
        foreach(explode(';',file_get_contents(dirname(__DIR__).'/sql/'.$file)) as $sql)if(trim($sql)!=='')$db->exec($sql);
    }
    $is=\Brebo\Office\Documents\OfficeReportBuildingIssuanceSchema::class;
    $registry=new \Brebo\Office\Documents\OfficeReportNumberRegistry($db);
    $year=(int)(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y');
    $db->beginTransaction();$oldNumber=$registry->reserve('CI_REPORT','20','CI-PROJECT',1,'1',$year);
    (new \Brebo\Office\Documents\OfficeReportIssuanceStore($db))->insert('20','CI-PROJECT',1,'CI_REPORT',$oldNumber,99999,str_repeat('a',64),str_repeat('b',64),str_repeat('c',64),'1');
    $db->commit();
    $assert(!$is::ready($db),'original project-only issuance schema not ready for buildings');
    $is::migrate($db);$is::migrate($db);$assert($is::ready($db),'central receipt extension idempotent and verified');
    $assert((string)$db->query("SELECT report_number FROM office_report_issuances WHERE project_id='20' AND building_id IS NULL")->fetchColumn()===$oldNumber,'existing project issue and number preserved');
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'reports','issue'),(3,'reports','issue')");
    $issue=array_replace($post,['approval_action'=>'issue']);
    $assert($call(1,$issue)[0]===404,'building issuance disabled by default');
    foreach(['OFFICE_TEST_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED','OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
    putenv('OFFICE_TEST_REPORT_ADMINISTRATION_CODE=CI_REPORT');
    $issueContext=$service->context(1,20,$report,1);
    $assert($issueContext['permissions']['issue']&&$issueContext['permissions']['issuance_enabled']&&str_contains($render($issueContext),'Definitief uitgeven'),'approved exact report eligible for central issuance');
    $assert($call(1,array_replace($issue,['csrf'=>'invalid']))[0]===403,'issuance CSRF required');
    $assert($call(2,$issue)[0]===403&&$call(3,$issue)[0]===403,'read-only and unrelated operators cannot issue');
    $assert($call(1,array_replace($issue,['snapshot_hash'=>str_repeat('0',64)]))[0]===409,'wrong snapshot blocked at issue');
    $unapproved=$repo->issue(1,20,1,'basis');
    $assert($call(1,array_replace($issue,['snapshot_hash'=>$service->context(1,20,$unapproved,1)['snapshot_hash']]),$unapproved)[0]===409,'unapproved version cannot issue');
    file_put_contents($path,'altered');clearstatcache(true,$path);
    $assert($call(1,$issue)[0]===503,'corrupted PDF cannot issue');
    file_put_contents($path,$bytes);clearstatcache(true,$path);
    $countDocs=(int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn();
    $issued=$call(1,$issue);
    $assert($issued[0]===200&&$issued[1]['report_number']===sprintf('R%04d-000002',$year),'shared central sequence used once');
    $assert((int)$issued[1]['document_id']===$archive['document_id']&&$issued[1]['pdf_hash']===$archive['sha256']
        &&(int)$issued[1]['building_id']===20&&$issued[1]['project_id']==='','exact archived PDF and explicit building ownership');
    $assert($call(1,$issue)===$issued,'idempotent issuance retry returns same receipt');
    $assert($repo->reportPdf(2,20,$report)===$bytes&&(int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn()===$countDocs,'no regeneration or duplicate document');
    $issuedContext=$service->context(2,20,$report,1);
    $assert($issuedContext['approval']['status']==='issued'&&str_contains($render($issuedContext),$issued[1]['report_number'])
        &&!str_contains($render($issuedContext),'value="issue"'),'issued report number and no duplicate issue action');
    $db->beginTransaction();$nextNumber=$registry->reserve('CI_REPORT','20','CI-PROJECT-2',1,'1',$year);$db->commit();
    $assert($nextNumber===sprintf('R%04d-000003',$year),'project sequence remains shared after building issuance');
    $q=$db->prepare("UPDATE office_report_issuances SET pdf_hash=? WHERE project_id='' AND building_id=20 AND report_id=?");
    $q->execute([str_repeat('0',64),$report]);
    $assert($call(1,$issue)[0]===409,'altered receipt cannot be reused');
    $q->execute([$archive['sha256'],$report]);
    putenv('OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED=disabled');
    $assert($call(1,$issue)[0]===404&&$service->context(2,20,$report,1)['approval']['status']==='issued','write gate independent of historical issue status');
    putenv('OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED=enabled');
    $db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64) WHERE migration_id='".$is::ID."'");
    $assert(!$is::ready($db)&&$call(1,$issue)[0]===404,'schema ledger corruption blocks issuance');
    $blocked=false;try{$is::migrate($db);}catch(RuntimeException $e){$blocked=str_contains($e->getMessage(),'CHECKSUM_CHANGED');}
    $assert($blocked,'changed issuance migration checksum fails closed');
    // Restore only the disposable fixture ledger to exercise the remainder.
    $db->exec("DELETE FROM office_development_migrations WHERE migration_id='".$is::ID."'");
    $is::migrate($db);
    echo "MJOP_MARIADB_CENTRAL_BUILDING_ISSUANCE=PASS\n";

    // Disposable mail ACL and the real existing central outbound ledger.
    $db->exec("CREATE TABLE office_mail_mailboxes(id BIGINT UNSIGNED PRIMARY KEY,address VARCHAR(254),label VARCHAR(100),
        mailbox_type VARCHAR(20),owner_operator_id BIGINT UNSIGNED NULL,active INTEGER NOT NULL)");
    $db->exec("CREATE TABLE office_mail_mailbox_access(mailbox_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED,can_send INTEGER)");
    $db->exec("INSERT INTO office_mail_mailboxes VALUES (11,'office@example.test','Persoonlijk','personal',1,1),
        (12,'restricted@example.test','Afgeschermd','functional',NULL,1),(13,'shared@example.test','Gedeeld','functional',NULL,1)");
    $db->exec("INSERT INTO office_mail_mailbox_access VALUES (12,1,0),(13,1,1)");
    $db->exec(file_get_contents(dirname(__DIR__).'/sql/office_mail_outbound_deliveries.sql'));
    $mailSchema=\Brebo\Office\Mail\OfficeMailBuildingReportEvidence::class;
    $assert(!$mailSchema::ready($db),'mail attachment schema absent');
    $mailSchema::migrate($db);$mailSchema::migrate($db);
    $assert($mailSchema::ready($db),'mail evidence schema verified');
    $mailService=new \Brebo\Office\Maintenance\OfficeMaintenanceReportMail($db);
    $mailPost=array_replace($issue,['approval_action'=>'send_report','mailbox_id'=>'11','recipient'=>'client@example.test',
        'confirm_recipient'=>'client@example.test','subject'=>'CI rapport','body_text'=>'CI begeleidende tekst',
        'confirm_send'=>'1','pdf_hash'=>$archive['sha256']]);
    $transportCalls=0;$captured=null;
    $fake=static function(array $message)use(&$transportCalls,&$captured,$db,$archive,$issued,$bytes,$assert):string{
        ++$transportCalls;$captured=$message;
        $assert(!$db->inTransaction(),'no transaction held during mail transport');
        $row=$db->query("SELECT m.status,e.document_id,e.pdf_hash FROM office_mail_outbound_deliveries m
            JOIN office_mail_building_report_evidence e ON e.mail_delivery_id=m.id ORDER BY m.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $assert($row['status']==='reserved'&&(int)$row['document_id']===$archive['document_id']&&$row['pdf_hash']===$archive['sha256'],'attachment binding durable before transport');
        $assert($message['report_pdf']['bytes']===$bytes&&$message['report_pdf']['filename']===$issued[1]['report_number'].'.pdf'
            &&$message['report_pdf']['sha256']===$archive['sha256']&&!isset($message['quotation_pdf']),'transport receives exact immutable issued PDF');
        return 'ci:report-accepted';
    };
    $send=static fn(int $actor,array $data,?string $id=null,int $building=20,?callable $transport=null):array=>
        $mailService->handle($actor,$building,$id??$report,$data,$csrf,$transport??$fake);
    putenv('OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED=disabled');
    $assert($send(1,$mailPost)[0]===404&&$transportCalls===0,'report mail default disabled');
    foreach(['OFFICE_MAIL_OUTBOUND_ENABLED','OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED','OFFICE_TEST_BUILDING_REPORT_MAIL_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
    $mailContext=$service->context(1,20,$report,1);
    $assert($mailContext['mail']['enabled']&&array_column($mailContext['mail']['mailboxes'],'id')!==[]
        &&!in_array(12,array_map('intval',array_column($mailContext['mail']['mailboxes'],'id')),true),'only send-authorized mailboxes');
    $assert(str_contains($render($mailContext),'Rapport verzenden')&&str_contains($render($mailContext),'name="confirm_recipient"'),'explicit recipient and confirmation form');
    $assert(!str_contains($render($service->context(2,20,$report,1)),'name="confirm_send"'),'building reader has no send action');
    $assert($send(1,array_replace($mailPost,['csrf'=>'bad']))[0]===403,'mail CSRF required');
    $assert($send(1,array_replace($mailPost,['confirm_send'=>'0']))[0]===400,'send confirmation required');
    $assert($send(1,array_replace($mailPost,['confirm_recipient'=>'other@example.test']))[0]===400,'recipient confirmation mismatch');
    $assert($send(2,$mailPost)[0]===403&&$send(3,$mailPost)[0]===403,'report issue and building access required');
    $assert($send(1,array_replace($mailPost,['mailbox_id'=>'12']))[0]===403,'mailbox read grant is insufficient');
    $assert($send(1,array_replace($mailPost,['pdf_hash'=>str_repeat('0',64)]))[0]===409,'wrong PDF digest blocked');
    $assert($send(1,array_replace($mailPost,['snapshot_hash'=>str_repeat('0',64)]))[0]===409,'wrong approved snapshot blocked');
    $unapprovedPost=array_replace($mailPost,['snapshot_hash'=>$service->context(1,20,$unapproved,1)['snapshot_hash'],
        'pdf_hash'=>$service->context(1,20,$unapproved,1)['pdf_hash']]);
    $assert($send(1,$unapprovedPost,$unapproved)[0]===409,'unissued report cannot send');
    $assert($transportCalls===0&&(int)$db->query('SELECT COUNT(*) FROM office_mail_outbound_deliveries')->fetchColumn()===0,'no delivery reserved for denied preflight');
    $sent=$send(1,$mailPost);
    $assert($sent[0]===200&&$sent[1]['status']==='accepted'&&$transportCalls===1&&$captured['to']==='client@example.test','single simulated transport acceptance');
    $assert($send(1,array_replace($mailPost,['recipient'=>'CLIENT@example.test','subject'=>'Other subject']))[0]===409&&$transportCalls===1,'same report and normalized recipient never sent twice');
    $history=$service->context(1,20,$report,1)['mail']['history'];
    $assert(count($history)===1&&$history[0]['status']==='accepted'&&$history[0]['transport_reference']==='ci:report-accepted','central accepted receipt visible in dossier');
    $assert(!str_contains($render($service->context(2,20,$report,1)),'client@example.test'),'unauthorized reader cannot see recipient');
    $other=array_replace($mailPost,['recipient'=>'second@example.test','confirm_recipient'=>'second@example.test']);
    $uncertain=static function(array $message)use(&$transportCalls):string{++$transportCalls;throw new RuntimeException('simulated missing acknowledgement');};
    $assert($send(1,$other,null,20,$uncertain)[0]===503&&$transportCalls===2,'unknown transport outcome');
    $assert($send(1,$other)[0]===409&&$transportCalls===2,'unknown outcome never retried');
    $history=$service->context(1,20,$report,1)['mail']['history'];
    $assert(count($history)===2&&$history[0]['status']==='unknown'&&$history[1]['status']==='accepted','unknown and accepted states distinct');
    putenv('OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED=disabled');
    $assert(!$service->context(1,20,$report,1)['mail']['enabled']&&count($service->context(1,20,$report,1)['mail']['history'])===2,'history remains visible with write gate disabled');
    putenv('OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED=enabled');
    $db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64) WHERE migration_id='".$mailSchema::ID."'");
    $assert(!$mailSchema::ready($db)&&$send(1,$mailPost)[0]===404,'altered mail schema ledger disables dispatch');
    $db->exec("DELETE FROM office_development_migrations WHERE migration_id='".$mailSchema::ID."'");
    $mailSchema::migrate($db);
    echo "MJOP_MARIADB_ISSUED_REPORT_MAIL=PASS\n";

    $rejectedReport=$repo->issue(1,20,1,'basis');
    $rejectPost=array_replace($post,['snapshot_hash'=>$service->context(1,20,$rejectedReport,1)['snapshot_hash']]);
    $assert($call(1,$rejectPost,$rejectedReport)[0]===200,'new immutable report submitted separately');
    $assert($call(2,array_replace($rejectPost,['approval_action'=>'reject','comment'=>'Nieuwe inspectie nodig']),$rejectedReport)[0]===200,'reasoned independent rejection');
    $staleReport=$repo->issue(1,20,1,'basis');
    $stalePost=array_replace($post,['snapshot_hash'=>$service->context(1,20,$staleReport,1)['snapshot_hash']]);
    $assert($call(1,$stalePost,$staleReport)[0]===200,'submission before dossier update');
    $assert($repo->save(1,20,$d,1,'save_settings')===2,'new dossier revision');
    $assert($call(2,array_replace($stalePost,['approval_action'=>'approve']),$staleReport)[0]===409,'stale dossier revision cannot be newly approved');
    $assert(!$service->context(2,20,$report,1)['current'],'prior approval retained only as historical');
    $assert($call(1,$issue)[0]===409&&$service->context(2,20,$report,1)['approval']['status']==='issued','historical issuance stays readable, new issue blocked after source change');
    $assert($send(1,array_replace($mailPost,['recipient'=>'third@example.test','confirm_recipient'=>'third@example.test']))[0]===409
        &&$transportCalls===2&&!$service->context(1,20,$report,1)['mail']['enabled'],'changed dossier blocks new dispatch; historical receipts retained');
    putenv('OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED=disabled');
    $assert($call(2,$review)[0]===404&&!$service->available(),'building gate independently disabled');
    putenv('OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED=enabled');
    $db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64) WHERE migration_id='".$schema::ID."'");
    $assert(!$service->available()&&$call(2,$review)[0]===404,'altered schema ledger disables approval');
    $blocked=false;try{$schema::migrate($db);}catch(RuntimeException $e){$blocked=str_contains($e->getMessage(),'CHECKSUM_CHANGED');}
    $assert($blocked,'changed migration checksum fails closed');
    $assert(!$db->inTransaction(),'no approval transaction left open');
    echo "MJOP_MARIADB_CENTRAL_BUILDING_APPROVAL=PASS\n";
}finally{
    foreach($old as $name=>$value)putenv($value===false?$name:$name.'='.$value);
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($items as $item){if($item->isDir())rmdir($item->getPathname());else unlink($item->getPathname());}rmdir($root);
}
