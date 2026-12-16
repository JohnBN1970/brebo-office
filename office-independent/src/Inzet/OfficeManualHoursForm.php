<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficeManualHoursForm
{
    public static function render(
        array $projects,
        array $people,
        string $action,
        string $csrfToken,
        string $date
    ): string {
        if (!preg_match(
            '~^/office-test/[a-z0-9/-]+$~D',
            $action
        )) {
            throw new \InvalidArgumentException(
                'Invalid Office action'
            );
        }

        if (!preg_match('/^[a-f0-9]{64}$/D',$csrfToken)) {
            throw new \InvalidArgumentException(
                'Invalid CSRF token'
            );
        }

        $e = static fn(mixed $value): string =>
            htmlspecialchars(
                (string)$value,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );

        $html = '<details class="inzet-new-shift">'
            . '<summary>+ Uren toevoegen</summary>'
            . '<h3>Handmatige urenregistratie</h3>'
            . '<form method="post" action="'.$e($action).'">'
            . '<input type="hidden" name="csrf_token" value="'
            .$e($csrfToken).'">'
            . '<label for="manual-project">Project</label>'
            . '<select id="manual-project" name="project_id" required>'
            . '<option value="">Selecteer project</option>';

        foreach ($projects as $project) {
            $id = (int)($project['id'] ?? 0);

            if ($id < 1) continue;

            $html .= '<option value="'.$id.'">'
                .$e($project['title'] ?? '')
                .'</option>';
        }

        $html .= '</select>'
            . '<label for="manual-person">Medewerker</label>'
            . '<select id="manual-person" name="person_id" required>'
            . '<option value="">Selecteer medewerker</option>';

        foreach ($people as $person) {
            $id = (int)($person['id'] ?? 0);

            if ($id < 1) continue;

            $projectIds = array_map('intval', $person['project_ids'] ?? []);
            $html .= '<option value="'.$id.'" data-projects="'
                .$e(implode(',', $projectIds)).'">'
                .$e($person['display_name'] ?? '')
                .'</option>';
        }

        $html .= '</select>'
            . '<label for="manual-date">Werkdatum</label>'
            . '<input id="manual-date" type="date"'
            . ' name="work_date" value="'.$e($date).'" required>'

            . '<label for="manual-start">Begintijd</label>'
            . '<input id="manual-start" type="time"'
            . ' name="start_time" value="07:00" required>'

            . '<label for="manual-end">Eindtijd</label>'
            . '<input id="manual-end" type="time"'
            . ' name="end_time" value="16:00" required>'

            . '<label for="manual-pause">Pauze (minuten)</label>'
            . '<input id="manual-pause" type="number"'
            . ' name="pause_minutes" min="0" max="1439"'
            . ' value="60" required>'

            . '<label for="manual-reason">Reden registratie</label>'
            . '<textarea id="manual-reason" name="reason"'
            . ' maxlength="1000" required></textarea>'

            . '<p>De registratie wordt ter goedkeuring aangeboden.'
            . ' Overwerk wordt afzonderlijk gecontroleerd.</p>'

            . '<button type="submit">'
            . 'Opslaan ter goedkeuring</button>'
            . '</form></details>';

        return $html;
    }
}
