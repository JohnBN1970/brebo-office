<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildReadModel.php';

use Brebo\Office\Marketing\OfficeMarketingTwelveBuildReadModel;

final class TwelveBuildReadOnlyFixturePdo extends PDO
{
    public bool $reading = false;
    public array $reads = [];

    private function record(string $sql): void
    {
        if (!$this->reading) return;
        if (!preg_match('/^\s*SELECT\b/i', $sql)) throw new RuntimeException('12Build projection attempted a write.');
        $this->reads[] = $sql;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->record($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->record($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->record($statement);
        return parent::exec($statement);
    }
}

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$same = static function (mixed $actual, mixed $expected, string $message): void {
    if ($actual !== $expected) throw new RuntimeException($message);
};
$dsn = getenv('OFFICE_MARKETING_TEST_DSN') ?: 'sqlite::memory:';
$user = null;
$password = null;
if ($dsn !== 'sqlite::memory:') {
    $user = getenv('OFFICE_MARKETING_TEST_DB_USER') ?: 'marketing_ci';
    $password = getenv('OFFICE_MARKETING_TEST_DB_PASSWORD') ?: 'marketing_ci';
    if ($dsn !== 'mysql:host=127.0.0.1;port=3307;dbname=office_marketing_ci;charset=utf8mb4' || $user !== 'marketing_ci') {
        throw new RuntimeException('12Build fixture requires the isolated loopback Marketing CI database/account.');
    }
}
$db = new TwelveBuildReadOnlyFixturePdo($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
if ($mysql) {
    $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY,NO_ENGINE_SUBSTITUTION'");
}
$schema = [
    'office_crm_leads' => 'id INTEGER PRIMARY KEY, status VARCHAR(24), stage VARCHAR(32)',
    'office_intake_requests' => 'id INTEGER PRIMARY KEY, source VARCHAR(32), source_request_id VARCHAR(128), received_at VARCHAR(32), status VARCHAR(100)',
    'office_intake_lead_links' => 'intake_id INTEGER PRIMARY KEY, lead_id INTEGER, verified_by VARCHAR(128), verified_at VARCHAR(32)',
];
$reset = static function (bool $includeStatus = true) use ($db, $mysql, $schema): void {
    $db->reading = false;
    foreach (array_reverse(array_keys($schema)) as $table) $db->exec('DROP TABLE IF EXISTS '.$table);
    foreach ($schema as $table => $columns) {
        if (!$includeStatus && $table === 'office_intake_requests') $columns = str_replace(', status VARCHAR(100)', '', $columns);
        $db->exec('CREATE TABLE '.$table.' ('.$columns.')'
            .($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ''));
    }
    $db->reads = [];
};
$insert = static function (string $table, array $rows) use ($db, $schema): void {
    if (!isset($schema[$table]) || $rows === []) throw new RuntimeException('Invalid 12Build fixture table.');
    $statement = $db->prepare('INSERT INTO '.$table.' VALUES ('.implode(',', array_fill(0, count($rows[0]), '?')).')');
    foreach ($rows as $row) $statement->execute($row);
};
$model = new OfficeMarketingTwelveBuildReadModel($db);
$db->reading = true;
$disabled = $model->snapshot();
$same($db->reads, [], 'Disabled intake queried optional storage.');
$same($disabled['intake']['available'], false, 'Disabled intake became available.');
$same($disabled['intake']['requests'], null, 'Unavailable requests became a false zero.');
$same($disabled['integration'], ['state' => 'unverified', 'credentials_state' => 'unknown', 'sync_state' => 'unknown'], 'Unverified connection state changed.');

$reset();
$db->reading = true;
$empty = $model->snapshot(true);
$same($empty['intake']['state'], 'empty', 'Empty verified storage is not distinguished from unavailable.');
$same($empty['intake']['requests'], 0, 'Empty storage does not report its real zero.');
$same($empty['intake']['last_received_at'], null, 'Empty storage invented a received time.');
$same(count($db->reads), 2, 'Read projection should use two bounded queries.');

$db->reading = false;
$insert('office_crm_leads', [[0, 'active', 'new'], [1, 'active', 'new'], [2, 'archived', 'rejected'], [3, 'active', 'junk']]);
$requests = [];
foreach (range(1, 11) as $id) {
    $requests[] = [$id, in_array($id, [3, 11], true) ? '12build' : 'twelvebuild',
        $id === 8 ? '<script>request</script>' : (string)$id, sprintf('2026-03-%02d 10:00:00', $id),
        $id === 8 ? '<img src=x onerror=alert(1)>' : 'received'];
}
foreach (['website', 'Twelvebuild', 'twelvebuild ', '12BUILD', null, '0'] as $offset => $source) {
    $requests[] = [12 + $offset, $source, 'excluded', '2099-12-31 23:59:59', 'received'];
}
$requests[] = [0, 'twelvebuild', 'excluded-zero-id', '2099-12-31 23:59:59', 'received'];
$insert('office_intake_requests', $requests);
$insert('office_intake_lead_links', [
    [1, 1, 'fixture-operator', '2026-03-01'], [2, 1, 'fixture-operator', '2026-03-02'],
    [3, 2, 'fixture-operator', '2026-03-03'], [4, 1, '  ', '2026-03-04'],
    [5, 1, 'fixture-operator', null], [6, 999, 'fixture-operator', '2026-03-06'],
    [7, 0, 'fixture-operator', '2026-03-07'], [9, 3, 'fixture-operator', '2026-03-09'],
    [10, 2, 'fixture-operator', '2026-03-10'], [12, 1, 'fixture-operator', '2026-03-12'],
]);
$db->reads = [];
$db->reading = true;
$snapshot = $model->snapshot(true);
$intake = $snapshot['intake'];
$same($intake['requests'], 11, 'Exact source cohort includes another source or invalid request ID.');
$same($intake['canonical_requests'], 9, 'Canonical source count changed.');
$same($intake['legacy_requests'], 2, 'Legacy source count changed.');
$same($intake['linked_requests'], 5, 'Unverified, zero or orphan lead link was counted.');
$same($intake['linked_leads'], 3, 'Multiple requests double-counted a lead or a historical lead disappeared.');
$same($intake['unlinked_requests'], 6, 'Unlinked count does not reconcile with received and linked requests.');
$same($intake['last_received_at'], '2026-03-11 10:00:00', 'Another source leaked into most recent received time.');
$same($snapshot['integration']['state'], 'unverified', 'Stored intake incorrectly proves a live API connection.');
$byId = array_column($intake['recent_requests'], null, 'id');
foreach ([4, 5, 6, 7, 8, 11] as $id) $same($byId[$id]['lead_id'], null, 'Recent row advertises an unverified lead link.');
$same($byId[3]['lead_id'], 2, 'Verified historical lead link disappeared.');
$same($byId[8]['source_request_id'], '<script>request</script>', 'Read model silently rewrote stored source data.');
$same(count($db->reads), 2, 'Projection introduced per-record queries.');

$db->reading = false;
$extra = [];
foreach (range(100, 123) as $id) $extra[] = [$id, 'twelvebuild', 'older-'.$id, '2024-01-01 10:00:00', 'received'];
$insert('office_intake_requests', $extra);
$db->reads = [];
$db->reading = true;
$bounded = $model->snapshot(true)['intake'];
$same($bounded['requests'], 35, 'Summary reports only the recent subset.');
$same(count($bounded['recent_requests']), 20, 'Recent requests are not bounded at twenty.');
$same(array_column(array_slice($bounded['recent_requests'], 11), 'id'), range(123, 115), 'Recent order is not deterministic at equal timestamps.');
$expect(str_contains($db->reads[1], 'LIMIT 20'), 'Recent query fetches all rows before slicing.');

$db->reading = false;
$db->exec('DROP TABLE office_intake_lead_links');
$db->reading = true;
$missing = $model->snapshot(true)['intake'];
$same($missing['state'], 'unavailable', 'Missing optional table did not fail closed.');
$same($missing['requests'], null, 'Missing optional table masquerades as an empty cohort.');
$same($missing['recent_requests'], [], 'Unavailable projection exposed partial rows.');

$reset(false);
$db->reading = true;
$incomplete = $model->snapshot(true)['intake'];
$same($incomplete['available'], false, 'Incomplete schema exposed partial aggregate data.');
$same($incomplete['requests'], null, 'Incomplete schema preserved a misleading zero.');
$db->reads = [];
$model->snapshot(false);
$same($db->reads, [], 'Explicit false readiness was ignored after an earlier successful read.');

$db->reading = false;
foreach (array_reverse(array_keys($schema)) as $table) $db->exec('DROP TABLE IF EXISTS '.$table);
echo 'office_marketing_twelvebuild_read_model=PASS'.PHP_EOL;
