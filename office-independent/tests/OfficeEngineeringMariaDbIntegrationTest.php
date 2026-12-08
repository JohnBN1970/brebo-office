<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringMemoRepository.php';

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
    $repo->createDraft(OfficeEngineeringReview::draft(['deal_id'=>10,'building_id'=>8], [
        ['discipline'=>'glas','question'=>'Rollback check','source_ref'=>'plan:B'],
        ['discipline'=>'invalid','question'=>'Must fail','source_ref'=>'plan:C'],
    ]), 'engineering-ci');
    throw new RuntimeException('Invalid discipline accepted');
} catch (InvalidArgumentException $expected) {
    // Pure validation rejects before persistence.
}
$count=(int)$db->query('SELECT COUNT(*) FROM office_engineering_memos')->fetchColumn();
if ($count !== 1) throw new RuntimeException('Unexpected additional engineering memo');
echo "Engineering isolated MariaDB persistence PASS\n";
