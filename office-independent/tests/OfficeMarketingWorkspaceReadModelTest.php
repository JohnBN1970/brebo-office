<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingWorkspaceReadModel.php';

use Brebo\Office\Marketing\OfficeMarketingWorkspaceReadModel;

/** Fail if this read model ever issues a write, on both SQLite and MySQL. */
final class MarketingReadOnlyFixturePdo extends PDO
{
    public bool $reading = false;
    public array $reads = [];

    private function record(string $sql): void
    {
        if (!$this->reading) return;
        if (!preg_match('/^\s*SELECT\b/i', $sql)) throw new RuntimeException('Marketing attempted a non-read query.');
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

$dsn = getenv('OFFICE_MARKETING_TEST_DSN') ?: 'sqlite::memory:';
$user = null;
$password = null;
if ($dsn !== 'sqlite::memory:') {
    if (!str_starts_with($dsn, 'mysql:')) throw new RuntimeException('Marketing fixture DSN is not allowed.');
    $settings = [];
    foreach (explode(';', substr($dsn, 6)) as $setting) {
        if ($setting === '') continue;
        $pair = explode('=', $setting, 2);
        if (count($pair) !== 2 || isset($settings[$pair[0]])
            || !in_array($pair[0], ['host', 'port', 'dbname', 'charset'], true)) {
            throw new RuntimeException('Marketing fixture DSN contains an unapproved setting.');
        }
        $settings[$pair[0]] = $pair[1];
    }
    $user = getenv('OFFICE_MARKETING_TEST_DB_USER') ?: 'marketing_ci';
    $password = getenv('OFFICE_MARKETING_TEST_DB_PASSWORD') ?: 'marketing_ci';
    if (($settings['host'] ?? '') !== '127.0.0.1' || ($settings['port'] ?? '') !== '3307'
        || ($settings['dbname'] ?? '') !== 'office_marketing_ci'
        || ($settings['charset'] ?? '') !== 'utf8mb4' || $user !== 'marketing_ci') {
        throw new RuntimeException('Marketing MySQL fixture requires its isolated loopback CI database/account.');
    }
}
$db = new MarketingReadOnlyFixturePdo($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY,NO_ENGINE_SUBSTITUTION'");
}

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$same = static function (mixed $actual, mixed $expected, string $message): void {
    if ($actual !== $expected) throw new RuntimeException($message.' Expected '.json_encode($expected).'; got '.json_encode($actual));
};
$schema = [
    'office_crm_lead_sources' => 'id INTEGER PRIMARY KEY, code VARCHAR(64), label VARCHAR(120), active INTEGER',
    'office_crm_opportunities' => 'id INTEGER PRIMARY KEY, stage VARCHAR(32), status VARCHAR(24)',
    'office_crm_leads' => 'id INTEGER PRIMARY KEY, source_id INTEGER, campaign VARCHAR(255), title VARCHAR(255),'
        .' stage VARCHAR(32), status VARCHAR(24), received_at VARCHAR(32), converted_opportunity_id INTEGER',
    'office_intake_requests' => 'id INTEGER PRIMARY KEY, source VARCHAR(32), source_request_id VARCHAR(128), received_at VARCHAR(32)',
    'office_intake_attribution' => 'request_id INTEGER PRIMARY KEY, campaign_id INTEGER, campaign_source_code VARCHAR(64), first_touch_channel VARCHAR(32)',
    'office_intake_lead_links' => 'intake_id INTEGER PRIMARY KEY, lead_id INTEGER, verified_by VARCHAR(128), verified_at VARCHAR(32)',
];
$createTable = static function (string $table) use ($db, $schema): void {
    $sql = 'CREATE TABLE '.$table.' ('.$schema[$table].')';
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        // Exercise the runtime's common case-insensitive, PAD SPACE collation.
        $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }
    $db->exec($sql);
};
$reset = static function (bool $intake = false) use ($db, $schema, $createTable): void {
    foreach (array_reverse(array_keys($schema)) as $table) $db->exec('DROP TABLE IF EXISTS '.$table);
    foreach (array_keys($schema) as $table) {
        if ($intake || !str_starts_with($table, 'office_intake_')) $createTable($table);
    }
};
$insert = static function (string $table, array $rows) use ($db, $schema): void {
    if (!isset($schema[$table]) || $rows === []) throw new RuntimeException('Invalid fixture table.');
    $q = $db->prepare('INSERT INTO '.$table.' VALUES ('.implode(',', array_fill(0, count($rows[0]), '?')).')');
    foreach ($rows as $row) $q->execute($row);
};
$read = static function (int $year, ?int $source = null, ?string $campaign = null, bool $intakeReady = false) use ($db, $expect): array {
    $db->reads = [];
    $db->reading = true;
    try {
        $result = (new OfficeMarketingWorkspaceReadModel($db))->snapshot($year, $source, $campaign, $intakeReady);
        $expect(count($db->reads) <= 10, 'Marketing query count grows with the result set.');
        if (!$intakeReady) {
            $expect(!str_contains(implode('\n', $db->reads), 'office_intake_'), 'Unverified optional intake schema was accessed.');
        }
        return $result;
    } finally {
        $db->reading = false;
    }
};
$byId = static function (array $rows, int $id): array {
    foreach ($rows as $row) if ($row['id'] === $id) return $row;
    throw new RuntimeException('Missing recent fixture record '.$id);
};

try {
    $reset(true);
    $hostileLabel = '<img src=x onerror=alert(1)> & "bron"';
    $hostileCampaign = "<script>alert('campagne')</script> ' OR 1=1 --";
    $insert('office_crm_lead_sources', [[1, 'website', 'Website', 1], [2, 'google_ads', $hostileLabel, 1],
        [3, 'other', 'Overig', 0], [4, '', 'Onbekend', 1]]);
    $insert('office_crm_opportunities', [[11, 'won', 'closed'], [12, 'lost', 'closed'], [13, 'new', 'active']]);
    $insert('office_crm_leads', [
        [1, 1, 'Zomer', 'Gewonnen', 'qualified', 'active', '2026-01-01 00:00:00', 11],
        [2, 1, 'Zomer', 'Verloren en gearchiveerd', 'converted', 'archived', '2026-03-10 10:00:00', 12],
        [3, 2, 'zomer', 'Junk met deal', 'junk', 'archived', '2026-02-01 10:00:00', 13],
        [4, 2, 'Zomer ', 'Afgewezen', 'rejected', 'archived', '2026-04-01 10:00:00', null],
        [5, 1, null, 'Nul is geen deal', 'new', 'active', '2026-05-01 10:00:00', 0],
        [6, 999, '0', 'Verweesde bron en deal', 'contacted', 'active', '2026-06-01 10:00:00', 999],
        [7, 3, '', 'Bestaande inactieve bron', 'rejected', 'archived', '2026-07-01 10:00:00', null],
        [8, null, $hostileCampaign, '<svg onload=alert(1)>', 'new', 'active', '2026-08-01 10:00:00', null],
        [9, 0, '   ', 'Bron nul', 'new', 'active', '2026-09-01 10:00:00', null],
        [10, 4, 'zomer', 'Bron zonder code', 'new', 'active', '2026-10-01 10:00:00', null],
        // Deliberately malformed duplicate FK: leads and actual unique deals differ.
        [11, 2, 'Zomer', 'Tweede verwijzing', 'qualified', 'active', '2026-11-01 10:00:00', 11],
        [12, 1, 'Ander jaar', 'Volgend jaar', 'new', 'active', '2027-01-01 00:00:00', null],
        [13, 1, 'Ander jaar', 'Vorig jaar', 'new', 'active', '2025-12-31 23:59:59', null],
        [14, 1, 'Zomer', 'Laatste seconde', 'new', 'active', '2026-12-31 23:59:59', null],
    ]);
    $snapshot = $read(2026);
    $same($snapshot['state'], 'available', 'Known cohort unavailable.');
    $same($snapshot['summary'], [
        'leads' => 12, 'eligible_leads' => 11, 'converted_leads' => 3, 'deals' => 2,
        'deals_available' => true, 'conversion_percent' => 27.27, 'junk' => 1,
        'without_campaign' => 3, 'unknown_source' => 4,
    ], 'Cohort/archived/lost/junk/actual-deal semantics differ.');
    $same(count($snapshot['source_options']), 3, 'Valid inactive sources must remain selectable.');
    $same(array_values(array_filter($snapshot['source_options'], static fn(array $r): bool => $r['id'] === 3))[0]['active'], false,
        'Inactive source history was lost.');
    $expect(in_array($hostileLabel, array_column($snapshot['source_options'], 'label'), true), 'Model changed source text instead of leaving escaping to the view.');
    $same($byId($snapshot['recent_leads'], 8)['title'], '<svg onload=alert(1)>', 'Model changed the original title.');
    $same($byId($snapshot['recent_leads'], 5)['converted_opportunity_id'], null, 'Zero became a clickable deal.');
    $same($byId($snapshot['recent_leads'], 6)['converted_opportunity_id'], null, 'Missing deal became a clickable deal.');
    $same($byId($snapshot['recent_leads'], 2)['converted_opportunity_id'], 12, 'Real lost deal was discarded.');
    foreach ($snapshot['recent_leads'] as $lead) {
        $expect(!isset($lead['contact_email']) && !isset($lead['contact_name']), 'Contact details were unnecessarily exposed.');
    }
    $campaigns = array_column($snapshot['campaigns'], 'campaign');
    foreach (['Zomer', 'zomer', 'Zomer ', '0', $hostileCampaign, null] as $value) {
        $expect(in_array($value, $campaigns, true), 'Exact campaign group missing.');
    }
    $same(count($campaigns), 6, 'Blank campaigns were not a single missing-campaign group.');
    $same($snapshot['intake']['requests'], null, 'Disabled intake claimed a known zero.');

    $filtered = $read(2026, 2, 'Zomer');
    $same($filtered['summary']['leads'], 1, 'Source+campaign filter widened.');
    $same($filtered['filters'], ['source_id' => 2, 'source_code' => 'google_ads', 'campaign' => 'Zomer'], 'Selected source code unavailable.');
    $same($filtered['source_options'], $snapshot['source_options'], 'Source dropdown became locked to its current filter.');
    $same($filtered['campaign_options'], ['Zomer', 'Zomer ', 'zomer'], 'Campaign dropdown ignores cohort/source or locks to campaign.');
    $same($read(2026, null, 'Zomer')['summary']['leads'], 4, 'Exact capitalized campaign filter failed.');
    $same($read(2026, null, 'zomer')['summary']['leads'], 2, 'Campaign case was merged.');
    $same($read(2026, null, 'Zomer ')['summary']['leads'], 1, 'Campaign trailing space was ignored.');
    $same($read(2026, null, '0')['summary']['leads'], 1, 'Campaign zero was treated as absent.');
    $same($read(2026, null, $hostileCampaign)['summary']['leads'], 1, 'Hostile text was not matched as data.');
    $empty = $read(2026, null, "' OR 1=1 --");
    $same($empty['state'], 'empty', 'Unknown campaign or SQL injection returned a cohort.');
    $same($empty['summary']['leads'], 0, 'Empty cohort must have a known zero.');
    $same($empty['summary']['conversion_percent'], null, 'Zero denominator became a percentage.');
    $same($read(2025)['summary']['leads'], 1, 'Year lower boundary failed.');
    $same($read(2027)['summary']['leads'], 1, 'Year upper boundary failed.');

    $emptyIntake = $read(2026, null, null, true)['intake'];
    $same($emptyIntake['state'], 'empty', 'Verified, empty intake is not unavailable.');
    $same($emptyIntake['requests'], 0, 'Known empty intake not zero.');
    $requests = [];
    for ($i = 1; $i <= 8; $i++) {
        $requests[] = [100 + $i, $i % 2 ? 'agencyforms' : 'email', 'request-'.$i, sprintf('2026-%02d-01 10:00:00', $i)];
    }
    $requests[] = [109, 'email', 'before', '2025-12-31 23:59:59'];
    $requests[] = [110, 'email', 'after', '2027-01-01 00:00:00'];
    $insert('office_intake_requests', $requests);
    $insert('office_intake_attribution', [[101, 9000, 'google_ads', 'paid_search'], [102, 0, null, null],
        [103, 9000, 'website', 'organic'], [104, 55, 'unrelated_campaign', 'referral']]);
    $insert('office_intake_lead_links', [[101, 1, 'reviewer', '2026-01-01'], [102, 1, 'reviewer', '2026-02-01'],
        [104, 2, 'reviewer', '2026-04-01'], [105, 999, 'reviewer', '2026-05-01'],
        [106, 3, 'reviewer', '2026-06-01'], [107, 4, '', '2026-07-01'], [108, 5, 'reviewer', null]]);
    $withIntake = $read(2026, null, null, true);
    $same($withIntake['summary'], $snapshot['summary'], 'Multiple intakes multiplied CRM leads/deals.');
    $intake = $withIntake['intake'];
    $same([$intake['scope'], $intake['requests'], $intake['linked_requests'], $intake['linked_leads'], $intake['unlinked_requests']],
        ['received_year', 8, 4, 3, 4], 'Verified intake counts or distinct lead counts differ.');
    $same($read(2026, 2, 'Zomer', true)['intake'], $intake, 'CRM campaign/source text inferred or filtered canonical intake attribution.');
    $same($byId($intake['recent_requests'], 101)['campaign_id'], 9000, 'Canonical campaign ID changed.');
    $same($byId($intake['recent_requests'], 102)['campaign_id'], null, 'Zero became a campaign entity.');
    foreach ([103, 105, 107, 108] as $id) {
        $same($byId($intake['recent_requests'], $id)['lead_id'], null, 'Unproven/orphan link became a lead link.');
    }
    $same($byId($intake['recent_requests'], 104)['lead_id'], 2, 'Historical verified link disappeared on archive.');

    require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAnnualPlanResults.php';
    $annual=['plan_year'=>'2026','plan_campaigns'=>"2026-01-01 | 2026-03-31 | Fictief A | 0 | Test | 9000\n2026-01-01 | 2026-12-31 | Fictief B | 0 | Test | 55\n2026-01-01 | 2026-12-31 | Fictief C | 0 | Test | 1234\n2026-01-01 | 2026-12-31 | Fictief D | 0 | Test"];
    $reader=new \Brebo\Office\Marketing\OfficeMarketingAnnualPlanResults($db);
    $db->reads=[];$db->reading=true;
    $disabled=$reader->measure($annual,false,true);
    $same($db->reads,[],'Unverified intake schema was accessed');
    $same($disabled[9000]['requests'],null,'Disabled measurement presented zero');
    $measured=$reader->measure($annual,true,true);
    $same($measured[9000],['available'=>true,'requests'=>2,'leads'=>1,'deals'=>1,'won'=>1],'Explicit campaign measurement or verified link count incorrect');
    $same($measured[55],['available'=>true,'requests'=>1,'leads'=>1,'deals'=>1,'won'=>0],'Lost deal counted as won');
    $same($measured[1234],['available'=>true,'requests'=>0,'leads'=>0,'deals'=>0,'won'=>0],'Known empty measurement not zero');
    $same(count($measured),3,'Unassigned campaign was assigned a fabricated ID');
    $partial=$reader->measure($annual,true,false);
    $same($partial[9000]['deals'],null,'Unverified deals showed zero');
    $same($partial[9000]['leads'],1,'Unavailable deals erased known leads');
    $db->reading=false;
    $insert('office_intake_requests',[[111,'website','duplicate-lead','2026-03-31 23:59:59'],[112,'website','out-of-period','2026-04-01 00:00:00']]);
    $insert('office_intake_attribution',[[111,9000,'website','organic'],[112,9000,'website','organic']]);
    $insert('office_intake_lead_links',[[111,1,'reviewer','2026-04-01'],[112,2,'reviewer','2026-04-01']]);
    $same($reader->measure($annual,true,true)[9000],['available'=>true,'requests'=>3,'leads'=>1,'deals'=>1,'won'=>1],'Repeated lead or campaign period boundary incorrect');

    foreach (['office_intake_attribution', 'office_intake_lead_links', 'office_intake_requests'] as $missingTable) {
        $db->exec('DROP TABLE '.$missingTable);
        $partial = $read(2026, null, null, true);
        $same($partial['summary'], $snapshot['summary'], 'Missing optional table damaged CRM metrics.');
        $same($partial['intake']['state'], 'unavailable', 'Missing optional table was shown as empty.');
        $same($partial['intake']['requests'], null, 'Missing optional table claimed zero intake.');
        $createTable($missingTable);
    }
    $db->exec('DROP TABLE office_intake_attribution');
    $db->exec('CREATE TABLE office_intake_attribution (request_id INTEGER PRIMARY KEY)');
    $same($read(2026, null, null, true)['intake']['available'], false, 'Incomplete optional schema was accepted.');

    $db->exec('DROP TABLE office_crm_opportunities');
    $noDeals = $read(2026);
    $same($noDeals['available'], true, 'Missing optional deals damaged CRM availability.');
    $same($noDeals['summary']['leads'], 12, 'Missing deals removed known lead counts.');
    foreach (['deals', 'converted_leads', 'conversion_percent'] as $key) {
        $same($noDeals['summary'][$key], null, 'Missing deals claimed a zero/percentage: '.$key);
    }
    $same($noDeals['summary']['deals_available'], false, 'Missing deal source reported available.');
    foreach ($noDeals['sources'] as $row) $same($row['deals'], null, 'Grouped missing deals claimed zero.');
    foreach ($noDeals['recent_leads'] as $row) $same($row['converted_opportunity_id'], null, 'Unverified deal link leaked.');
    $db->exec('DROP TABLE office_crm_lead_sources');
    $missingCrm = $read(2026);
    $same($missingCrm['state'], 'unavailable', 'Missing required CRM schema was accepted.');
    $same($missingCrm['summary']['leads'], null, 'Unavailable CRM claimed zero leads.');
    $same($missingCrm['recent_leads'], [], 'Partial CRM response escaped.');

    $reset();
    $emptyCrm = $read(2026);
    $same($emptyCrm['state'], 'empty', 'Empty valid CRM schema was rejected.');
    $same($emptyCrm['summary']['deals'], 0, 'Verified empty deals must have a known zero.');
    $insert('office_crm_opportunities', [[11, 'won', 'closed']]);
    $insert('office_crm_leads', [[1, null, null, 'Junk', 'junk', 'archived', '2026-05-01', 11]]);
    $junk = $read(2026)['summary'];
    $same([$junk['leads'], $junk['eligible_leads'], $junk['converted_leads'], $junk['deals'], $junk['junk'],
        $junk['without_campaign'], $junk['unknown_source'], $junk['conversion_percent']],
        [1, 0, 0, 0, 1, 0, 0, null], 'Junk-only cohort created conversions or attention totals.');

    $reset(true);
    $sources = $leads = $requests = [];
    for ($id = 1; $id <= 510; $id++) {
        $sources[] = [$id, 'source_'.$id, sprintf('Source %03d', $id), 1];
        $leads[] = [$id, $id, sprintf('Campaign %03d', $id), 'Lead '.$id, 'new', 'active', '2026-10-01 10:00:00', null];
        $requests[] = [$id, 'email', 'request_'.$id, '2026-10-01 10:00:00'];
    }
    $insert('office_crm_lead_sources', $sources);
    $insert('office_crm_leads', $leads);
    $insert('office_intake_requests', $requests);
    $large = $read(2026, null, null, true);
    $same($large['limited'], true, 'Bounded display was not reported.');
    $same([$large['summary']['leads'], $large['summary']['eligible_leads'], $large['intake']['requests']], [510, 510, 510],
        'Display bounds truncated complete SQL aggregates.');
    $same([count($large['sources']), count($large['campaigns']), count($large['source_options']), count($large['campaign_options']),
        count($large['recent_leads']), count($large['intake']['recent_requests'])], [200, 200, 500, 500, 20, 20],
        'Unbounded list escaped the projection.');
    $same($large['recent_leads'][0]['id'], 510, 'Recent ordering lacks deterministic ID tie-break.');
    $same($read(2026, 510)['filters']['source_code'], 'source_510', 'Selected source beyond option limit was lost.');

    foreach ([[1899, null, null], [9999, null, null], [2026, 0, null], [2026, -1, null],
        [2026, null, str_repeat('a', 256)], [2026, null, "bad\0campaign"]] as [$year, $source, $campaign]) {
        $rejected = false;
        try { $read($year, $source, $campaign); } catch (InvalidArgumentException) { $rejected = true; }
        $expect($rejected, 'Invalid cohort filter was accepted.');
    }
    echo 'OFFICE_MARKETING_WORKSPACE_READ_MODEL_TEST=PASS driver='.$db->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
} finally {
    $db->reading = false;
    foreach (array_reverse(array_keys($schema)) as $table) $db->exec('DROP TABLE IF EXISTS '.$table);
}
