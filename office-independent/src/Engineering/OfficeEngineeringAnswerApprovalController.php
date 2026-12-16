<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use Brebo\Office\Project\OfficeNativeProjectAccess;
use PDO;
use RuntimeException;

/**
 * Server-side adapter for Office-test engineering answer approval.
 * Call only after the existing Office controller has authenticated the
 * operator and validated CSRF. Never take actor/permission from POST.
 */
final class OfficeEngineeringAnswerApprovalController
{
    public static function approve(
        PDO $db,
        OfficeNativeProjectAccess $access,
        int $authenticatedOperatorId,
        int $projectId,
        int $memoId,
        int $questionId,
        int $buildingId
    ): void {
        if ($authenticatedOperatorId < 1 || $projectId < 1 || $memoId < 1
            || $questionId < 1 || $buildingId < 1
            || !$access->canManage($authenticatedOperatorId, $projectId)) {
            throw new RuntimeException('Geen recht op technische antwoordgoedkeuring');
        }
        $membership = $db->prepare('SELECT 1 FROM office_project_buildings
            WHERE project_id = :project_id AND building_id = :building_id LIMIT 1');
        $membership->execute([':project_id' => $projectId, ':building_id' => $buildingId]);
        if (!$membership->fetchColumn()) {
            throw new RuntimeException('Gebouw behoort niet tot dit project');
        }
        $memo = $db->prepare('SELECT id FROM office_engineering_memos
            WHERE id = :memo_id AND project_id = :project_id AND building_id = :building_id LIMIT 1');
        $memo->execute([
            ':memo_id' => $memoId, ':project_id' => $projectId, ':building_id' => $buildingId,
        ]);
        if (!$memo->fetchColumn()) {
            throw new RuntimeException('Engineeringmemo behoort niet tot dit project en gebouw');
        }
        (new OfficeEngineeringMemoRepository($db))->approveQuestionAnswer(
            $memoId, $questionId, $buildingId, (string) $authenticatedOperatorId, true
        );
    }
}
