<?php
declare(strict_types=1);

require_once __DIR__
    . '/../src/Calculation/OfficeCalcAiProposal.php';
require_once __DIR__
    . '/../src/Calculation/OfficeCalcAiProposalStore.php';

use Brebo\Office\Calculation\OfficeCalcAiProposalStore;

$name = getenv('BREBO_AI_PROPOSAL_TEST_DB');

if (!is_string($name)
    || !preg_match('/^brebo_ai_proposals_ci_[0-9_]+$/D', $name)) {
    throw new RuntimeException('Unsafe test database');
}

$db = new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname='.$name,
    'root',
    '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

if ($db->query('SELECT DATABASE()')->fetchColumn() !== $name) {
    throw new RuntimeException('Wrong database');
}

$store = new OfficeCalcAiProposalStore(
    $db,
    static fn(int $actor, int $draft): bool =>
        in_array($actor, [7, 8], true) && $draft === 12
);

function check(bool $result, string $label): void
{
    if (!$result) {
        throw new RuntimeException($label);
    }

    echo "PASS: $label\n";
}

function denied(callable $action, string $label): void
{
    try {
        $action();
    } catch (DomainException $expected) {
        echo "PASS: $label\n";
        return;
    }

    throw new RuntimeException('Unexpected acceptance: '.$label);
}

$input = [
    'line_id' => 'line-001',
    'field' => 'quantity',
    'proposed_value' => '144.0000',
    'reason' => '24 kozijnen maal 6 meter',
    'source' => 'Testberekening'
];

$id = $store->create(
    7, 12, 'revision-1', '120.0000', $input
);

$rows = $store->list(7, 12);

check(count($rows) === 1, 'Proposal stored');
check($rows[0]['status'] === 'pending', 'Pending status');

denied(
    fn() => $store->list(99, 12),
    'Unauthorized operator blocked'
);

denied(
    fn() => $store->list(7, 13),
    'Other calculation blocked'
);

denied(
    fn() => $store->review(
        8, 12, $id, 'revision-2',
        'accepted', null, 'Checked'
    ),
    'Stale revision blocked'
);

$store->review(
    8, 12, $id, 'revision-1',
    'accepted', null, 'Quantity checked'
);

$row = $store->list(7, 12)[0];

check($row['status'] === 'accepted', 'Accepted');
check(
    $row['reviewed_value'] === '144.0000',
    'Accepted value preserved'
);

denied(
    fn() => $store->review(
        8, 12, $id, 'revision-1',
        'accepted', null, 'Duplicate'
    ),
    'Duplicate review blocked'
);

$id2 = $store->create(
    7, 12, 'revision-1', '120.0000', $input
);

$store->review(
    8, 12, $id2, 'revision-1',
    'adjusted', '138.0000', 'Measured correction'
);

$q = $db->prepare(
    'SELECT * FROM office_calc_ai_proposals WHERE id=?'
);
$q->execute([$id2]);
$row = $q->fetch(PDO::FETCH_ASSOC);

check($row['status'] === 'adjusted', 'Adjusted');
check(
    $row['reviewed_value'] === '138.0000',
    'Adjusted value preserved'
);
check(
    $row['proposed_value'] === '144.0000',
    'Original AI proposal preserved'
);

$id3 = $store->create(
    7, 12, 'revision-1', '120.0000', $input
);

$store->review(
    8, 12, $id3, 'revision-1',
    'rejected', null, 'Incorrect assumption'
);

$q->execute([$id3]);
$row = $q->fetch(PDO::FETCH_ASSOC);

check($row['status'] === 'rejected', 'Rejected');
check($row['reviewed_value'] === null, 'No accepted value');

$count = (int)$db->query(
    'SELECT COUNT(*) FROM office_calc_ai_proposal_events'
)->fetchColumn();

check($count === 6, 'Complete audit history');

echo "AI_PROPOSAL_STORE_TEST_PASS\n";
