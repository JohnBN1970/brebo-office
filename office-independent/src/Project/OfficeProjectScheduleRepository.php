<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use PDO;
use RuntimeException;
use Throwable;
require_once __DIR__.'/OfficeProjectSchedule.php';

/** Internal service. Caller must enforce project write authorization and CSRF. */
final class OfficeProjectScheduleRepository
{
    public function __construct(private readonly PDO $db) {}

    public function recalculate(int $projectId, string $start, array $holidays = []): array
    {
        if ($projectId <= 0 || $this->db->inTransaction()) {
            throw new RuntimeException('INVALID_SCHEDULE_TRANSACTION');
        }
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM office_projects WHERE id = ? FOR UPDATE');
            $lock->execute([$projectId]);
            if (!$lock->fetchColumn()) throw new RuntimeException('PROJECT_NOT_FOUND');
            $q = $this->db->prepare('SELECT p.id, s.duration_workdays FROM office_project_plan_items p LEFT JOIN office_project_plan_schedule_inputs s ON s.plan_item_id=p.id WHERE p.project_id=? ORDER BY p.id FOR UPDATE');
            $q->execute([$projectId]);
            $activities = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['duration_workdays'] === null) throw new RuntimeException('PLAN_DURATION_REQUIRED');
                $id = (int)$row['id'];
                $activities[$id] = ['id'=>$id,'duration'=>(int)$row['duration_workdays'],'predecessors'=>[]];
            }
            $q = $this->db->prepare('SELECT d.plan_item_id,d.predecessor_id FROM office_project_plan_dependencies d JOIN office_project_plan_items p ON p.id=d.plan_item_id WHERE p.project_id=? FOR UPDATE');
            $q->execute([$projectId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int)$row['plan_item_id'];
                $pred = (int)$row['predecessor_id'];
                if (!isset($activities[$id],$activities[$pred])) throw new RuntimeException('CROSS_PROJECT_DEPENDENCY');
                $activities[$id]['predecessors'][] = $pred;
            }
            $result = OfficeProjectSchedule::calculate($start,array_values($activities),$holidays);
            $update = $this->db->prepare('UPDATE office_project_plan_items SET planned_start=?, planned_end=? WHERE project_id=? AND id=?');
            foreach ($result['activities'] as $id=>$item) {
                $update->execute([$item['planned_start'],$item['planned_end'],$projectId,$id]);
            }
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
