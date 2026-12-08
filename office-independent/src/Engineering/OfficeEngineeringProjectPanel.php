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
    public static function forAuthorizedProject(PDO $db, int $projectId, bool $canRead): string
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
        return OfficeEngineeringDashboardView::render($memos);
    }
}
