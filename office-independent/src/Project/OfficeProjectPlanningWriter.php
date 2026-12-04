<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use PDO;
use DomainException;
use Throwable;

/**
 * Native project planning writer. Never accepts an authorization claim from
 * request data: the caller must supply a server-side project ACL decision.
 * Does not release Take-off, create shifts or modify the work budget.
 */
final class OfficeProjectPlanningWriter
{
    public function __construct(private PDO $db) {}

    /** Update a draft activity with optimistic revision locking.
     * @param array<string,mixed> $values
     */
    public function updateDraft(
        int $projectId,
        int $activityId,
        int $expectedRevision,
        int $actorId,
        bool $canManageProject,
        array $values
    ): int {
        if (!$canManageProject || $projectId <= 0 || $activityId <= 0 ||
            $actorId <= 0 || $expectedRevision <= 0) {
            throw new DomainException('Geen bevoegdheid of ongeldige planningidentiteit');
        }
        $this->db->beginTransaction();
        try {
            // Serialize concurrent edits on MySQL/MariaDB before checking dependencies.
            // SQLite tests use the transaction's native locking (no FOR UPDATE syntax).
            $lockSuffix = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? ' FOR UPDATE' : '';
            $stmt = $this->db->prepare(
                'SELECT * FROM office_project_plan_activities WHERE project_id=? AND id=?' . $lockSuffix
            );
            $stmt->execute([$projectId,$activityId]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$current || (int)$current['revision'] !== $expectedRevision ||
                $current['status'] !== 'draft') {
                throw new DomainException('Planning gewijzigd of niet meer in concept');
            }
            $allowed = ['title','starts_at','ends_at','planned_minutes'];
            foreach (array_keys($values) as $key) {
                if (!in_array($key,$allowed,true)) {
                    throw new DomainException('Onbekend of niet wijzigbaar planningsveld');
                }
            }
            $next = array_merge($current,$values);
            OfficeProjectPlanningPolicy::assertActivity($next);
            $start = $next['starts_at'];
            $end = $next['ends_at'];
            if ($start !== null && $end !== null) {
                $deps = $this->db->prepare(
                    'SELECT p.ends_at AS predecessor_end, s.starts_at AS successor_start, ' .
                    'd.lag_minutes, d.predecessor_id, d.successor_id ' .
                    'FROM office_project_plan_dependencies d ' .
                    'JOIN office_project_plan_activities p ON p.project_id=d.project_id AND p.id=d.predecessor_id ' .
                    'JOIN office_project_plan_activities s ON s.project_id=d.project_id AND s.id=d.successor_id ' .
                    'WHERE d.project_id=? AND (d.predecessor_id=? OR d.successor_id=?) AND d.dependency_type=\'FS\''
                );
                $deps->execute([$projectId,$activityId,$activityId]);
                foreach ($deps->fetchAll(PDO::FETCH_ASSOC) as $dep) {
                    $predEnd = (int)$dep['predecessor_id'] === $activityId ? $end : $dep['predecessor_end'];
                    $succStart = (int)$dep['successor_id'] === $activityId ? $start : $dep['successor_start'];
                    if ($predEnd !== null && $succStart !== null &&
                        strtotime((string)$succStart) < strtotime((string)$predEnd) + 60*(int)$dep['lag_minutes']) {
                        throw new DomainException('Finish-start afhankelijkheid geschonden');
                    }
                }
            }
            $update = $this->db->prepare(
                'UPDATE office_project_plan_activities SET title=?, starts_at=?, ends_at=?, ' .
                'planned_minutes=?, updated_by=?, revision=revision+1 ' .
                'WHERE project_id=? AND id=? AND revision=? AND status=\'draft\''
            );
            $update->execute([
                $next['title'],$start,$end,(int)$next['planned_minutes'],$actorId,
                $projectId,$activityId,$expectedRevision
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Gelijktijdige wijziging gedetecteerd');
            }
            $fields = ['title','starts_at','ends_at','planned_minutes','status','revision'];
            $before = array_intersect_key($current, array_flip($fields));
            $after = array_intersect_key($next, array_flip($fields));
            $after['revision'] = $expectedRevision + 1;
            $event = $this->db->prepare(
                'INSERT INTO office_project_plan_events ' .
                '(project_id,activity_id,revision_before,revision_after,actor_user_id,event_type,before_json,after_json) ' .
                'VALUES (?,?,?,?,?,?,?,?)'
            );
            $event->execute([
                $projectId, $activityId, $expectedRevision, $expectedRevision+1,
                $actorId, 'draft_updated',
                json_encode($before, JSON_THROW_ON_ERROR),
                json_encode($after, JSON_THROW_ON_ERROR),
            ]);
            $this->db->commit();
            return $expectedRevision+1;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
