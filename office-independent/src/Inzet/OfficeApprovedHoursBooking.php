<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
require_once __DIR__.'/OfficeManualHoursReviewGuard.php';

/**
 * Append-only approved hours. The caller must authorize the reviewer and
 * supply an independently verified approval decision and source digest.
 */
final class OfficeApprovedHoursBooking
{
    public function __construct(private PDO $db) {}

    /** @param array<string,mixed> $entry */
    public function append(array $entry, string $authenticatedOperatorId): int
    {
        return $this->appendEntry($entry,$authenticatedOperatorId,'onsite_review');
    }

    /** Only persisted, independent manual review evidence may enter the ledger. */
    public function appendVerifiedManual(int $decisionId, string $reviewer): int
    {
        if ($decisionId < 1 || !$this->db->inTransaction()) {
            throw new \LogicException('Manual approval transaction required');
        }
        $q=$this->db->prepare("SELECT d.*, r.project_id,r.person_id,r.work_date,r.net_seconds,
            r.status,r.revision,r.created_by,r.reviewed_by,r.reviewed_at,
            r.started_at_utc,r.ended_at_utc,r.pause_minutes,r.reason
            FROM office_inzet_manual_hours_decisions d
            JOIN office_inzet_manual_hours r ON r.id=d.registration_id
            WHERE d.id=? FOR UPDATE");
        $q->execute([$decisionId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['decision']!=='approved' || $row['status']!=='approved'
            || (int)$row['registration_revision']!==(int)$row['revision']
            || $row['reviewer_id']!==$reviewer || $row['reviewed_by']!==$reviewer
            || $row['created_by']===$reviewer || $row['reviewed_at']!==$row['decided_at']
            || (int)$row['net_seconds']!==(int)$row['regular_seconds']+(int)$row['overtime_seconds']) {
            throw new \DomainException('Unverified manual approval');
        }
        $evidence=json_decode((string)$row['evidence_json'],true,512,JSON_THROW_ON_ERROR);
        // JSON databases may normalize whitespace; hash deterministic canonical fields.
        if (!is_array($evidence)) throw new \DomainException('Invalid manual approval evidence');
        $canonical=self::manualEvidence($row);
        $normalized=$canonical;
        ksort($normalized);
        ksort($evidence);
        if ($evidence !== $normalized
            || !hash_equals((string)$row['evidence_sha256'],hash('sha256',json_encode($canonical,JSON_THROW_ON_ERROR)))) {
            throw new \DomainException('Manual approval evidence changed');
        }
        OfficeManualHoursReviewGuard::assertIndependent($this->db,$reviewer,(int)$row['person_id'],(string)$row['created_by']);
        return $this->appendEntry([
            'project_id'=>(int)$row['project_id'],'person_id'=>(int)$row['person_id'],
            'work_date'=>$row['work_date'],'approved_seconds'=>(int)$row['net_seconds'],
            'source_kind'=>'manual_review','source_reference'=>'manual:'.$row['registration_id'].':'.$row['revision'],
            'source_sha256'=>$row['evidence_sha256'],'approved_by'=>$reviewer,
            'approved_at'=>$row['decided_at'],'approval_reference'=>'manual-decision:'.$decisionId
        ],$reviewer,'manual_review');
    }

    public static function manualEvidence(array $row): array
    {
        return [
            'registration_id'=>(int)$row['registration_id'],'registration_revision'=>(int)$row['registration_revision'],
            'project_id'=>(int)$row['project_id'],'person_id'=>(int)$row['person_id'],
            'work_date'=>(string)$row['work_date'],'net_seconds'=>(int)$row['net_seconds'],
            'started_at_utc'=>(string)$row['started_at_utc'],'ended_at_utc'=>(string)$row['ended_at_utc'],
            'pause_minutes'=>(int)$row['pause_minutes'],'created_by'=>(string)$row['created_by'],
            'reason'=>(string)$row['reason'],
            'regular_seconds'=>(int)$row['regular_seconds'],'overtime_seconds'=>(int)$row['overtime_seconds'],
            'reviewer_id'=>(string)$row['reviewer_id'],'decision_reason'=>(string)$row['decision_reason'],
            'decided_at'=>(string)$row['decided_at']
        ];
    }

    private function appendEntry(array $entry, string $authenticatedOperatorId,string $expectedSource): int
    {
        foreach (['project_id','person_id','approved_seconds'] as $key) {
            if (!isset($entry[$key]) || !is_int($entry[$key])) {
                throw new \InvalidArgumentException('Invalid approved hours identity or duration');
            }
        }
        if ($entry['project_id'] < 1 || $entry['person_id'] < 1
            || $entry['approved_seconds'] < 0 || $entry['approved_seconds'] > 86400) {
            throw new \InvalidArgumentException('Invalid approved hours range');
        }
        $date = $entry['work_date'] ?? null;
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
            throw new \InvalidArgumentException('Invalid work date');
        }
        foreach (['source_kind','source_reference','approved_by','approval_reference','approved_at','source_sha256'] as $key) {
            if (!isset($entry[$key]) || !is_string($entry[$key]) || trim($entry[$key]) === '') {
                throw new \InvalidArgumentException('Missing verified approval evidence');
            }
        }
        if ($entry['source_kind'] !== $expectedSource
            || strlen($entry['source_reference']) > 128
            || strlen($entry['approved_by']) > 128
            || strlen($entry['approval_reference']) > 128
            || !preg_match('/^[a-f0-9]{64}$/D', $entry['source_sha256'])
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $entry['approved_at'])) {
            throw new \InvalidArgumentException('Invalid approval evidence');
        }
        // Never trust a reviewer identity supplied by a request body.
        if ($authenticatedOperatorId === '' || strlen($authenticatedOperatorId) > 128
            || !hash_equals($authenticatedOperatorId, $entry['approved_by'])) {
            throw new \DomainException('Approval reviewer does not match authenticated operator');
        }
        $authority = $this->db->prepare("SELECT 1
            FROM office_project_memberships m
            INNER JOIN office_operator_accounts a ON a.id = m.operator_id
            WHERE m.project_id = :project_id AND m.operator_id = :reviewer
              AND m.permission = 'manage' AND a.active = 1 LIMIT 1");
        $authority->execute([
            ':project_id' => $entry['project_id'],
            ':reviewer' => $entry['approved_by'],
        ]);
        if ($authority->fetchColumn() === false) {
            throw new \DomainException('Reviewer is not authorized to approve hours for this project');
        }
        // A source identifier is unique: retries cannot double-book approved hours.
        $stmt = $this->db->prepare('INSERT INTO office_inzet_approved_hours
            (project_id,person_id,work_date,approved_seconds,source_kind,source_reference,
             source_sha256,approved_by,approved_at,approval_reference)
            VALUES (:project_id,:person_id,:work_date,:approved_seconds,:source_kind,:source_reference,
             :source_sha256,:approved_by,:approved_at,:approval_reference)');
        $stmt->execute([
            ':project_id'=>$entry['project_id'], ':person_id'=>$entry['person_id'],
            ':work_date'=>$date, ':approved_seconds'=>$entry['approved_seconds'],
            ':source_kind'=>$entry['source_kind'], ':source_reference'=>$entry['source_reference'],
            ':source_sha256'=>$entry['source_sha256'], ':approved_by'=>$entry['approved_by'],
            ':approved_at'=>$entry['approved_at'], ':approval_reference'=>$entry['approval_reference'],
        ]);
        return (int)$this->db->lastInsertId();
    }
}
