<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringMemoRepository.php';
require_once __DIR__.'/../src/Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringAnswerApprovalController.php';

use Brebo\Office\Engineering\OfficeEngineeringReview;
use Brebo\Office\Engineering\OfficeEngineeringMemoRepository;

$dsn = getenv('ENGINEERING_TEST_DSN');
if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
    throw new RuntimeException('An isolated MySQL/MariaDB DSN is required');
}
$db = new PDO($dsn, getenv('ENGINEERING_TEST_USER') ?: '', getenv('ENGINEERING_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($database !== 'engineering_ci') throw new RuntimeException('Refusing to test outside engineering_ci');
$db->exec('CREATE TABLE office_buildings (id BIGINT UNSIGNED PRIMARY KEY)');
$db->exec('INSERT INTO office_buildings (id) VALUES (8)');
$repo = new OfficeEngineeringMemoRepository($db);
$memo = OfficeEngineeringReview::draft(['deal_id'=>10,'building_id'=>8], [
    ['discipline'=>'glas','question'=>'Welke glasopbouw?','source_ref'=>'plan:A','building_part_id'=>'K1'],
]);
$id = $repo->createDraft($memo, 'engineering-ci');
if ($id < 1 || count($repo->find($id)['questions']) !== 1) throw new RuntimeException('Draft persistence failed');
if (count($repo->listForBuilding(8)) !== 1 || count($repo->listForBuilding(9)) !== 0
    || count($repo->listForDealAndBuilding(10,8)) !== 1
    || count($repo->listForDealAndBuilding(11,8)) !== 0) {
    throw new RuntimeException('Building/Deal isolation failed');
}
try {
    $db->exec("INSERT INTO office_engineering_memos (deal_id,revision,status,created_by) VALUES (10,1,'draft','ci')");
    throw new RuntimeException('Database accepted memo without building');
} catch (PDOException $expected) {
    if ($expected->getCode() === '00000') throw $expected;
}
try {
    $repo->createDraft([
        'deal_id'=>10, 'building_id'=>8, 'revision'=>1, 'status'=>'draft',
        'questions'=>[
            ['discipline'=>'glas','question'=>'Rollback check','source_ref'=>'plan:B'],
            ['discipline'=>'invalid','question'=>'Must fail','source_ref'=>'plan:C'],
        ],
    ], 'engineering-ci');
    throw new RuntimeException('Invalid discipline accepted');
} catch (RuntimeException $expected) {
    if ($expected->getMessage() !== 'Ongeldige technische vraag') throw $expected;
}
if ((int)$db->query('SELECT COUNT(*) FROM office_engineering_questions')->fetchColumn() !== 1
    || (int)$db->query('SELECT COUNT(*) FROM office_engineering_events')->fetchColumn() !== 1) {
    throw new RuntimeException('Transaction rollback left orphaned questions or events');
}
$count=(int)$db->query('SELECT COUNT(*) FROM office_engineering_memos')->fetchColumn();
if ($count !== 1) throw new RuntimeException('Unexpected additional engineering memo');
$repo->submitForReview($id,8,'engineering-ci');
$hash=hash('sha256','immutable memo content');
$repo->authorizeReview($id,8,'engineering-reviewer','engineer@example.test',$hash,true);
$repo->recordDispatchReceipt($id,8,$hash,'office-mail:ci-1','engineering-reviewer');
$questionId=(int)$db->query('SELECT id FROM office_engineering_questions LIMIT 1')->fetchColumn();
$repo->recordQuestionAnswer($id,$questionId,8,'Glasopbouw volgens leverancier','reply:ci-1','101');
if ($repo->find($id)['status']!=='answered'
    || $repo->find($id)['questions'][0]['status']!=='answered_pending_review') {
    throw new RuntimeException('Sourced engineering answer not persisted');
}
try {
    $repo->recordQuestionAnswer($id,$questionId,8,'Duplicate','reply:ci-2','engineering-ci');
    throw new LogicException('Duplicate engineering answer accepted');
} catch (RuntimeException $expected) {
    if ($expected instanceof LogicException) throw $expected;
}
if ((int)$db->query("SELECT COUNT(*) FROM office_engineering_events WHERE event_type='answer_recorded'")->fetchColumn()!==1) {
    throw new RuntimeException('Engineering answer audit event missing or duplicated');
}
// Simulate three authenticated Office identities against native project rights.
$db->exec("CREATE TABLE office_projects (id INT PRIMARY KEY)");
$db->exec("CREATE TABLE office_operator_accounts (id INT PRIMARY KEY, active TINYINT NOT NULL)");
$db->exec("CREATE TABLE office_project_memberships (project_id INT NOT NULL, operator_id INT NOT NULL, permission VARCHAR(16) NOT NULL)");
$db->exec("CREATE TABLE office_project_buildings (project_id INT NOT NULL, building_id INT NOT NULL)");
$db->exec("INSERT INTO office_projects VALUES (77)");
$db->exec("INSERT INTO office_operator_accounts VALUES (101,1),(202,1),(303,1),(404,0)");
$db->exec("INSERT INTO office_project_memberships VALUES (77,101,'manage'),(77,202,'manage'),(77,303,'read'),(77,404,'manage')");
$db->exec("INSERT INTO office_project_buildings VALUES (77,8)");
$db->prepare('UPDATE office_engineering_memos SET project_id=77 WHERE id=?')->execute([$id]);
$access = new \Brebo\Office\Project\OfficeNativeProjectAccess($db);
$approveAs = static function (int $operatorId, int $buildingId = 8) use ($db,$access,$id,$questionId): void {
    \Brebo\Office\Engineering\OfficeEngineeringAnswerApprovalController::approve(
        $db,$access,$operatorId,77,$id,$questionId,$buildingId
    );
};
foreach ([101,303,404] as $deniedOperator) {
    try {
        $approveAs($deniedOperator);
        throw new LogicException('Office session permission/self approval accepted');
    } catch (RuntimeException $expected) {
        if ($expected instanceof LogicException) throw $expected;
    }
}
try {
    $approveAs(202,9);
    throw new LogicException('Cross-building Office approval accepted');
} catch (RuntimeException $expected) {
    if ($expected instanceof LogicException) throw $expected;
}
try {
    \Brebo\Office\Engineering\OfficeEngineeringAnswerApprovalController::approve(
        $db,$access,202,78,$id,$questionId,8
    );
    throw new LogicException('Wrong-project Office approval accepted');
} catch (RuntimeException $expected) {
    if ($expected instanceof LogicException) throw $expected;
}
if ($repo->find($id)['questions'][0]['status'] !== 'answered_pending_review') {
    throw new RuntimeException('Denied Office sessions changed answer status');
}
// Two distinct Office actors: the answer author must never approve their own answer.
try {
    $repo->approveQuestionAnswer($id, $questionId, 8, '101', true);
    throw new LogicException('Self-approval accepted');
} catch (RuntimeException $expected) {
    if ($expected instanceof LogicException) throw $expected;
}
try {
    $repo->approveQuestionAnswer($id, $questionId, 8, 'engineering-reviewer', false);
    throw new LogicException('Approval without permission accepted');
} catch (RuntimeException $expected) {
    if ($expected instanceof LogicException) throw $expected;
}
try {
    $repo->approveQuestionAnswer($id, $questionId, 9, 'engineering-reviewer', true);
    throw new LogicException('Wrong-building approval accepted');
} catch (RuntimeException $expected) {
    if ($expected instanceof LogicException) throw $expected;
}
if ($repo->find($id)['questions'][0]['status'] !== 'answered_pending_review') {
    throw new RuntimeException('Denied approval modified the question');
}
$approveAs(202);
if ($repo->find($id)['questions'][0]['status'] !== 'answer_approved') {
    throw new RuntimeException('Independent reviewer approval not persisted');
}
try {
    $repo->approveQuestionAnswer($id, $questionId, 8, 'engineering-reviewer', true);
    throw new LogicException('Duplicate approval accepted');
} catch (RuntimeException $expected) {
    if ($expected instanceof LogicException) throw $expected;
}
$approvalEvents = $db->query("SELECT actor_operator_id, question_id, payload_json
    FROM office_engineering_events WHERE event_type = 'answer_approved'")->fetchAll(PDO::FETCH_ASSOC);
if (count($approvalEvents) !== 1
    || $approvalEvents[0]['actor_operator_id'] !== '202'
    || (int)$approvalEvents[0]['question_id'] !== $questionId
    || (json_decode($approvalEvents[0]['payload_json'], true)['answer_actor'] ?? null) !== '101') {
    throw new RuntimeException('Independent approval audit event missing or incorrect');
}
echo "Engineering isolated MariaDB persistence PASS\n";
