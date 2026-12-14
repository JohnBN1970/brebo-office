<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/**
 * Server-side CompanyControl overtime grants. The caller must additionally
 * enforce its existing session CSRF and route-level ACL before invoking this.
 * No OnSite device or employee-facing route should expose this command.
 */
final class OfficeInzetOvertimeGrantCommand
{
    public function __construct(private PDO $db) {}

    /** @return list<int> IDs of individually auditable grants */
    public function grant(string $operatorId, int $projectId, string $date, string $until, string $reason, ?int $personId = null): array
    {
        if ($operatorId === '' || strlen($operatorId) > 128 || $projectId < 1) {
            throw new RuntimeException('Invalid operator or project');
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Brussels'));
        $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$until, new DateTimeZone('Europe/Brussels'));
        if (!$day || $day->format('Y-m-d') !== $date || !$end || $end->format('Y-m-d H:i') !== $date.' '.$until ||
            $end <= $day->setTime(18, 0) || $end >= $day->modify('+1 day')) {
            throw new RuntimeException('Overtime end must be after 18:00 on the selected workday');
        }
        // Grant must exist before the authorized overtime window begins.
        $current = new DateTimeImmutable('now', new DateTimeZone('Europe/Brussels'));
        if ($current >= $day->setTime(18, 0)) {
            throw new RuntimeException('Overtime must be authorized before 18:00');
        }
        if ($day->format('Y-m-d') < $current->format('Y-m-d')) {
            throw new RuntimeException('Backdated overtime authorization prohibited');
        }
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 500 || ($personId !== null && $personId < 1)) {
            throw new RuntimeException('Reason and eligible employee required');
        }

        $this->db->beginTransaction();
        try {
            $acl = $this->db->prepare("SELECT 1 FROM office_project_memberships m
                INNER JOIN office_operator_accounts a ON a.id=m.operator_id
                WHERE m.operator_id=? AND m.project_id=? AND m.permission='manage' AND a.active=1 LIMIT 1");
            $acl->execute([$operatorId, $projectId]);
            if (!$acl->fetchColumn()) throw new RuntimeException('Project management permission required');

            $team = $this->db->prepare("SELECT t.person_id FROM office_inzet_project_team t
                INNER JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1
                WHERE t.project_id=? AND (? IS NULL OR t.person_id=?) ORDER BY t.person_id FOR UPDATE");
            $team->execute([$projectId, $personId, $personId]);
            $people = array_map('intval', $team->fetchAll(PDO::FETCH_COLUMN));
            if (!$people || ($personId !== null && $people !== [$personId])) {
                throw new RuntimeException('No eligible employee in project team');
            }

            $insert = $this->db->prepare("INSERT INTO office_inzet_overtime_grants
                (project_id,person_id,work_date,allowed_until,source_kind,status,granted_by,granted_at,reason)
                VALUES (?,?,?,?,?,'active',?,UTC_TIMESTAMP(),?)");
            $audit = $this->db->prepare("INSERT INTO office_inzet_overtime_grant_audit
                (grant_id,revision,action,actor,recorded_at,snapshot_json)
                VALUES (?,1,'grant',?,UTC_TIMESTAMP(),?)");
            // Team membership rows are locked above. Reject overlapping active
            // grants rather than silently choosing the longest authorization.
            $existing = $this->db->prepare("SELECT id FROM office_inzet_overtime_grants
                WHERE project_id=? AND person_id=? AND work_date=? AND status='active'
                LIMIT 1 FOR UPDATE");
            $ids = [];
            foreach ($people as $person) {
                $existing->execute([$projectId,$person,$date]);
                if ($existing->fetchColumn()) {
                    throw new RuntimeException('Active overtime grant already exists for this employee and day');
                }
                $insert->execute([$projectId,$person,$date,$end->format('Y-m-d H:i:s'),
                    $personId === null ? 'team' : 'individual',$operatorId,$reason]);
                $id = (int)$this->db->lastInsertId();
                $audit->execute([$id,$operatorId,json_encode([
                    'project_id'=>$projectId,'person_id'=>$person,'work_date'=>$date,
                    'allowed_until'=>$end->format('Y-m-d H:i:s'),
                    'source_kind'=>$personId === null ? 'team' : 'individual','reason'=>$reason
                ], JSON_THROW_ON_ERROR)]);
                $ids[] = $id;
            }
            $this->db->commit();
            return $ids;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
    /** Revoke one grant, retaining its evidence and audit history. */
    public function revoke(string $operatorId, int $grantId): void
    {
        if ($operatorId === '' || strlen($operatorId) > 128 || $grantId < 1) throw new RuntimeException('Invalid revocation');
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare("SELECT g.* FROM office_inzet_overtime_grants g
                INNER JOIN office_project_memberships m ON m.project_id=g.project_id
                    AND m.operator_id=? AND m.permission='manage'
                INNER JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                WHERE g.id=? FOR UPDATE");
            $q->execute([$operatorId,$grantId]);
            $grant=$q->fetch(PDO::FETCH_ASSOC);
            if (!$grant || $grant['status']!=='active') throw new RuntimeException('Grant unavailable or unauthorized');
            $revision=(int)$grant['revision']+1;
            $update=$this->db->prepare("UPDATE office_inzet_overtime_grants
                SET status='revoked', revoked_by=?, revoked_at=UTC_TIMESTAMP(), revision=?
                WHERE id=? AND status='active'");
            $update->execute([$operatorId,$revision,$grantId]);
            if ($update->rowCount()!==1) throw new RuntimeException('Concurrent update');
            $audit=$this->db->prepare("INSERT INTO office_inzet_overtime_grant_audit
                (grant_id,revision,action,actor,recorded_at,snapshot_json)
                VALUES (?,?,'revoke',?,UTC_TIMESTAMP(),?)");
            $audit->execute([$grantId,$revision,$operatorId,json_encode([
                'project_id'=>(int)$grant['project_id'],
                'person_id'=>(int)$grant['person_id'],
                'work_date'=>$grant['work_date'],
                'allowed_until'=>$grant['allowed_until'],
                'status'=>'revoked'
            ],JSON_THROW_ON_ERROR)]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

}
