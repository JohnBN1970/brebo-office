<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use PDO;
use RuntimeException;

/**
 * Read-only project dashboard integration. Invoke only after native project
 * access checks; never derive project ID or operator from untrusted HTML.
 */
final class OfficeEngineeringProjectPanel
{
    public static function forAuthorizedProject(PDO $db, int $projectId, bool $canRead, ?array $reviewForm = null): string
    {
        if (!$canRead || $projectId < 1) {
            throw new RuntimeException('Geen toegang tot engineeringgegevens');
        }
        // Fail closed until the dedicated Office-test schema has been installed.
        $stmt = $db->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN
            ('office_engineering_memos','office_engineering_questions','office_engineering_events')");
        if ((int) $stmt->fetchColumn() !== 3) {
            return '<section aria-label="Engineeringcontrole"><h2>Engineeringcontrole</h2>'
                .'<p>Engineeringgegevens zijn nog niet geïnstalleerd.</p></section>';
        }
        require_once __DIR__.'/OfficeEngineeringMemoRepository.php';
        require_once __DIR__.'/OfficeEngineeringDashboardView.php';
        // Building history is shared across assignments to the same building.
        // Project access was checked by the controller before reaching this point.
        $query = $db->prepare('SELECT DISTINCT m.id, m.deal_id, m.project_id, m.building_id,
            m.revision, m.status, m.recipient, m.created_at, m.updated_at
            FROM office_engineering_memos m
            INNER JOIN office_project_buildings pb ON pb.building_id = m.building_id
            WHERE pb.project_id = :project_id
            ORDER BY m.updated_at DESC, m.id DESC LIMIT 100');
        $query->execute([':project_id' => $projectId]);
        $memos = $query->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Only load questions belonging to memo IDs already scoped through this project's buildings.
        $questionsByMemo = [];
        if ($memos !== []) {
            $memoIds = array_map(static fn(array $memo): int => (int) $memo['id'], $memos);
            $placeholders = implode(',', array_fill(0, count($memoIds), '?'));
            $questionsQuery = $db->prepare('SELECT memo_id, id, discipline, building_part_ref, question, source_ref, status
                FROM office_engineering_questions WHERE memo_id IN ('.$placeholders.')
                ORDER BY memo_id, id');
            $questionsQuery->execute($memoIds);
            foreach ($questionsQuery->fetchAll(PDO::FETCH_ASSOC) ?: [] as $question) {
                $questionsByMemo[(int) $question['memo_id']][] = $question;
            }
        }
        // Audit history is read-only and restricted to the same authorized memo set.
        $eventsByMemo = [];
        if ($memos !== []) {
            $memoIds = array_map(static fn(array $memo): int => (int) $memo['id'], $memos);
            $placeholders = implode(',', array_fill(0, count($memoIds), '?'));
            $eventsQuery = $db->prepare('SELECT memo_id, question_id, event_type, actor_operator_id, source_ref, created_at
                FROM office_engineering_events WHERE memo_id IN ('.$placeholders.')
                ORDER BY memo_id, created_at, id');
            $eventsQuery->execute($memoIds);
            foreach ($eventsQuery->fetchAll(PDO::FETCH_ASSOC) ?: [] as $event) {
                $eventsByMemo[(int) $event['memo_id']][] = $event;
            }
        }
        return OfficeEngineeringDashboardView::render($memos, $questionsByMemo, $eventsByMemo, $reviewForm);
    }
}
