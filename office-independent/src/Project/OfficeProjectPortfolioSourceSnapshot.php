<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use PDO;

/** Read-only projection of the validated Office-test Planbord v25 snapshot.
 * Never establishes a baseline or writes current progress. Only caller-authorized projects.
 */
final class OfficeProjectPortfolioSourceSnapshot
{
    public const DATE = '2026-11-24';
    public const HASH = 'df1fe690ae920cd0ad286a4a106b2f6167443cd7d7a3d5c3b62eb3e0479e2216';

    // Immutable fingerprints of the complete original import payloads, derived from the
    // privately retained, approved 41-record v25 manifest. No source values in Git.
    private const SOURCE_DIGESTS = [
        'PB25-0001' => '66cd9a26ad66156f028c620106a3b5b030e99a13658c5d9e419c48a4c63cef97',
        'PB25-0002' => 'c2694c1366768500d4ff869ff7a69c902d51aeb051f51ec24a29609375b78ea2',
        'PB25-0003' => 'a05550eeb3b9e1801aa072edb0ad380147c3f5227a9bccf1faaaaffb119a28f7',
        'PB25-0004' => '0d908ca8e941351c7ff665fb6580f1ee343094d17ab104114024d4abd23ee97e',
        'PB25-0005' => 'b9891ee79105d1b1b1a67bf4d3c8afe4eb62c4e28dff3dad3b7537a13c4e6a26',
        'PB25-0006' => '0531560b1505855db0d0185d41b67e088a0d7b2897337f298ae580b3b64dea0d',
        'PB25-0007' => '07d236ea3b6e074453620a3844bf33c724221891b957fc21c36fde6f56fe0b7e',
        'PB25-0008' => '1146b55f6f86727fb180003743653d8e17889fdb93b83dab71c7fe928323a0d2',
        'PB25-0009' => '90c790c8b37b9d483e1665a8b8d9f2b91d6a53ac863dbe213ba26adb7318342c',
        'PB25-0010' => 'c14eed9db2a3e4035214c36d97cb4f329cc96ddfad3a25dabc29d8d2721aa0d0',
        'PB25-0011' => 'cf0dc2b3a6476039306f34b545c81acd7f6169c4859ba2e2916201ea9adb826f',
        'PB25-0012' => 'df2e7b177ba8d15d0973fdd88d1f67b7907820a6970904794408450d0e543f31',
        'PB25-0013' => '53c7276957cdc5265c25e1e0cfb958fdba21a1db1490030d73ca39ae2cbe8227',
        'PB25-0014' => 'e6d5ca7fe5b0ab421a1088af6a33bd254fe06dd8401f4f41d61ce8373890fc04',
        'PB25-0015' => '20b1c1fa312db8ecfb14fb168ffd62db22b7c7937b20815e29b95346cd7b61b8',
        'PB25-0016' => '5dd8bde9fa4b63616f6252b311695b790adaa0466fc31aabc9f2341778768fef',
        'PB25-0017' => 'bfdfb25944b7862da49ec1209898e0367f69ed51bc43d9e198c3a3ec62dbea80',
        'PB25-0018' => 'b7296effcebfc4770ade38dce206eb2a85ed50538a9a2995aa38b3c65122f27e',
        'PB25-0019' => 'dd2df3217feddb7cfeaf6d972cdb5d4878901192b1cfcc2018b7f1bb2a08c158',
        'PB25-0020' => '179b5cb6bb2546c3f869034823f6f9f5b5f1f1bb1386b7c01631182cd0fc8aed',
        'PB25-0021' => 'e24c249add773a278a332bcd69d588383f297f6b1d5347108277977edd98be21',
        'PB25-0022' => '5f01a5f97b31d332e90b0dc5218894e987f22db85d167aab2645ed00bcb79a3a',
        'PB25-0023' => 'ce50c68049dd3602b706f9cd526a51b7c584991081102ef588d9581c7af5b564',
        'PB25-0024' => '3657b8894f88f49fb6d775b21d3e36e4627281f9fef8d56e6430bb6a417d183e',
        'PB25-0025' => 'e1bc62929d52fa1e7b0524c875318d35d17c7be818ddbb60d042c8f6a76d4b85',
        'PB25-0026' => '188363a613030ee070a80492881368e8a7c070495ea06120975c0957444b8a9d',
        'PB25-0027' => '47d7f7debfe17128c2071d2d2e87e8e0159adc91209d192c80ce994842b9a810',
        'PB25-0028' => '7455c78bed28af186c300c7e373fddb0866d896223b839996bd8843cff36d967',
        'PB25-0029' => '6f37c23b54f95d987f974ff8c6f024eeb57d46d72de695691f1f97682742b00e',
        'PB25-0030' => '01afd42aba046a73b8dd2e9f1f4e8767724b6ab5e91bfa1c107fc7fa4c7c13fb',
        'PB25-0031' => '07a454934232138cb586b6aac4bcf52df2d29a30cbbb5b504f8e2ec25e718544',
        'PB25-0032' => '18c59c49dbb79a82cc9d5f5ba7f4fb14d476a251742a3f5b26c03ace7242deb3',
        'PB25-0033' => '6cb5658bb1f630f97ce9160bef51b657065ce5029f2c21c47dec3eb9340a64da',
        'PB25-0034' => '6773605516d3da89cf903652f4d636f21851ec67cbed6d0aa0d6b7d895553bf8',
        'PB25-0035' => '293ae9547611c5b2f3cd228d3d9ad28e4f8b387859bfd5bf6ef8f6df5b7167c0',
        'PB25-0036' => 'a996f8adad1b5c343356ce19791a6d05ab37d31dd1690d461e1c38035d434959',
        'PB25-0037' => '62a6d29063cbd96a92fa55d7759e57f363f74594b26d28031094d47c08fa7ba3',
        'PB25-0038' => '489f96c22f8c927e7e2448f571473f90ced09ddde2821ad24295b37f157d16ad',
        'PB25-0039' => 'fea6c641265d20cf5fbcdd629ee3183137d7008afb40315edc82b8cf124b2d80',
        'PB25-0040' => '23de540d20e5f239fefea99d01716cd09cb240046709e2c7dc6a60b5b17cba7b',
        'PB25-0041' => '32ba27fc825f2574440cc37f22d18795b1be19aff86b08c9a3d6b55c1ffa8001',
    ];

    /** Canonical typed encoding tolerates storage key order and JSON integer/float spelling. */
    public static function fingerprint(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS));
    }

    private static function canonical(mixed $value): array
    {
        if ($value === null) return ['n'];
        if (is_bool($value)) return ['b', $value];
        if (is_string($value)) return ['s', $value];
        if (is_int($value) || is_float($value)) {
            $decimal = sprintf('%.9F', $value == 0 ? 0 : $value);
            if (!is_finite((float)$value) || (float)$decimal !== (float)$value) {
                throw new \\DomainException('Ongeldige bronprecisie.');
            }
            return ['d', $decimal];
        }
        if (!is_array($value)) throw new \\DomainException('Ongeldig brongegeven.');
        if (array_is_list($value)) return ['l', array_map([self::class, 'canonical'], $value)];
        ksort($value, SORT_STRING);
        $members = [];
        foreach ($value as $key => $member) $members[] = [(string)$key, self::canonical($member)];
        return ['o', $members];
    }

    /** The digest table belongs to the reviewed release, never to the editable memo. */
    public static function verified(array $payload): bool
    {
        $key = $payload['source_key'] ?? null;
        if (!is_string($key) || !isset(self::SOURCE_DIGESTS[$key])) return false;
        try {
            return hash_equals(self::SOURCE_DIGESTS[$key], self::fingerprint($payload));
        } catch (\\Throwable) {
            return false;
        }
    }

    public static function read(PDO $db, array $projects): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn(array $p): int => (int)($p['id'] ?? 0), $projects), static fn(int $id): bool => $id > 0)));
        if ($ids === []) return [];
        $q = $db->prepare('SELECT project_id,payload FROM office_projectmanager_records WHERE project_id IN ('.implode(',',array_fill(0,count($ids),'?')).') AND record_type=\'memo\' AND record_key=\'pb25-v25\' AND archived_at IS NULL ORDER BY project_id,id');
        $q->execute($ids);
        $byId = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $byId[(int)$row['project_id']][] = $row['payload'];
        $result = [];
        foreach ($projects as $project) {
            $rows = $byId[(int)$project['id']] ?? [];
            if (count($rows) !== 1) continue;
            $payload = json_decode((string)$rows[0], true);
            $snapshot = is_array($payload) && self::verified($payload) ? self::project($project,$payload) : null;
            if ($snapshot !== null) {
                $project['source_snapshot'] = $snapshot;
                $result[] = $project;
            }
        }
        return $result;
    }

    /** Project and source identity must match, including the separately reused Qbuild project. */
    public static function project(array $project, array $p): ?array
    {
        $key = $p['source_key'] ?? null;
        if (!is_string($key) || !preg_match('/^PB25-(00(?:0[1-9]|[1-3][0-9]|4[01]))$/D',$key)
            || ($p['source_snapshot_date'] ?? null) !== self::DATE || ($p['source_sha256'] ?? null) !== self::HASH
            || ($p['source_system'] ?? null) !== 'BREBO_Planbord_Compleet_Definitief-v25'
            || ($p['import_classification'] ?? null) !== 'FICTITIOUS_OFFICE_TEST_SOURCE_SNAPSHOT'
            || !is_string($p['project_name'] ?? null)) return null;
        if ($key === 'PB25-0009') {
            if ((int)($project['id'] ?? 0) !== 7 || ($project['code'] ?? null) !== 'CRM-DIRECT-11'
                || ($project['title'] ?? null) !== 'Loevesteinlaan glas vervangen'
                || $p['project_name'] !== 'Loevestein / Qbuild') return null;
        } elseif (($project['code'] ?? null) !== $key || trim($p['project_name']) !== ($project['title'] ?? null)) return null;
        $start = self::date($p['planned_start_date'] ?? null);
        $end = self::date($p['planned_end_date'] ?? null);
        if ($start === null || $end === null || $end < $start) $start = $end = null;
        $actual = self::percent($p['source_actual_progress_percent'] ?? null);
        $plan = self::percent($p['source_plan_progress_percent'] ?? null);
        $delta = $actual !== null && $plan !== null ? round($actual-$plan,3) : null;
        $color = $start === null || $delta === null ? 'gray' : ($delta < -1.0 ? 'purple' : ($delta > 1.0 ? 'darkgreen' : 'green'));
        $status = $p['source_status'] ?? null;
        $status = is_string($status) && in_array($status,['Op schema','Opgeleverd','< 2 wkn achter','>= 2 wkn achter'],true) ? $status : 'Niet vastgesteld';
        return ['key'=>$key,'start'=>$start,'end'=>$end,'actual'=>$actual,'plan'=>$plan,'delta'=>$delta,'color'=>$color,'status'=>$status];
    }

    private static function date(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)) return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d',$v);
        return $d && $d->format('Y-m-d') === $v ? $v : null;
    }
    private static function percent(mixed $v): ?float
    {
        if (!is_int($v) && !is_float($v) && !(is_string($v) && preg_match('/^\d+(?:\.\d+)?$/D',$v))) return null;
        $n = (float)$v;
        return is_finite($n) && $n >= 0 && $n <= 100 ? $n : null;
    }
}
