<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use PDO;

/** Read-only, fail-closed Take-off release check for a project-wide dossier. */
final class OfficeProjectPlanningTakeoffGate
{
    public function __construct(private PDO $db) {}

    public function isReleased(int $projectId): bool
    {
        if ($projectId <= 0) return false;
        $query = $this->db->prepare(
            "SELECT id,items_json FROM office_project_start_dossiers " .
            "WHERE project_id=? AND scope_type='project' AND scope_id=0 " .
            "AND status='released' AND critical_open_points=0 LIMIT 1"
        );
        $query->execute([$projectId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;
        $items = json_decode((string)$row['items_json'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($items) || OfficeProjectKickstartPolicy::missingItems($items) !== []) return false;
        $questions = $this->db->prepare(
            "SELECT COUNT(*) FROM office_project_start_questions " .
            "WHERE dossier_id=? AND is_critical=1 AND " .
            "(TRIM(answer)='' OR TRIM(decision_text)='')"
        );
        $questions->execute([(int)$row['id']]);
        return (int)$questions->fetchColumn() === 0;
    }
}
