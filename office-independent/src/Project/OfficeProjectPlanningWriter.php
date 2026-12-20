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

    public function createDraft(int $projectId, int $nodeId, int $actorId, bool $canManageProject, string $code, array $values): int
    {
        if (!$canManageProject || $projectId <= 0 || $nodeId <= 0 || $actorId <= 0) {
            throw new DomainException('Geen bevoegdheid of ongeldig werkpakket');
        }
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $code)) {
            throw new DomainException('Ongeldige activiteitcode');
        }
        $draft = [
            'project_id' => $projectId, 'wbs_node_id' => $nodeId, 'code' => $code,
            'title' => $values['title'], 'starts_at' => $values['starts_at'], 'ends_at' => $values['ends_at'],
            'planned_minutes' => $values['planned_minutes'], 'status' => 'draft', 'revision' => 1,
        ];
        OfficeProjectPlanningPolicy::assertActivity($draft);

        $this->db->beginTransaction();
        try {
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $existing=$this->db->prepare('SELECT status FROM office_project_plan_activities WHERE project_id=? ORDER BY id'.$lock);
            $existing->execute([$projectId]);
            foreach($existing->fetchAll(PDO::FETCH_COLUMN) as $status){
                if($status!=='draft') throw new DomainException('Basisplanning vastgesteld; herziening vereist');
            }
            $insert = $this->db->prepare(
                'INSERT INTO office_project_plan_activities '
                . '(project_id,wbs_node_id,code,title,starts_at,ends_at,planned_minutes,status,revision,created_by,updated_by) '
                . 'SELECT project_id,id,?,?,?,?,?,\'draft\',1,?,? FROM office_project_wbs_nodes WHERE project_id=? AND id=?'
            );
            try {
                $insert->execute([
                    $code, $draft['title'], $draft['starts_at'], $draft['ends_at'], $draft['planned_minutes'],
                    $actorId, $actorId, $projectId, $nodeId,
                ]);
            } catch (\PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 1062) {
                    throw new DomainException('Deze activiteitcode bestaat al in dit project.', 0, $error);
                }
                throw $error;
            }
            if ($insert->rowCount() !== 1) {
                throw new DomainException('Werkpakket niet beschikbaar in dit project');
            }
            $activityId = (int)$this->db->lastInsertId();
            $this->recordEvent($projectId, $activityId, 0, $actorId, 'draft_created', [], $draft);
            $this->db->commit();
            return $activityId;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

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
            // Validate every supported dependency type against the proposed dates.
            // Unscheduled draft endpoints remain allowed until publication checks.
            $deps = $this->db->prepare(
                'SELECT p.starts_at AS predecessor_start, p.ends_at AS predecessor_end, ' .
                's.starts_at AS successor_start, s.ends_at AS successor_end, ' .
                'd.dependency_type, d.lag_minutes, d.predecessor_id, d.successor_id ' .
                'FROM office_project_plan_dependencies d ' .
                'JOIN office_project_plan_activities p ON p.project_id=d.project_id AND p.id=d.predecessor_id ' .
                'JOIN office_project_plan_activities s ON s.project_id=d.project_id AND s.id=d.successor_id ' .
                'WHERE d.project_id=? AND (d.predecessor_id=? OR d.successor_id=?)'
            );
            $deps->execute([$projectId,$activityId,$activityId]);
            foreach ($deps->fetchAll(PDO::FETCH_ASSOC) as $dep) {
                $isPred = (int)$dep['predecessor_id'] === $activityId;
                $isSucc = (int)$dep['successor_id'] === $activityId;
                $type = (string)$dep['dependency_type'];
                $predField = in_array($type, ['SS','SF'], true) ? 'start' : 'end';
                $succField = in_array($type, ['FF','SF'], true) ? 'end' : 'start';
                $predValue = $isPred ? ($predField === 'start' ? $start : $end)
                    : $dep['predecessor_' . $predField];
                $succValue = $isSucc ? ($succField === 'start' ? $start : $end)
                    : $dep['successor_' . $succField];
                if (!in_array($type, ['FS','SS','FF','SF'], true)) {
                    throw new DomainException('Onbekend afhankelijkheidstype');
                }
                if ($predValue !== null && $succValue !== null &&
                    strtotime((string)$succValue) < strtotime((string)$predValue) + 60*(int)$dep['lag_minutes']) {
                    throw new DomainException('Planningsafhankelijkheid ' . $type . ' geschonden');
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
            $this->recordEvent($projectId, $activityId, $expectedRevision, $actorId, 'draft_updated', $before, $after);
            $this->db->commit();
            return $expectedRevision+1;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Preserve a historical source progress snapshot on a draft activity.
     * This is not a current-day observation and never publishes the baseline.
     * Replaying the same source identity is idempotent.
     */
    public function recordSourceProgress(
        int $projectId,
        int $activityId,
        int $expectedRevision,
        int $actorId,
        bool $canManageProject,
        float $percent,
        string $snapshotDate,
        string $sourceKey,
        string $sourceSha256,
        string $note
    ): int {
        $note = trim($note);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $snapshotDate);
        if (!$canManageProject || min($projectId, $activityId, $expectedRevision, $actorId) <= 0
            || !is_finite($percent) || $percent < 0 || $percent > 100
            || !$date || $date->format('Y-m-d') !== $snapshotDate
            || !preg_match('/^PB25-[0-9]{4}$/D', $sourceKey)
            || !preg_match('/^[a-f0-9]{64}$/D', $sourceSha256)
            || $note === '' || strlen($note) > 2000 || !preg_match('//u', $note)) {
            throw new DomainException('Ongeldige of onbevoegde bronvoortgang');
        }

        $this->db->beginTransaction();
        try {
            $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $q = $this->db->prepare(
                'SELECT * FROM office_project_plan_activities WHERE project_id=? AND id=?' . $lock
            );
            $q->execute([$projectId, $activityId]);
            $current = $q->fetch(PDO::FETCH_ASSOC);
            if (!$current || (int)$current['revision'] !== $expectedRevision || $current['status'] !== 'draft') {
                throw new DomainException('Bronvoortgang vereist de actuele conceptrevisie');
            }
            OfficeProjectPlanningPolicy::assertActivity($current);

            $priorQuery = $this->db->prepare(
                "SELECT after_json FROM office_project_plan_events
                 WHERE project_id=? AND activity_id=? AND event_type='source_progress_imported'
                 ORDER BY revision_after DESC LIMIT 1"
            );
            $priorQuery->execute([$projectId, $activityId]);
            $priorJson = $priorQuery->fetchColumn();
            $before = $priorJson === false
                ? ['revision'=>$expectedRevision, 'status'=>'draft']
                : json_decode((string)$priorJson, true, 512, JSON_THROW_ON_ERROR);
            if ($priorJson !== false && ($before['source_sha256'] ?? null) === $sourceSha256) {
                if (($before['source_key'] ?? null) !== $sourceKey
                    || ($before['source_snapshot_date'] ?? null) !== $snapshotDate
                    || (float)($before['progress_percent'] ?? -1) !== $percent) {
                    throw new DomainException('Dezelfde bronhash bevat afwijkende voortgang');
                }
                $this->db->commit();
                return $expectedRevision;
            }

            $after = [
                'progress_percent' => $percent,
                'source_snapshot_date' => $snapshotDate,
                'source_key' => $sourceKey,
                'source_sha256' => $sourceSha256,
                'note' => $note,
                'status' => 'draft',
                'revision' => $expectedRevision + 1,
            ];
            $update = $this->db->prepare(
                "UPDATE office_project_plan_activities
                 SET updated_by=?,revision=revision+1
                 WHERE project_id=? AND id=? AND revision=? AND status='draft'"
            );
            $update->execute([$actorId, $projectId, $activityId, $expectedRevision]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Gelijktijdige bronvoortgangswijziging gedetecteerd');
            }
            $this->recordEvent(
                $projectId,
                $activityId,
                $expectedRevision,
                $actorId,
                'source_progress_imported',
                $before,
                $after
            );
            $this->db->commit();
            return $expectedRevision + 1;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    /** Record observed physical progress on an already established activity.
     * The existing revision ledger is canonical; no second planning table.
     * This does not publish drafts, release work, or approve costs or quality.
     */
    public function recordProgress(int $projectId,int $activityId,int $expectedRevision,int $actorId,bool $canManageProject,int $percent,string $note): int
    {
        $note=trim($note);
        if (!$canManageProject || min($projectId,$activityId,$expectedRevision,$actorId)<=0 ||
            $percent<0 || $percent>100 || $note==='' || strlen($note)>2000 || !preg_match('//u',$note)) {
            throw new DomainException('Ongeldige of onbevoegde voortgangsregistratie');
        }
        $this->db->beginTransaction();
        try {
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT * FROM office_project_plan_activities WHERE project_id=? AND id=?'.$lock);
            $q->execute([$projectId,$activityId]);
            $current=$q->fetch(PDO::FETCH_ASSOC);
            if (!$current || (int)$current['revision']!==$expectedRevision ||
                !in_array($current['status'],['planned','ready','in_progress'],true)) {
                throw new DomainException('Activiteit niet vastgesteld, gesloten of gewijzigd');
            }
            OfficeProjectPlanningPolicy::assertActivity($current);
            if ($current['starts_at']===null || $current['ends_at']===null) throw new DomainException('Basisplanning ontbreekt');
            $previous=$this->db->prepare("SELECT after_json FROM office_project_plan_events WHERE project_id=? AND activity_id=? AND event_type='progress_recorded' ORDER BY revision_after DESC LIMIT 1");
            $previous->execute([$projectId,$activityId]);
            $json=$previous->fetchColumn();
            $before=$json===false?[]:json_decode((string)$json,true,512,JSON_THROW_ON_ERROR);
            $observed=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d H:i:s');
            $nextStatus=$percent===100?'done':($percent>0?'in_progress':$current['status']);
            $after=['progress_percent'=>$percent,'observed_at'=>$observed,'note'=>$note,'status'=>$nextStatus,'revision'=>$expectedRevision+1];
            $update=$this->db->prepare('UPDATE office_project_plan_activities SET status=?,updated_by=?,revision=revision+1 WHERE project_id=? AND id=? AND revision=?');
            $update->execute([$nextStatus,$actorId,$projectId,$activityId,$expectedRevision]);
            if ($update->rowCount()!==1) throw new DomainException('Gelijktijdige wijziging gedetecteerd');
            $this->recordEvent($projectId,$activityId,$expectedRevision,$actorId,'progress_recorded',$before,$after);
            $this->db->commit();
            return $expectedRevision+1;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Publish the exact reviewed project baseline, atomically with audit records.
     * Authoritative gates are re-read inside the transaction, never supplied by POST.
     * Publication does not release execution, create shifts or modify the budget.
     */
    public function publishBaseline(int $projectId,int $actorId,bool $canManageProject,array $expectedRevisions): int
    {
        if (!$canManageProject || min($projectId,$actorId)<=0 || $expectedRevisions===[]) {
            throw new DomainException('Geen bevoegdheid of lege basisplanning');
        }
        $this->db->beginTransaction();
        try {
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT * FROM office_project_plan_activities WHERE project_id=? ORDER BY id'.$lock);
            $q->execute([$projectId]);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $actual=[];
            foreach($rows as $row) $actual[(int)$row['id']]=(int)$row['revision'];
            ksort($expectedRevisions);
            if($actual!==$expectedRevisions) throw new DomainException('Basisplanning gewijzigd; controleer opnieuw');
            $deps=$this->db->prepare('SELECT * FROM office_project_plan_dependencies WHERE project_id=? ORDER BY predecessor_id,successor_id'.$lock);
            $deps->execute([$projectId]);
            OfficeProjectPlanningPolicy::assertBaseline($rows,$deps->fetchAll(PDO::FETCH_ASSOC));
            $team=$this->db->prepare('SELECT t.person_id FROM office_inzet_project_team t JOIN office_inzet_people p ON p.id=t.person_id WHERE t.project_id=? AND p.active=1'.$lock);
            $team->execute([$projectId]);
            $personnel=$team->fetchAll(PDO::FETCH_COLUMN)!==[];
            $budget=$this->db->prepare('SELECT b.id FROM office_calc_work_budget_baselines b JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id WHERE t.office_project_id=? AND b.locked_at IS NOT NULL'.$lock);
            $budget->execute([$projectId]);
            $lockedBudget=$budget->fetchAll(PDO::FETCH_COLUMN)!==[];
            // Lock project-wide dossier and critical questions before using the existing release policy.
            $dossier=$this->db->prepare("SELECT id FROM office_project_start_dossiers WHERE project_id=? AND scope_type='project' AND scope_id=0".$lock);
            $dossier->execute([$projectId]);
            $dossierIds=$dossier->fetchAll(PDO::FETCH_COLUMN);
            foreach($dossierIds as $id){
                $questions=$this->db->prepare('SELECT id FROM office_project_start_questions WHERE dossier_id=?'.$lock);
                $questions->execute([$id]); $questions->fetchAll(PDO::FETCH_COLUMN);
            }
            $released=(new OfficeProjectPlanningTakeoffGate($this->db))->isReleased($projectId);
            $ready=OfficeProjectPlanningReadiness::assess($rows,$released,$personnel,$lockedBudget);
            if(!$ready['ready']) throw new DomainException(implode('; ',$ready['blockers']));
            $update=$this->db->prepare("UPDATE office_project_plan_activities SET status='planned',revision=revision+1,updated_by=? WHERE project_id=? AND id=? AND revision=? AND status='draft'");
            foreach($rows as $row){
                $id=(int)$row['id']; $revision=(int)$row['revision'];
                $update->execute([$actorId,$projectId,$id,$revision]);
                if($update->rowCount()!==1) throw new DomainException('Gelijktijdige wijziging gedetecteerd');
                $after=$row; $after['status']='planned'; $after['revision']=$revision+1; $after['updated_by']=$actorId;
                $this->recordEvent($projectId,$id,$revision,$actorId,'baseline_published',$row,$after);
            }
            $this->db->commit();
            return count($rows);
        } catch(Throwable $error) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function recordEvent(int $projectId, int $activityId, int $revision, int $actorId, string $type, array $before, array $after): void
    {
        $event = $this->db->prepare(
            'INSERT INTO office_project_plan_events '
            . '(project_id,activity_id,revision_before,revision_after,actor_user_id,event_type,before_json,after_json) '
            . 'VALUES (?,?,?,?,?,?,?,?)'
        );
        $event->execute([
            $projectId, $activityId, $revision, $revision + 1, $actorId, $type,
            json_encode($before, JSON_THROW_ON_ERROR),
            json_encode($after, JSON_THROW_ON_ERROR),
        ]);
    }
}
