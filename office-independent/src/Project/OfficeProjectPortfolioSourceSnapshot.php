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
            $snapshot = is_array($payload) ? self::project($project,$payload) : null;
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
