<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use PDO;

/** Render approval controls only for authorized Office project managers. */
final class OfficeEngineeringAnswerApprovalView
{
    public static function render(PDO $db, int $projectId, string $csrf, string $actionUrl): string
    {
        if ($projectId < 1 || !preg_match('/^[a-f0-9]{64}$/iD', $csrf)) return '';
        $stmt = $db->prepare("SELECT q.id AS question_id, q.question, m.id AS memo_id, m.building_id
            FROM office_engineering_questions q
            INNER JOIN office_engineering_memos m ON m.id = q.memo_id
            INNER JOIN office_project_buildings pb ON pb.project_id = m.project_id
                AND pb.building_id = m.building_id
            WHERE m.project_id = :project_id AND m.status = 'answered'
                AND q.status = 'answered_pending_review'
            ORDER BY m.id DESC, q.id ASC LIMIT 100");
        $stmt->execute([':project_id' => $projectId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) return '';
        $esc = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<section aria-label="Technische antwoorden beoordelen"><h3>Technische antwoorden ter beoordeling</h3>'
            .'<p>Goedkeuring vereist een andere medewerker dan de beantwoorder.</p>';
        foreach ($rows as $row) {
            $html .= '<form method="post" action="'.$esc($actionUrl).'">'
                .'<input type="hidden" name="csrf" value="'.$esc($csrf).'">'
                .'<input type="hidden" name="engineering_action" value="approve_answer">'
                .'<input type="hidden" name="engineering_memo_id" value="'.(int)$row['memo_id'].'">'
                .'<input type="hidden" name="engineering_question_id" value="'.(int)$row['question_id'].'">'
                .'<input type="hidden" name="engineering_building_id" value="'.(int)$row['building_id'].'">'
                .'<p>RFI-'.str_pad((string)(int)$row['memo_id'], 4, '0', STR_PAD_LEFT).' · Gebouw '.(int)$row['building_id']
                .' · '.$esc($row['question']).'</p>'
                .'<button type="submit">Technisch antwoord goedkeuren</button></form>';
        }
        return $html.'</section>';
    }
}
