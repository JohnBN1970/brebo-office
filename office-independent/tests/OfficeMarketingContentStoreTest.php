<?php
declare(strict_types=1);

use Brebo\Office\Marketing\OfficeMarketingAccess;
use Brebo\Office\Marketing\OfficeMarketingAvailability;
use Brebo\Office\Marketing\OfficeMarketingContentDraft;
use Brebo\Office\Marketing\OfficeMarketingContentStore;

foreach (['OfficeMarketingAccess','OfficeMarketingAvailability','OfficeMarketingContentDraft','OfficeMarketingContentStore'] as $name) require_once __DIR__.'/../src/Marketing/'.$name.'.php';
$dsn = getenv('OFFICE_MARKETING_CONTENT_TEST_DSN');
$mysql = is_string($dsn) && $dsn !== '';
if ($mysql && $dsn !== 'mysql:host=127.0.0.1;port=3307;dbname=office_marketing_content_ci;charset=utf8mb4') throw new RuntimeException('Unsafe marketing test database');
$db = new PDO($mysql ? $dsn : 'sqlite::memory:', $mysql ? 'marketing_ci' : null, $mysql ? 'marketing_ci' : null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach (['office_marketing_content_revisions','office_module_permissions','office_project_memberships','office_projects','office_operator_accounts'] as $table) $db->exec('DROP TABLE IF EXISTS '.$table);
$db->exec('CREATE TABLE office_operator_accounts (id VARCHAR(32) PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)');
$db->exec('CREATE TABLE office_module_permissions (operator_id VARCHAR(32),module VARCHAR(32),permission VARCHAR(32),PRIMARY KEY(operator_id,module,permission))');
$db->exec('CREATE TABLE office_projects (id INTEGER PRIMARY KEY,code VARCHAR(32),title VARCHAR(255))');
$db->exec('CREATE TABLE office_project_memberships (project_id INTEGER,operator_id VARCHAR(32),permission VARCHAR(32))');
$db->exec("INSERT INTO office_operator_accounts VALUES ('7',1,1),('8',1,0),('9',1,1),('10',1,1)");
$db->exec("INSERT INTO office_projects VALUES (1,'FICTIONAL-1','Fictief project'),(2,'FICTIONAL-2','Afgeschermd project')");
$db->exec("INSERT INTO office_project_memberships VALUES (1,'7','manage'),(1,'8','read')");
$db->exec("INSERT INTO office_module_permissions VALUES ('7','marketing','read'),('7','marketing','edit'),('7','marketing','review'),('7','marketing','ai'),('8','marketing','read'),('8','marketing','review'),('10','marketing','edit')");
if ($mysql) {
    $db->exec('CREATE TABLE IF NOT EXISTS office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64),applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
    $db->exec("DELETE FROM office_development_migrations WHERE migration_id='marketing-content-revisions-v1'");
    require_once __DIR__.'/../../scripts/deployment/office_test_marketing_content_migration.php';
    officeTestMigrateMarketingContent($db, realpath(__DIR__.'/..'));
    officeTestMigrateMarketingContent($db, realpath(__DIR__.'/..'));
}
else $db->exec('CREATE TABLE office_marketing_content_revisions (content_id TEXT,revision INTEGER,actor_id TEXT,content_author_id TEXT,project_id INTEGER,action TEXT,state TEXT,draft_json TEXT,content_hash TEXT,reviewed_revision INTEGER,approved_by TEXT,note TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(content_id,revision))');
foreach (['OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$access = new OfficeMarketingAccess($db);
$store = new OfficeMarketingContentStore($db, $access->allows(...));
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$throws = static function (callable $call, string $message) use ($expect): void {
    try { $call(); } catch (Throwable $error) { $expect($error->getMessage() === $message, 'Wrong exception: '.$error->getMessage()); return; }
    throw new RuntimeException('Expected exception: '.$message);
};
$expect($access->allows('7','edit',1), 'Current Marketing editor lost project access');
$expect(!$access->allows('9','edit') && !$access->allows('10','edit'), 'CRM write or edit without read escalated to Marketing');
$expect(!$access->allows('7','edit',2), 'Marketing grant bypassed project membership');
$id = str_repeat('a',32);
$draft = OfficeMarketingContentDraft::validate(['title'=>'Fictieve gevelreferentie','project_id'=>1]);
$saved = $store->save('7',$id,0,$draft);
$expect($saved['revision'] === 1 && $saved['state'] === 'draft', 'Draft creation failed');
$throws(fn()=>$store->transition('7',$id,1,'submit'), 'marketing_review_incomplete');
$draft = OfficeMarketingContentDraft::validate($draft + []);
$draft['source_facts']='Fictief project met gevelonderhoud. Alle tekst is een test.';
$draft['source_reference']='Fictief goedgekeurd projectdossier';
$draft['body']='Fictieve toelichting op het uitgevoerde gevelonderhoud.';
$draft['audience']='VvE-bestuur'; $draft['goal']='Vraag een opname aan';
$draft['seo_title']='Fictief gevelonderhoud'; $draft['meta_description']='Fictief voorbeeld van gevelonderhoud en advies.';
$draft['landing_url']='https://brebobv.nl/'; $draft['cta']='Vraag een opname aan';
$saved = $store->save('7',$id,1,$draft);
$expect($saved['revision'] === 2, 'Edited revision missing');
$throws(fn()=>$store->save('7',$id,1,$draft), 'marketing_revision_conflict');
$review = $store->transition('7',$id,2,'submit');
$expect($review['state'] === 'review', 'Submission missing');
$throws(fn()=>$store->save('7',$id,3,$draft), 'marketing_content_locked');
$throws(fn()=>$store->transition('7',$id,3,'approve'), 'marketing_self_review_denied');
$approved = $store->transition('8',$id,3,'approve');
$expect($approved['state'] === 'approved' && $approved['approved_by'] === '8' && $approved['reviewed_revision'] === 3
    && $approved['content_hash'] === $review['content_hash'], 'Approval does not bind to reviewed content');
$draft['body'] .= ' Een gewijzigde tekst moet opnieuw worden beoordeeld.';
$saved = $store->save('7',$id,4,$draft);
$expect($saved['state'] === 'draft' && $saved['approved_by'] === null && $saved['reviewed_revision'] === null
    && $saved['content_hash'] !== $approved['content_hash'], 'Editing retained approval');
$history = $store->history('7',$id);
$expect(count($history) === 5 && $history[1]['state'] === 'approved' && $history[1]['content_hash'] === $approved['content_hash'], 'Immutable history lost approval proof');
$throws(fn()=>$store->transition('8',$id,3,'approve'), 'marketing_revision_conflict');
$throws(fn()=>$store->save('8',str_repeat('b',32),0,$draft), 'marketing_access_denied');
$throws(fn()=>$store->read('9',$id), 'marketing_access_denied');
$draft['project_id']=2;
$throws(fn()=>$store->save('7',$id,5,$draft), 'marketing_access_denied');
$db->exec("DELETE FROM office_project_memberships WHERE operator_id='8'");
$expect($store->catalogue('8')['items'] === [], 'Catalogue disclosed a revoked project');
$throws(fn()=>$store->read('8',$id), 'marketing_access_denied');
$draft['project_id']=1;
$review = $store->transition('7',$id,5,'submit');
$db->exec("INSERT INTO office_project_memberships VALUES (1,'8','read')");
$throws(fn()=>$store->transition('8',$id,6,'return'), 'marketing_review_note_required');
$returned = $store->transition('8',$id,6,'return','Fictieve bronverwijzing aanvullen');
$expect($returned['state'] === 'draft' && $returned['note'] !== '', 'Review return not retained');
$archived = $store->transition('7',$id,7,'archive');
$expect($archived['state'] === 'archived' && count($store->catalogue('7')['items']) === 1, 'Archive lost history');
$throws(fn()=>$store->save('7',$id,8,$draft), 'marketing_content_locked');
$db->exec("UPDATE office_operator_accounts SET active=0 WHERE id='7'");
$throws(fn()=>$store->read('7',$id), 'marketing_access_denied');
$db->exec("UPDATE office_operator_accounts SET active=1 WHERE id='7'");
// A busy, inaccessible project must not push an older accessible concept out
// of the bounded catalogue before authorization is applied.
$privateDraft = $draft;
$privateDraft['project_id'] = 2;
$privateJson = json_encode($privateDraft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$insert = $db->prepare("INSERT INTO office_marketing_content_revisions (content_id,revision,actor_id,content_author_id,project_id,action,state,draft_json,content_hash,note,created_at) VALUES (?,1,'9','9',2,'created','draft',?,?,'','2030-01-01 00:00:00')");
for ($i=1;$i<=201;$i++) $insert->execute([str_pad(dechex($i),32,'0',STR_PAD_LEFT),$privateJson,hash('sha256',$privateJson)]);
$catalogue = $store->catalogue('7');
$expect(count($catalogue['items']) === 1 && $catalogue['items'][0]['content_id'] === $id && !$catalogue['limited'], 'Project authorization was applied after catalogue limit');
$db->exec("UPDATE office_marketing_content_revisions SET draft_json='{}' WHERE content_id='".$id."' AND revision=8");
$throws(fn()=>$store->read('7',$id), 'marketing_content_integrity');
$planId=str_repeat('c',32);
$plan=OfficeMarketingContentDraft::validate(['content_type'=>'annual_plan','title'=>'Fictief plan','plan_brand'=>'Testmerk','plan_year'=>'2030']);
$store->save('7',$planId,0,$plan);
$throws(fn()=>$store->save('7',$planId,1,OfficeMarketingContentDraft::validate(['title'=>'Openbare tekst'])), 'marketing_private_plan_type_locked');
$throws(fn()=>$store->read('9',$planId), 'marketing_access_denied');
$throws(fn()=>$store->transition('7',$planId,1,'submit'), 'marketing_review_incomplete');
// Public drafts must not crowd the private year-plan catalogue out of its bounded list.
for($i=1000;$i<=1201;$i++) {
    $id=str_pad(dechex($i),32,'0',STR_PAD_LEFT);
    $public=OfficeMarketingContentDraft::validate(['title'=>'Fictieve openbare tekst']);
    $json=json_encode($public,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $statement=$db->prepare("INSERT INTO office_marketing_content_revisions(content_id,revision,actor_id,content_author_id,action,state,draft_json,content_hash,note,created_at) VALUES (?,1,'7','7','created','draft',?,?,'','2031-01-01 00:00:00')");
    $statement->execute([$id,$json,hash('sha256',$json)]);
}
$plans=$store->catalogue('7','plan');
$expect(count($plans['items'])===1 && $plans['items'][0]['content_id']===$planId && !$plans['limited'],'Public content crowded private plans out of catalogue');
$expect(!in_array($planId,array_column($store->catalogue('7','public')['items'],'content_id'),true),'Private plan entered public catalogue');
echo 'MARKETING_CONTENT_STORE='.($mysql ? 'MYSQL' : 'SQLITE').":PASS\n";
