<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

/**
 * Read-only dashboard projection. Caller must scope repository results to
 * authorized project and authenticated operator before passing them here.
 */
final class OfficeEngineeringDashboardView
{
    /** @param list<array<string,mixed>> $memos */
    public static function render(array $memos): string
    {
        $esc = static fn(mixed $value): string =>
            htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $rows = '';
        foreach ($memos as $memo) {
            $id = (int) ($memo['id'] ?? 0);
            $status = (string) ($memo['status'] ?? 'draft');
            $rows .= '<tr><td>'.$esc($id).'</td><td>'.$esc($memo['project_id'] ?? '-')
                .'</td><td>'.$esc($memo['building_id'] ?? '-').'</td><td>'
                .$esc($memo['revision'] ?? 1).'</td><td>'.$esc($status)
                .'</td><td>'.$esc($memo['updated_at'] ?? '').'</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="6">Geen engineeringmemo\'s voor dit project.</td></tr>';
        }
        return '<section class="office-engineering-dashboard" aria-labelledby="engineering-title">'
            .'<h2 id="engineering-title">Engineeringcontrole</h2>'
            .'<p>Technische vragen en memo\'s per project. Technische vrijgave wordt afzonderlijk beoordeeld.</p>'
            .'<table><thead><tr><th>Memo</th><th>Project</th><th>Gebouw</th>'
            .'<th>Revisie</th><th>Status</th><th>Bijgewerkt</th></tr></thead><tbody>'
            .$rows.'</tbody></table></section>';
    }
}
