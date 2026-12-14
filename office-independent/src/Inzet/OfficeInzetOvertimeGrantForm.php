<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

/**
 * CompanyControl manager-only form fragment. The host page must pass only
 * projects and people that the current authenticated operator may manage.
 * A POST endpoint must independently recheck project ACL, team and CSRF.
 */
final class OfficeInzetOvertimeGrantForm
{
    public static function render(int $projectId, array $people, string $action, string $csrf): string
    {
        if ($projectId < 1 || $csrf === '' || $action === '') {
            throw new \InvalidArgumentException('Overtime form context missing');
        }
        $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $options = '<option value="">Gehele actieve projectploeg</option>';
        foreach ($people as $person) {
            $id = filter_var($person['id'] ?? null, FILTER_VALIDATE_INT);
            if (!is_int($id) || $id < 1) continue;
            $name = trim((string)($person['display_name'] ?? ''));
            if ($name === '') continue;
            $options .= '<option value="'.$e($id).'">'.$e($name).'</option>';
        }
        return '<section class="inzet-overtime-grant"><h3>Overwerk vooraf vrijgeven</h3>'
            .'<p>Alleen bevoegde projectleiding. Vrijgave is geen urengoedkeuring.</p>'
            .'<form method="post" action="'.$e($action).'">'
            .'<input type="hidden" name="csrf_token" value="'.$e($csrf).'">'
            .'<input type="hidden" name="project_id" value="'.$e($projectId).'">'
            .'<label>Medewerker of ploeg <select name="person_id" required><option value="team">Gehele actieve projectploeg</option>'
            .substr($options, strlen('<option value="">Gehele actieve projectploeg</option>'))
            .'</select></label>'
            .'<label>Werkdag <input name="work_date" type="date" required></label>'
            .'<label>Vrijgegeven eindtijd <input name="allowed_until" type="time" min="18:01" max="23:59" required></label>'
            .'<label>Reden <textarea name="reason" maxlength="500" required></textarea></label>'
            .'<button type="submit">Overwerkvrijgave vastleggen</button></form></section>';
    }
}
