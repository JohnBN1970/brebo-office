<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

/**
 * Enriches already-authorized portfolio projects with capacity warnings.
 * Caller must obtain capacity from OfficeProjectInzetCapacityService with
 * verified personnel and project scopes; this class never broadens scope.
 */
final class OfficeProjectCapacityGanttPresenter
{
    public static function enrich(array $projects, array $capacity): array
    {
        $index = [];
        foreach ($projects as $project) {
            $id = $project['id'] ?? null;
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) continue;
            $index[(int)$id] = true;
        }
        $warnings = [];
        foreach ($capacity as $day) {
            if (($day['status'] ?? '') !== 'overbooked') continue;
            $date = $day['date'] ?? null;
            $overload = $day['overload_minutes'] ?? null;
            if (!is_string($date) || !is_int($overload) || $overload < 1) continue;
            foreach (($day['projects'] ?? []) as $projectId => $minutes) {
                $id = (int)$projectId;
                if (!isset($index[$id]) || (int)$minutes <= 0) continue;
                $warnings[$id][] = 'Personeelscapaciteit overschreden op '.$date.' (medewerker '.(int)$day['person_id'].', totaal '.$overload.' min overbezet)';
            }
        }
        foreach ($projects as &$project) {
            $id = (int)($project['id'] ?? 0);
            if (empty($warnings[$id])) continue;
            $note = implode(' | ', array_unique($warnings[$id]));
            $existing = trim((string)($project['critical_note'] ?? ''));
            $project['critical_note'] = $existing === '' ? $note : $existing.' | '.$note;
            $project['status'] = 'critical';
        }
        unset($project);
        return $projects;
    }
}
