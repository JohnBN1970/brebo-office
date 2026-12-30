<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;

require_once __DIR__.'/OfficeManualHoursReviewGuard.php';
require_once __DIR__.'/OfficeManualHoursDailyAllocation.php';
require_once __DIR__.'/OfficeManualHoursOvertimeGuard.php';
require_once __DIR__.'/OfficeApprovedHoursBooking.php';
require_once __DIR__.'/OfficeApprovedHoursFinanceRouter.php';

final class OfficeManualHoursApprovalService
{
    public function __construct(private PDO $db) {}

    public function approve(
        int $id,
        string $reviewer,
        int $revision,
        string $reason
    ): int {
        // Test-only, explicitly gated. Never approve without atomic actual cost posting.
        if (getenv('OFFICE_TEST_INZET_MANUAL_HOURS_ENABLED') !== 'enabled'
            || getenv('OFFICE_TEST_INZET_MANUAL_HOURS_SCHEMA_VERIFIED') !== 'enabled'
            || getenv('OFFICE_TEST_INZET_MANUAL_HOURS_APPROVAL_ENABLED') !== 'enabled'
            || getenv('OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED') !== 'enabled'
            || getenv('OFFICE_TEST_LABOUR_BUDGET_DEBIT_ENABLED') === 'enabled'
            || getenv('OFFICE_TEST_LABOUR_SHIFT_AGGREGATE_ENABLED') === 'enabled') {
            throw new DomainException('Manual hours approval not released');
        }
        $reason = trim($reason);

        if ($reason === '' ||
            mb_strlen($reason,'UTF-8') > 1000) {
            throw new DomainException(
                'Motivatie voor goedkeuring vereist'
            );
        }

        if ($this->db->inTransaction()) {
            throw new \LogicException(
                'Approval transaction already active'
            );
        }

        $this->db->beginTransaction();

        try {
            $row = (new OfficeManualHoursReviewGuard(
                $this->db
            ))->verify($id,$reviewer,$revision);

            $allocation =
                (new OfficeManualHoursDailyAllocation(
                    $this->db
                ))->calculate(
                    (int)$row['person_id'],
                    $row['work_date'],
                    (int)$row['net_seconds']
                );

            $overtime =
                (new OfficeManualHoursOvertimeGuard(
                    $this->db
                ))->verify($row,$allocation);

            $now=gmdate('Y-m-d H:i:s');
            $evidence=OfficeApprovedHoursBooking::manualEvidence([
                'registration_id'=>$id,'registration_revision'=>$revision,
                'project_id'=>$row['project_id'],'person_id'=>$row['person_id'],
                'work_date'=>$row['work_date'],'net_seconds'=>$row['net_seconds'],
                'started_at_utc'=>$row['started_at_utc'],'ended_at_utc'=>$row['ended_at_utc'],
                'pause_minutes'=>$row['pause_minutes'],'created_by'=>$row['created_by'],'reason'=>$row['reason'],
                'regular_seconds'=>$allocation['regular_seconds'],'overtime_seconds'=>$allocation['overtime_seconds'],
                'reviewer_id'=>$reviewer,'decision_reason'=>$reason,'decided_at'=>$now
            ]);
            $json=json_encode($evidence,JSON_THROW_ON_ERROR);
            $q=$this->db->prepare("INSERT INTO office_inzet_manual_hours_decisions
                (registration_id,registration_revision,decision,reviewer_id,decision_reason,
                 regular_seconds,overtime_seconds,evidence_json,evidence_sha256,decided_at)
                VALUES (?,?,'approved',?,?,?,?,?,?,?)");
            $q->execute([$id,$revision,$reviewer,$reason,$allocation['regular_seconds'],
                $allocation['overtime_seconds'],$json,hash('sha256',$json),$now]);
            $decisionId=(int)$this->db->lastInsertId();
            $q=$this->db->prepare("UPDATE office_inzet_manual_hours
                SET status='approved',reviewed_by=?,reviewed_at=?,review_reason=?
                WHERE id=? AND status='pending' AND revision=?");
            $q->execute([$reviewer,$now,$reason,$id,$revision]);
            if ($q->rowCount()!==1) throw new DomainException('Registratie reeds beoordeeld');
            $bookingId=(new OfficeApprovedHoursBooking($this->db))->appendVerifiedManual($decisionId,$reviewer);
            (new OfficeApprovedHoursFinanceRouter($this->db))->postInsideTransaction($bookingId);
            $this->db->commit();
            return $bookingId;

        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
