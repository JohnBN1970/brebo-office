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
    public static function render(array $memos, array $questionsByMemo = [], array $eventsByMemo = []): string
    {
        $esc = static fn(mixed $value): string =>
            htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $rows = '';
        foreach ($memos as $memo) {
            $id = (int) ($memo['id'] ?? 0);
            $status = (string) ($memo['status'] ?? 'draft');
            $questionRows = '';
            foreach ($questionsByMemo[$id] ?? [] as $question) {
                $questionRows .= '<li><strong>'.$esc($question['discipline'] ?? '')
                    .'</strong> — '.$esc($question['question'] ?? '')
                    .'<div>Bron: '.$esc($question['source_ref'] ?? '')
                    .' · Bouwdeel: '.$esc(($question['building_part_ref'] ?? '') ?: 'Niet opgegeven')
                    .' · Status: '.$esc($question['status'] ?? '').'</div></li>';
            }
            $eventRows = '';
            foreach ($eventsByMemo[$id] ?? [] as $event) {
                $eventRows .= '<li>'.$esc($event['created_at'] ?? '')
                    .' — '.$esc($event['event_type'] ?? '')
                    .' · Medewerker: '.$esc($event['actor_operator_id'] ?? '')
                    .' · Bron: '.$esc($event['source_ref'] ?? '').'</li>';
            }
            $history = $eventRows !== ''
                ? '<details><summary>Wijzigingshistorie bekijken</summary><ul>'.$eventRows.'</ul></details>'
                : '';
            $details = $questionRows !== ''
                ? '<details><summary>Technische vragen bekijken</summary><ul>'.$questionRows.'</ul></details>'
                : '<span>Geen vragen beschikbaar</span>';
            $rows .= '<tr><td>'.$esc($id).'</td><td>'.$esc($memo['project_id'] ?? '-')
                .'</td><td>'.$esc($memo['building_id'] ?? '-').'</td><td>'
                .$esc($memo['revision'] ?? 1).'</td><td>'.$esc($status)
                .'</td><td>'.$esc($memo['updated_at'] ?? '').'</td><td>'.$details.$history.'</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7">Geen engineeringmemo\'s voor dit project.</td></tr>';
        }
        return '<section class="office-engineering-dashboard" aria-labelledby="engineering-title">'
            .'<h2 id="engineering-title">Engineeringcontrole</h2>'
            .'<p>Technische vragen en memo\'s per project. Technische vrijgave wordt afzonderlijk beoordeeld.</p>'
            .'<table><thead><tr><th>Memo</th><th>Project</th><th>Gebouw</th>'
            .'<th>Revisie</th><th>Status</th><th>Bijgewerkt</th><th>Inhoud</th></tr></thead><tbody>'
            .$rows.'</tbody></table></section>';
    }
}
