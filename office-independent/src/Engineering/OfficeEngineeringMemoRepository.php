<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use PDO;
use RuntimeException;

/**
 * Database-backed engineering memo drafts.
 * The caller must enforce authenticated Office permissions and CSRF protection.
 * Does not approve, send mail or modify technical release status.
 */
final class OfficeEngineeringMemoRepository
{
    public function __construct(private readonly PDO $db) {}

    public function createDraft(array $memo, string $operatorId): int
    {
        if (trim($operatorId) === '' || ($memo['status'] ?? '') !== 'draft'
            || empty($memo['questions']) || !is_array($memo['questions'])) {
            throw new RuntimeException('Ongeldig engineeringconcept of Office-operator');
        }
        $buildingId = filter_var($memo['building_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($buildingId)) {
            throw new RuntimeException('Engineeringconcept vereist een bestaand gebouw');
        }
        $this->db->beginTransaction();
        try {
            $buildingCheck = $this->db->prepare('SELECT id FROM office_buildings WHERE id = :building_id');
            $buildingCheck->execute([':building_id' => $buildingId]);
            if ($buildingCheck->fetchColumn() === false) {
                throw new RuntimeException('Engineeringconcept vereist een bestaand gebouw');
            }
            $stmt = $this->db->prepare('INSERT INTO office_engineering_memos
                (deal_id, project_id, building_id, revision, status, created_by)
                VALUES (:deal_id, :project_id, :building_id, :revision, :status, :created_by)');
            $stmt->execute([
                ':deal_id' => $memo['deal_id'] ?? null,
                ':project_id' => $memo['project_id'] ?? null,
                ':building_id' => $buildingId,
                ':revision' => (int) ($memo['revision'] ?? 1),
                ':status' => 'draft',
                ':created_by' => $operatorId,
            ]);
            $memoId = (int) $this->db->lastInsertId();
            $questionStmt = $this->db->prepare('INSERT INTO office_engineering_questions
                (memo_id, discipline, building_part_ref, question, source_ref, status)
                VALUES (:memo_id, :discipline, :building_part_ref, :question, :source_ref, :status)');
            foreach ($memo['questions'] as $question) {
                if (!is_array($question)
                    || !in_array($question['discipline'] ?? null, OfficeEngineeringReview::DISCIPLINES, true)
                    || trim((string) ($question['question'] ?? '')) === ''
                    || trim((string) ($question['source_ref'] ?? '')) === '') {
                    throw new RuntimeException('Ongeldige technische vraag');
                }
                $questionStmt->execute([
                    ':memo_id' => $memoId,
                    ':discipline' => $question['discipline'],
                    ':building_part_ref' => $question['building_part_id'] ?? null,
                    ':question' => $question['question'],
                    ':source_ref' => $question['source_ref'],
                    ':status' => 'open',
                ]);
            }
            $this->recordEvent($memoId, 'draft_created', $operatorId, [
                'question_count' => count($memo['questions']),
            ]);
            $this->db->commit();
            return $memoId;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Submit a persisted draft for independent review. The caller must enforce
     * Office edit rights, building access and CSRF before invoking this method.
     */
    public function submitForReview(int $memoId, int $buildingId, string $authenticatedOperatorId): void
    {
        if ($memoId < 1 || $buildingId < 1 || trim($authenticatedOperatorId) === '') {
            throw new RuntimeException('Memo, gebouw en Office-operator vereist');
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("UPDATE office_engineering_memos
                SET status = 'review'
                WHERE id = :id AND building_id = :building_id
                  AND status = 'draft' AND created_by = :actor");
            $stmt->execute([
                ':id' => $memoId,
                ':building_id' => $buildingId,
                ':actor' => $authenticatedOperatorId,
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Memo is niet bewerkbaar door deze opsteller of niet meer in concept');
            }
            $this->recordEvent($memoId, 'submitted_for_review', $authenticatedOperatorId, [
                'building_id' => $buildingId,
            ]);
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Authorize exactly one persisted review revision. Reviewer rights and
     * building access must be checked by the authenticated Office controller.
     * This method additionally enforces persisted author/reviewer separation.
     * It does not send mail or grant technical approval.
     */
    public function authorizeReview(
        int $memoId,
        int $buildingId,
        string $reviewerOperatorId,
        string $recipient,
        string $documentHash,
        bool $reviewerHasPermission
    ): void {
        if ($memoId < 1 || $buildingId < 1 || trim($reviewerOperatorId) === ''
            || !$reviewerHasPermission || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || !preg_match('/^[a-f0-9]{64}$/D', $documentHash)) {
            throw new RuntimeException('Ongeldige engineeringautorisatie');
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("UPDATE office_engineering_memos
                SET status = 'authorized', recipient = :recipient,
                    reviewer_operator_id = :reviewer, document_sha256 = :hash
                WHERE id = :id AND building_id = :building_id
                    AND status = 'review' AND created_by <> :author");
            $stmt->execute([
                ':recipient' => $recipient,
                ':reviewer' => $reviewerOperatorId,
                ':hash' => $documentHash,
                ':id' => $memoId,
                ':building_id' => $buildingId,
                ':author' => $reviewerOperatorId,
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Memo niet beoordeelbaar of vierogencontrole geweigerd');
            }
            $this->recordEvent($memoId, 'sending_authorized', $reviewerOperatorId, [
                'building_id' => $buildingId,
                'document_sha256' => $documentHash,
                'recipient' => $recipient,
            ]);
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Record evidence only after the existing Office mail dispatcher confirms
     * delivery. The caller must pass the dispatch receipt, not a user-entered
     * value. A hash mismatch or repeated receipt cannot advance the memo.
     */
    public function recordDispatchReceipt(
        int $memoId,
        int $buildingId,
        string $documentHash,
        string $deliveryReference,
        string $authenticatedOperatorId
    ): void {
        if ($memoId < 1 || $buildingId < 1
            || !preg_match('/^[a-f0-9]{64}$/D', $documentHash)
            || trim($deliveryReference) === '' || trim($authenticatedOperatorId) === '') {
            throw new RuntimeException('Ongeldig engineeringverzendbewijs');
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("UPDATE office_engineering_memos
                SET status = 'sent', delivery_reference = :delivery
                WHERE id = :id AND building_id = :building_id
                    AND status = 'authorized' AND document_sha256 = :hash
                    AND delivery_reference IS NULL");
            $stmt->execute([
                ':delivery' => $deliveryReference,
                ':id' => $memoId,
                ':building_id' => $buildingId,
                ':hash' => $documentHash,
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Verzendbewijs geweigerd: status, gebouw of documenthash wijkt af');
            }
            $this->recordEvent($memoId, 'delivery_recorded', $authenticatedOperatorId, [
                'building_id' => $buildingId,
                'document_sha256' => $documentHash,
                'delivery_reference' => $deliveryReference,
            ]);
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Record a sourced answer for a dispatched question. This is not a
     * technical approval; an independent reviewer must still assess it.
     */
    public function recordQuestionAnswer(
        int $memoId,
        int $questionId,
        int $buildingId,
        string $answer,
        string $sourceRef,
        string $authenticatedOperatorId
    ): void {
        if ($memoId < 1 || $questionId < 1 || $buildingId < 1
            || trim($answer) === '' || trim($sourceRef) === ''
            || trim($authenticatedOperatorId) === '') {
            throw new RuntimeException('Antwoord, bron, gebouw en Office-operator vereist');
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("UPDATE office_engineering_questions
                SET status = 'answered_pending_review'
                WHERE id = :question_id AND memo_id = :memo_id AND status = 'open'
                AND EXISTS (SELECT 1 FROM office_engineering_memos m
                    WHERE m.id = :parent_id AND m.building_id = :building_id
                    AND m.status IN ('sent','answered'))");
            $stmt->execute([
                ':question_id' => $questionId, ':memo_id' => $memoId,
                ':parent_id' => $memoId, ':building_id' => $buildingId,
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Vraag is niet verzonden, reeds beantwoord of hoort bij ander gebouw');
            }
            $memoUpdate = $this->db->prepare("UPDATE office_engineering_memos
                SET status = 'answered' WHERE id = :id AND building_id = :building_id
                AND status IN ('sent','answered')");
            $memoUpdate->execute([':id' => $memoId, ':building_id' => $buildingId]);
            $payload = json_encode(['answer' => trim($answer), 'source_ref' => trim($sourceRef)],
                JSON_THROW_ON_ERROR);
            $event = $this->db->prepare("INSERT INTO office_engineering_events
                (memo_id, question_id, event_type, actor_operator_id, source_ref, payload_json)
                VALUES (:memo_id, :question_id, 'answer_recorded', :actor, :source_ref, :payload)");
            $event->execute([
                ':memo_id' => $memoId, ':question_id' => $questionId,
                ':actor' => $authenticatedOperatorId, ':source_ref' => trim($sourceRef),
                ':payload' => $payload,
            ]);
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    /**
     * Independently approve a recorded technical answer.
     * The controller must derive actor, permission and building access from
     * the authenticated Office session; never accept them from POST fields.
     * The original answer actor is read from the persisted audit event.
     */
    public function approveQuestionAnswer(
        int $memoId,
        int $questionId,
        int $buildingId,
        string $authenticatedReviewerId,
        bool $canApproveEngineering
    ): void {
        if ($memoId < 1 || $questionId < 1 || $buildingId < 1
            || trim($authenticatedReviewerId) === '' || !$canApproveEngineering) {
            throw new RuntimeException('Technische antwoordgoedkeuring geweigerd');
        }
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare("SELECT q.id, q.status
                FROM office_engineering_questions q
                INNER JOIN office_engineering_memos m ON m.id = q.memo_id
                WHERE q.id = :question_id AND q.memo_id = :memo_id
                  AND m.building_id = :building_id AND m.status = 'answered'
                FOR UPDATE");
            $lock->execute([
                ':question_id' => $questionId, ':memo_id' => $memoId,
                ':building_id' => $buildingId,
            ]);
            $question = $lock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($question) || $question['status'] !== 'answered_pending_review') {
                throw new RuntimeException('Technisch antwoord is niet beoordeelbaar');
            }
            $origin = $this->db->prepare("SELECT actor_operator_id
                FROM office_engineering_events
                WHERE memo_id = :memo_id AND question_id = :question_id
                  AND event_type = 'answer_recorded'
                ORDER BY id DESC LIMIT 1");
            $origin->execute([':memo_id' => $memoId, ':question_id' => $questionId]);
            $author = trim((string) $origin->fetchColumn());
            if ($author === '' || hash_equals($author, trim($authenticatedReviewerId))) {
                throw new RuntimeException('Vierogencontrole: beantwoorder mag eigen antwoord niet goedkeuren');
            }
            $update = $this->db->prepare("UPDATE office_engineering_questions
                SET status = 'answer_approved'
                WHERE id = :question_id AND memo_id = :memo_id
                  AND status = 'answered_pending_review'");
            $update->execute([':question_id' => $questionId, ':memo_id' => $memoId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Technisch antwoord is al beoordeeld');
            }
            $payload = json_encode(['building_id' => $buildingId, 'answer_actor' => $author],
                JSON_THROW_ON_ERROR);
            $event = $this->db->prepare("INSERT INTO office_engineering_events
                (memo_id, question_id, event_type, actor_operator_id, payload_json)
                VALUES (:memo_id, :question_id, 'answer_approved', :actor, :payload)");
            $event->execute([
                ':memo_id' => $memoId, ':question_id' => $questionId,
                ':actor' => trim($authenticatedReviewerId), ':payload' => $payload,
            ]);
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    /**
     * Close a dispatched RFI only after every technical answer has been
     * independently approved. Does not grant technical release.
     * Caller must enforce project rights, building access and CSRF.
     */
    public function closeAfterApprovedAnswers(
        int $memoId,
        int $buildingId,
        string $authenticatedOperatorId
    ): void {
        if ($memoId < 1 || $buildingId < 1 || trim($authenticatedOperatorId) === '') {
            throw new RuntimeException('Ongeldige RFI-afsluiting');
        }
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare("SELECT id, status FROM office_engineering_memos
                WHERE id = :id AND building_id = :building_id FOR UPDATE");
            $lock->execute([':id' => $memoId, ':building_id' => $buildingId]);
            $memo = $lock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($memo) || $memo['status'] !== 'answered') {
                throw new RuntimeException('RFI is niet gereed voor afsluiting');
            }
            $count = $this->db->prepare("SELECT COUNT(*) AS total,
                SUM(CASE WHEN status = 'answer_approved' THEN 1 ELSE 0 END) AS approved
                FROM office_engineering_questions WHERE memo_id = :memo_id");
            $count->execute([':memo_id' => $memoId]);
            $result = $count->fetch(PDO::FETCH_ASSOC);
            if (!is_array($result) || (int)$result['total'] < 1
                || (int)$result['total'] !== (int)$result['approved']) {
                throw new RuntimeException('Niet alle RFI-antwoorden zijn goedgekeurd');
            }
            $update = $this->db->prepare("UPDATE office_engineering_memos
                SET status = 'closed'
                WHERE id = :id AND building_id = :building_id AND status = 'answered'");
            $update->execute([':id' => $memoId, ':building_id' => $buildingId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('RFI-afsluiting geweigerd');
            }
            $this->recordEvent($memoId, 'rfi_closed', trim($authenticatedOperatorId), [
                'building_id' => $buildingId,
                'approved_questions' => (int)$result['approved'],
            ]);
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    /** @return array<string,mixed>|null */
    public function find(int $memoId): ?array
    {
        if ($memoId < 1) {
            throw new RuntimeException('Ongeldig memonummer');
        }
        $stmt = $this->db->prepare('SELECT * FROM office_engineering_memos WHERE id = :id');
        $stmt->execute([':id' => $memoId]);
        $memo = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($memo)) {
            return null;
        }
        $questions = $this->db->prepare('SELECT * FROM office_engineering_questions
            WHERE memo_id = :memo_id ORDER BY id ASC');
        $questions->execute([':memo_id' => $memoId]);
        $memo['questions'] = $questions->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $memo;
    }

    /** @return list<array<string,mixed>> */
    public function listForProject(int $projectId, int $limit = 50): array
    {
        if ($projectId < 1) {
            throw new RuntimeException('Ongeldig project');
        }
        $limit = max(1, min(200, $limit));
        $stmt = $this->db->prepare('SELECT id, deal_id, project_id, building_id,
            revision, status, recipient, created_at, updated_at
            FROM office_engineering_memos WHERE project_id = :project_id
            ORDER BY updated_at DESC, id DESC LIMIT '.$limit);
        $stmt->execute([':project_id' => $projectId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Deal view of building-owned history. Caller must authorize the Deal and building. */
    public function listForDealAndBuilding(int $dealId, int $buildingId, int $limit = 50): array
    {
        if ($dealId < 1 || $buildingId < 1) {
            throw new RuntimeException('Deal en gebouw vereist');
        }
        $limit = max(1, min(200, $limit));
        $stmt = $this->db->prepare('SELECT id, deal_id, project_id, building_id,
            revision, status, recipient, created_at, updated_at
            FROM office_engineering_memos
            WHERE deal_id = :deal_id AND building_id = :building_id
            ORDER BY updated_at DESC, id DESC LIMIT '.$limit);
        $stmt->execute([':deal_id' => $dealId, ':building_id' => $buildingId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Building-owned history across Deals and projects. Caller verifies building access. */
    public function listForBuilding(int $buildingId, int $limit = 100): array
    {
        if ($buildingId < 1) {
            throw new RuntimeException('Ongeldig gebouw');
        }
        $limit = max(1, min(200, $limit));
        $stmt = $this->db->prepare('SELECT id, deal_id, project_id, building_id,
            revision, status, recipient, created_at, updated_at
            FROM office_engineering_memos WHERE building_id = :building_id
            ORDER BY updated_at DESC, id DESC LIMIT '.$limit);
        $stmt->execute([':building_id' => $buildingId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function recordEvent(int $memoId, string $event, string $operatorId, array $payload): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $stmt = $this->db->prepare('INSERT INTO office_engineering_events
            (memo_id, event_type, actor_operator_id, payload_json)
            VALUES (:memo_id, :event_type, :actor_operator_id, :payload_json)');
        $stmt->execute([
            ':memo_id' => $memoId,
            ':event_type' => $event,
            ':actor_operator_id' => $operatorId,
            ':payload_json' => $json,
        ]);
    }
}
