<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use PDO;
use RuntimeException;

/**
 * Read-only Deal engineering view. The CRM controller must first authorize
 * both the Deal and the requested building; never accept either from an
 * unauthenticated route without checking access.
 */
final class OfficeEngineeringDealPanel
{
    public static function forAuthorizedDealBuilding(
        PDO $db,
        int $dealId,
        int $buildingId,
        bool $canReadDeal,
        bool $canReadBuilding
    ): string {
        if ($dealId < 1 || $buildingId < 1 || !$canReadDeal || !$canReadBuilding) {
            throw new RuntimeException('Geen toegang tot engineeringgegevens');
        }
        $stmt = $db->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN
            ('office_engineering_memos','office_engineering_questions','office_engineering_events')");
        if ((int) $stmt->fetchColumn() !== 3) {
            return '<section aria-label="Engineeringcontrole"><h2>Engineeringcontrole</h2>'
                .'<p>Engineeringgegevens zijn nog niet geïnstalleerd.</p></section>';
        }
        require_once __DIR__.'/OfficeEngineeringMemoRepository.php';
        require_once __DIR__.'/OfficeEngineeringDashboardView.php';
        $memos = (new OfficeEngineeringMemoRepository($db))->listForDealAndBuilding($dealId, $buildingId);
        return OfficeEngineeringDashboardView::render($memos);
    }
}
