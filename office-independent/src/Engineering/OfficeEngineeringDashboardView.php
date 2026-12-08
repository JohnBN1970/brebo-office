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
    public static function render(array $memos, array $questionsByMemo = [], array $eventsByMemo = [], ?array $reviewForm = null): string
    {
        $esc = static fn(mixed $value): string =>
            htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $statusLabels = [
            'draft' => 'Concept',
            'review' => 'Interne controle',
            'authorized' => 'Goedgekeurd voor verzending',
            'sent' => 'Verzonden',
            'answered' => 'Beantwoord',
            'closed' => 'Afgesloten',
        ];
        $questionLabels = [
            'open' => 'Open',
            'answered_pending_review' => 'Antwoord ter beoordeling',
            'approved' => 'Goedgekeurd',
            'answer_approved' => 'Goedgekeurd',
        ];
        $eventLabels = [
            'draft_created' => 'Concept aangemaakt',
            'submitted_for_review' => 'Ingediend voor controle',
            'sending_authorized' => 'Verzending geautoriseerd',
            'delivery_recorded' => 'Verzendbewijs geregistreerd',
            'answer_recorded' => 'Antwoord vastgelegd',
            'answer_approved' => 'Antwoord goedgekeurd',
        ];
        $counts = array_fill_keys(['draft', 'review', 'authorized', 'sent', 'answered', 'closed'], 0);
        $rows = '';
        foreach ($memos as $memo) {
            $id = (int) ($memo['id'] ?? 0);
            $status = (string) ($memo['status'] ?? 'draft');
            if (array_key_exists($status, $counts)) $counts[$status]++;
            $questionRows = '';
            foreach ($questionsByMemo[$id] ?? [] as $question) {
                $questionRows .= '<li><strong>'.$esc($question['discipline'] ?? '')
                    .'</strong> — '.$esc($question['question'] ?? '')
                    .'<div>Bron: '.$esc($question['source_ref'] ?? '')
                    .' · Bouwdeel: '.$esc(($question['building_part_ref'] ?? '') ?: 'Niet opgegeven')
                    .' · Status: ' .$esc($questionLabels[(string)($question['status'] ?? '')] ?? ($question['status'] ?? '')).'</div></li>';
            }
            $eventRows = '';
            foreach ($eventsByMemo[$id] ?? [] as $event) {
                $eventRows .= '<li>'.$esc($event['created_at'] ?? '')
                    .' — ' .$esc($eventLabels[(string)($event['event_type'] ?? '')] ?? ($event['event_type'] ?? ''))
                    .' · Medewerker: '.$esc($event['actor_operator_id'] ?? '')
                    .' · Bron: '.$esc($event['source_ref'] ?? '').'</li>';
            }
            $history = $eventRows !== ''
                ? '<details><summary>Wijzigingshistorie bekijken</summary><ul>'.$eventRows.'</ul></details>'
                : '';
            $reviewAction = '';
            if ($status === 'draft' && $reviewForm !== null
                && (int)($memo['project_id'] ?? 0) === (int)($reviewForm['project_id'] ?? -1)
                && (string)($memo['created_by'] ?? '') !== ''
                && hash_equals((string)($memo['created_by'] ?? ''), (string)($reviewForm['operator_id'] ?? ''))
                && ($reviewForm['enabled'] ?? false) === true
                && preg_match('/^[a-f0-9]{64}$/D', (string) ($reviewForm['csrf'] ?? ''))) {
                $action = $esc($reviewForm['action'] ?? '');
                $reviewAction = '<form method="post" action="'.$action.'">'
                    .'<input type="hidden" name="engineering_action" value="submit_review">'
                    .'<input type="hidden" name="csrf" value="'.$esc($reviewForm['csrf']).'">'
                    .'<input type="hidden" name="engineering_memo_id" value="'.$id.'">'
                    .'<input type="hidden" name="engineering_building_id" value="'.(int)($memo['building_id'] ?? 0).'">'
                    .'<button type="submit">Indienen voor interne controle</button></form>';
            }
            $authorizeAction = '';
            if ($status === 'review' && $reviewForm !== null
                && ($reviewForm['enabled'] ?? false) === true
                && (int)($memo['project_id'] ?? 0) === (int)($reviewForm['project_id'] ?? -1)
                && (string)($memo['created_by'] ?? '') !== ''
                && !hash_equals((string)$memo['created_by'], (string)($reviewForm['operator_id'] ?? ''))
                && preg_match('/^[a-f0-9]{64}$/D', (string)($reviewForm['csrf'] ?? ''))) {
                $authorizeAction = '<form method="post" action="'.$esc($reviewForm['action'] ?? '').'">'
                    .'<input type="hidden" name="engineering_action" value="authorize_rfi">'
                    .'<input type="hidden" name="csrf" value="'.$esc($reviewForm['csrf']).'">'
                    .'<input type="hidden" name="engineering_memo_id" value="'.$id.'">'
                    .'<input type="hidden" name="engineering_building_id" value="'.(int)($memo['building_id'] ?? 0).'">'
                    .'<label>Ontvanger <input type="email" name="engineering_recipient" required maxlength="254"></label>'
                    .'<button type="submit">Verzending autoriseren</button></form>';
            }
            $closeAction = '';
            $questions = $questionsByMemo[$id] ?? [];
            $allApproved = $questions !== [];
            foreach ($questions as $question) {
                if (($question['status'] ?? '') !== 'answer_approved') {
                    $allApproved = false;
                    break;
                }
            }
            if ($status === 'answered' && $allApproved && $reviewForm !== null
                && ($reviewForm['enabled'] ?? false) === true
                && (int)($memo['project_id'] ?? 0) === (int)($reviewForm['project_id'] ?? -1)
                && preg_match('/^[a-f0-9]{64}$/D', (string)($reviewForm['csrf'] ?? ''))) {
                $closeAction = '<form method="post" action="'.$esc($reviewForm['action'] ?? '').'">'
                    .'<input type="hidden" name="engineering_action" value="close_rfi">'
                    .'<input type="hidden" name="csrf" value="'.$esc($reviewForm['csrf']).'">'
                    .'<input type="hidden" name="engineering_memo_id" value="'.$id.'">'
                    .'<input type="hidden" name="engineering_building_id" value="'.(int)($memo['building_id'] ?? 0).'">'
                    .'<button type="submit">RFI afsluiten</button></form>';
            }
            $details = $questionRows !== ''
                ? '<details><summary>Technische vragen bekijken</summary><ul>'.$questionRows.'</ul></details>'
                : '<span>Geen vragen beschikbaar</span>';
            $rows .= '<tr><td>'.$esc('RFI-'.str_pad((string)$id, 4, '0', STR_PAD_LEFT)).'</td><td>'.$esc($memo['project_id'] ?? '-')
                .'</td><td>'.$esc($memo['building_id'] ?? '-').'</td><td>'
                .$esc($memo['revision'] ?? 1).'</td><td>'.$esc($statusLabels[$status] ?? $status)
                .'</td><td>'.$esc($memo['updated_at'] ?? '').'</td><td>' .$details.$history.$reviewAction.$authorizeAction.$closeAction.'</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7">Geen RFI\'s voor dit project.</td></tr>';
        }
        $summary = '<p>RFI-overzicht: '.count($memos).' totaal · '.$counts['draft'].' concept · '.$counts['review'].' in controle · '.$counts['authorized'].' verzendgereed · '.$counts['sent'].' verzonden · '.$counts['answered'].' beantwoord · '.$counts['closed'].' afgesloten</p>';
        return '<section class="office-engineering-dashboard" aria-labelledby="engineering-title">'
            .'<h2 id="engineering-title">RFI-register</h2>'
            .'<p>Technische informatieverzoeken (Request for Information) per project en gebouw. Antwoorden en technische goedkeuring worden afzonderlijk vastgelegd.</p>'.$summary
            .'<table><thead><tr><th>RFI-nummer</th><th>Project</th><th>Gebouw</th>'
            .'<th>Revisie</th><th>Status</th><th>Bijgewerkt</th><th>Inhoud</th></tr></thead><tbody>'
            .$rows.'</tbody></table></section>';
    }
}
