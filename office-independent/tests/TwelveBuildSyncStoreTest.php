<?php
declare(strict_types=1);

foreach (['Client', 'Authentication', 'Invitations', 'InvitationMapping', 'SyncStore'] as $name) {
    require_once __DIR__ . '/../src/Integrations/TwelveBuild/TwelveBuild' . $name . '.php';
}
use Brebo\Office\Integrations\TwelveBuild\{TwelveBuildClient,TwelveBuildAuthentication,TwelveBuildInvitations,TwelveBuildInvitationMapping,TwelveBuildSyncStore};

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_twelvebuild_sync_state (id INTEGER PRIMARY KEY, generation INTEGER NOT NULL, last_success_at TEXT NULL, recent_count INTEGER NOT NULL, archive_count INTEGER NOT NULL)');
$db->exec('INSERT INTO office_twelvebuild_sync_state VALUES(1,0,NULL,0,0)');
$db->exec('CREATE TABLE office_twelvebuild_invitations (external_id TEXT PRIMARY KEY, collection TEXT NOT NULL, source_status TEXT NOT NULL, source_last_updated TEXT NOT NULL, project_name TEXT NOT NULL, contractor_name TEXT NULL, contractor_coc TEXT NULL, first_seen_at TEXT NOT NULL, last_seen_at TEXT NOT NULL, seen_generation INTEGER NOT NULL)');
$db->exec('CREATE TABLE office_crm_leads(id INTEGER PRIMARY KEY)');
$store = new TwelveBuildSyncStore($db);
$row = static fn (int $id, int|string $revision=1760000000, string $status='review'): array => [
    'id' => $id, 'status' => $status, 'lastUpdated' => $revision,
    'project' => ['name' => 'Fictief project ' . $id],
    'contractor' => ['name' => 'Fictieve aannemer', 'cocNumber' => '00123456', 'phone' => 'private-fixture'],
    'raw_credential' => 'must-not-be-persisted',
];
$recent = [$row(11)];
$archive = array_map(static fn (int $id): array => $row($id, 1760000000, 'closed'), range(1, 10));
$archive[] = $row(11); // one overlap between collections, eleven unique invitations
$badArchive = false;
$transport = static function (string $url, array $request) use (&$recent, &$archive, &$badArchive): array {
    if (str_ends_with($url, '/tokens')) {
        return ['token' => 'fixture-token'];
    }
    $q = $request['query'];
    if ($badArchive && $q['type'] === 'archive') {
        throw new RuntimeException('fixture provider failure');
    }
    $all = $q['type'] === 'recent' ? $recent : $archive;
    $page = array_slice($all, $q['offset'], $q['limit']);
    return ['count' => ['total' => count($all), 'result' => count($page)], 'rows' => $page];
};
$api = new TwelveBuildInvitations(new TwelveBuildClient('https://example.invalid','fixture-key','/tokens',$transport),
    static fn (string $key): array => TwelveBuildAuthentication::request('fixture',$key), [TwelveBuildAuthentication::class,'parse']);
$expect = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$first = $store->synchronize($api);
$expect($first === ['generation'=>1,'recent'=>1,'archive'=>10,'unique'=>11], 'First sync counts mismatch.');
$firstSeen = $db->query("SELECT first_seen_at FROM office_twelvebuild_invitations WHERE external_id='11'")->fetchColumn();
$second = $store->synchronize($api);
$expect($second === ['generation'=>2,'recent'=>1,'archive'=>10,'unique'=>11], 'Replay created duplicates.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_twelvebuild_invitations')->fetchColumn() === 11, 'Durable unique identity failed.');
$expect($db->query("SELECT first_seen_at FROM office_twelvebuild_invitations WHERE external_id='11'")->fetchColumn() === $firstSeen, 'Replay erased initial receipt.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_crm_leads')->fetchColumn() === 0, 'Automatic CRM transfer occurred.');
$saved = $db->query("SELECT * FROM office_twelvebuild_invitations WHERE external_id='11'")->fetch(PDO::FETCH_ASSOC);
$expect($saved['collection']==='recent' && $saved['source_status']==='review' && $saved['source_last_updated']==='1760000000' && $saved['contractor_coc']==='00123456'
    && !str_contains(json_encode($saved,JSON_THROW_ON_ERROR),'private-fixture'), 'Source mapping or minimization failed.');
$recent = [];
$archive = [$row(11,1760000001,'closed')];
$third = $store->synchronize($api);
$expect($third === ['generation'=>3,'recent'=>0,'archive'=>1,'unique'=>1], 'Archive movement not reflected.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_twelvebuild_invitations')->fetchColumn()===11, 'Historical records deleted.');
$expect((int)$db->query('SELECT COUNT(*) FROM office_twelvebuild_invitations WHERE seen_generation=3')->fetchColumn()===1, 'Previously seen records presented as current.');
$expect($db->query("SELECT collection FROM office_twelvebuild_invitations WHERE external_id='11'")->fetchColumn()==='archive', 'Archive cohort not updated.');
$badArchive = true;
try {
    $store->synchronize($api);
    throw new LogicException('Provider failure accepted.');
} catch (RuntimeException $expected) {
    $expect($expected->getMessage()==='fixture provider failure','Unexpected provider error.');
}
$badArchive = false;
$expect($store->generation()===3, 'Partial fetch published a generation.');
$archive = [$row(11,1760000000,'closed')];
try {
    $store->synchronize($api);
    throw new LogicException('Stale revision accepted.');
} catch (UnexpectedValueException $expected) {}
$expect($store->generation()===3, 'Stale source revision published.');
$archive = [$row(12,'1760000002'),$row(99,'1760000002')];
$db->exec("CREATE TRIGGER reject_fixture BEFORE INSERT ON office_twelvebuild_invitations WHEN NEW.external_id='99' BEGIN SELECT RAISE(ABORT,'fixture'); END");
try {
    $store->synchronize($api);
    throw new LogicException('DB failure accepted.');
} catch (PDOException $expected) {}
$expect($store->generation()===3 && (int)$db->query("SELECT COUNT(*) FROM office_twelvebuild_invitations WHERE external_id='12'")->fetchColumn()===0, 'Partial DB publication was not rolled back.');
// Integer and decimal string representations must produce identical stored revisions.
foreach ([0, 1760000000, PHP_INT_MAX] as $revision) {
    $integer = TwelveBuildInvitationMapping::fromRow($row(1,$revision),'recent');
    $decimal = TwelveBuildInvitationMapping::fromRow($row(1,(string)$revision),'recent');
    $expect($integer===$decimal && $integer['source_last_updated']===(string)$revision, 'Integer revision lost precision or changed identity.');
}
$expect(TwelveBuildInvitationMapping::fromRow($row(1,'99999999999999999999'),'recent')['source_last_updated']==='99999999999999999999', 'Large decimal revision lost precision.');
$expect(count(TwelveBuildInvitationMapping::combine([$row(1,1760000000),$row(1,'1760000000')],[]))===1, 'Mixed revision representations caused conflict.');
foreach ([['id'=>0],['id'=>'001'],['lastUpdated'=>'invalid'],['lastUpdated'=>-1],['lastUpdated'=>1760000000.0],['lastUpdated'=>true],['lastUpdated'=>null],['lastUpdated'=>'-1'],['lastUpdated'=>'1.5'],['lastUpdated'=>'1e9'],['lastUpdated'=>'123456789012345678901'],['project'=>[]],['status'=>null]] as $change) {
    try {
        TwelveBuildInvitationMapping::fromRow(array_replace($row(1),$change),'recent');
        throw new LogicException('Invalid source mapping accepted.');
    } catch (UnexpectedValueException $expected) {}
}
echo "12Build durable staging, replay, archive and rollback fixtures passed\n";
