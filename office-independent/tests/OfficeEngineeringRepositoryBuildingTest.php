<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringMemoRepository.php';

use Brebo\Office\Engineering\OfficeEngineeringReview;
use Brebo\Office\Engineering\OfficeEngineeringMemoRepository;

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('pdo_sqlite is required for engineering repository contract test');
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_engineering_memos (
 id INTEGER PRIMARY KEY AUTOINCREMENT, deal_id INTEGER, project_id INTEGER, building_id INTEGER NOT NULL,
 revision INTEGER, status TEXT, created_by TEXT, recipient TEXT, reviewer_operator_id TEXT, document_sha256 TEXT, delivery_reference TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE office_engineering_questions (
 id INTEGER PRIMARY KEY AUTOINCREMENT, memo_id INTEGER, discipline TEXT, building_part_ref TEXT,
 question TEXT, source_ref TEXT, status TEXT)');
$db->exec('CREATE TABLE office_engineering_events (
 id INTEGER PRIMARY KEY AUTOINCREMENT, memo_id INTEGER, event_type TEXT,
 actor_operator_id TEXT, payload_json TEXT)');
$db->exec('CREATE TABLE office_buildings (id INTEGER PRIMARY KEY)');
$db->exec('INSERT INTO office_buildings (id) VALUES (8)');
$repo = new OfficeEngineeringMemoRepository($db);
$memo = OfficeEngineeringReview::draft(['deal_id'=>10,'building_id'=>8], [
 ['discipline'=>'glas','question'=>'Welke glasopbouw?','source_ref'=>'plan:A','building_part_id'=>'K1'],
]);
try {
 $invalid = $memo;
 $invalid['building_id'] = 999999;
 $repo->createDraft($invalid, 'operator-1');
 throw new LogicException('Nonexistent Office building accepted');
} catch (RuntimeException $expected) {
 if ($expected instanceof LogicException) throw $expected;
}
$id=$repo->createDraft($memo,'operator-1');
if ($id<1) throw new RuntimeException('No engineering memo created');
if (count($repo->listForBuilding(8))!==1 || count($repo->listForBuilding(9))!==0) {
 throw new RuntimeException('Building history isolation failed');
}
if (count($repo->listForDealAndBuilding(10,8))!==1
    || count($repo->listForDealAndBuilding(11,8))!==0) {
 throw new RuntimeException('Deal and building isolation failed');
}
if (count($repo->find($id)['questions'])!==1) throw new RuntimeException('Question not persisted');
foreach ([['operator-2',8],['operator-1',9]] as [$actor,$building]) {
 try {
  $repo->submitForReview($id,$building,$actor);
  throw new LogicException('Unauthorized review submission accepted');
 } catch (RuntimeException $expected) {
  if ($expected instanceof LogicException) throw $expected;
 }
}
$repo->submitForReview($id,8,'operator-1');
if ($repo->find($id)['status']!=='review') throw new RuntimeException('Review transition not persisted');
try {
 $repo->submitForReview($id,8,'operator-1');
 throw new LogicException('Duplicate review submission accepted');
} catch (RuntimeException $expected) {
 if ($expected instanceof LogicException) throw $expected;
}
if ((int)$db->query("SELECT COUNT(*) FROM office_engineering_events")->fetchColumn()!==2) {
 throw new RuntimeException('Review transition event not recorded exactly once');
}
$hash=hash('sha256','reviewed immutable engineering document');
foreach ([['operator-1',true,8],['operator-2',false,8],['operator-2',true,9]] as [$actor,$allowed,$building]) {
 try {
  $repo->authorizeReview($id,$building,$actor,'engineer@example.test',$hash,$allowed);
  throw new LogicException('Unauthorized review approval accepted');
 } catch (RuntimeException $expected) {
  if ($expected instanceof LogicException) throw $expected;
 }
}
$repo->authorizeReview($id,8,'operator-2','engineer@example.test',$hash,true);
$approved=$repo->find($id);
if ($approved['status']!=='authorized' || $approved['document_sha256']!==$hash
    || $approved['reviewer_operator_id']!=='operator-2') {
 throw new RuntimeException('Review authorization not persisted');
}
try {
 $repo->authorizeReview($id,8,'operator-3','engineer@example.test',$hash,true);
 throw new LogicException('Duplicate approval accepted');
} catch (RuntimeException $expected) {
 if ($expected instanceof LogicException) throw $expected;
}
if ((int)$db->query("SELECT COUNT(*) FROM office_engineering_events")->fetchColumn()!==3) {
 throw new RuntimeException('Authorization event count mismatch');
}
try {
 $repo->recordDispatchReceipt($id,8,hash('sha256','tampered'),'office-mail:1','operator-2');
 throw new LogicException('Wrong document hash accepted');
} catch (RuntimeException $expected) {
 if ($expected instanceof LogicException) throw $expected;
}
$repo->recordDispatchReceipt($id,8,$hash,'office-mail:1','operator-2');
if ($repo->find($id)['status']!=='sent' || $repo->find($id)['delivery_reference']!=='office-mail:1') {
 throw new RuntimeException('Dispatch receipt not persisted');
}
try {
 $repo->recordDispatchReceipt($id,8,$hash,'office-mail:2','operator-2');
 throw new LogicException('Duplicate dispatch receipt accepted');
} catch (RuntimeException $expected) {
 if ($expected instanceof LogicException) throw $expected;
}
if ((int)$db->query("SELECT COUNT(*) FROM office_engineering_events")->fetchColumn()!==4) {
 throw new RuntimeException('Dispatch event count mismatch');
}


try {
 $repo->createDraft(['status'=>'draft','building_id'=>null,'questions'=>[['discipline'=>'glas']]],'operator-1');
 throw new RuntimeException('Missing building accepted');
} catch (RuntimeException $e) {
 if ($e->getMessage()!=='Engineeringconcept vereist een bestaand gebouw') throw $e;
}
echo "Engineering repository building isolation PASS\n";
