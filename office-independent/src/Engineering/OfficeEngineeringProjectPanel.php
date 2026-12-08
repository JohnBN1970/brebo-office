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
        $memos = (new OfficeEngineeringMemoRepository($db))->listForProject($projectId);
        return OfficeEngineeringDashboardView::render($memos);
    }
}
