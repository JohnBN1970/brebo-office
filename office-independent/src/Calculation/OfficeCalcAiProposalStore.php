<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use PDO;
use Closure;
use DomainException;
use Throwable;

final class OfficeCalcAiProposalStore
{
    public function __construct(
        private readonly PDO $db,
        private readonly Closure $authorize
    ) {}

    private function access(int $actor, int $draft): void
    {
        if ($actor < 1 || $draft < 1
            || ($this->authorize)($actor, $draft) !== true) {
            throw new DomainException('AI proposal access denied');
        }
    }

    private function transaction(Closure $operation): mixed
    {
        if ($this->db->inTransaction()) {
            throw new DomainException('Outer transaction denied');
        }

        $this->db->beginTransaction();

        try {
            $result = $operation();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function event(
        string $id,
        string $event,
        int $actor,
        array $details
    ): void {
        $q = $this->db->prepare(
            'INSERT INTO office_calc_ai_proposal_events
            (proposal_id,event_type,actor_id,details)
            VALUES (?,?,?,?)'
        );

        $q->execute([
            $id,
            $event,
            $actor,
            json_encode($details, JSON_THROW_ON_ERROR)
        ]);
    }

    public function create(
        int $actor,
        int $draft,
        string $revision,
        string $original,
        array $input
    ): string {
        $this->access($actor, $draft);

        $proposal = OfficeCalcAiProposal::validate($input);

        if (!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,4})?$/D', $original)
            || trim($revision) === ''
            || strlen($revision) > 128) {
            throw new DomainException('Invalid proposal context');
        }

        return $this->transaction(function () use (
            $actor, $draft, $revision, $original, $proposal
        ): string {
            $id = bin2hex(random_bytes(16));

            $q = $this->db->prepare(
                'INSERT INTO office_calc_ai_proposals
                (id,draft_id,line_id,revision_token,
                 field_name,original_value,proposed_value,
                 reason,source_reference,requested_by)
                VALUES (?,?,?,?,?,?,?,?,?,?)'
            );

            $q->execute([
                $id,
                $draft,
                $proposal['line_id'],
                $revision,
                $proposal['field'],
                $original,
                $proposal['proposed_value'],
                $proposal['reason'],
                $proposal['source'],
                $actor
            ]);

            $this->event($id, 'created', $actor, $proposal);

            return $id;
        });
    }

    public function list(int $actor, int $draft): array
    {
        $this->access($actor, $draft);

        $q = $this->db->prepare(
            'SELECT * FROM office_calc_ai_proposals
             WHERE draft_id=?
             ORDER BY created_at DESC,id DESC
             LIMIT 200'
        );

        $q->execute([$draft]);

        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function review(
        int $actor,
        int $draft,
        string $id,
        string $revision,
        string $decision,
        ?string $value,
        string $reason
    ): void {
        $this->access($actor, $draft);

        if (!preg_match('/^[a-f0-9]{32}$/D', $id)
            || !in_array($decision,
                ['accepted','adjusted','rejected'], true)
            || trim($reason) === ''
            || strlen($reason) > 1000) {
            throw new DomainException('Invalid review');
        }

        $this->transaction(function () use (
            $actor, $draft, $id, $revision,
            $decision, $value, $reason
        ): void {
            $q = $this->db->prepare(
                'SELECT * FROM office_calc_ai_proposals
                 WHERE id=? AND draft_id=? FOR UPDATE'
            );

            $q->execute([$id, $draft]);
            $row = $q->fetch(PDO::FETCH_ASSOC);

            if (!$row || $row['status'] !== 'pending') {
                throw new DomainException('Proposal unavailable');
            }

            if ($decision !== 'rejected'
                && !hash_equals($row['revision_token'], $revision)) {
                throw new DomainException('Proposal revision conflict');
            }

            $reviewed = match ($decision) {
                'accepted' => (string)$row['proposed_value'],
                'adjusted' => $value,
                'rejected' => null
            };

            if ($decision !== 'rejected') {
                OfficeCalcAiProposal::validate([
                    'line_id' => $row['line_id'],
                    'field' => $row['field_name'],
                    'proposed_value' => $reviewed,
                    'reason' => $reason,
                    'source' => $row['source_reference']
                ]);
            }

            $q = $this->db->prepare(
                'UPDATE office_calc_ai_proposals
                 SET status=?,reviewed_value=?,reviewed_by=?,
                     reviewed_at=CURRENT_TIMESTAMP(6),
                     review_reason=?
                 WHERE id=? AND draft_id=? AND status=?'
            );

            $q->execute([
                $decision,
                $reviewed,
                $actor,
                $reason,
                $id,
                $draft,
                'pending'
            ]);

            if ($q->rowCount() !== 1) {
                throw new DomainException('Review conflict');
            }

            $this->event($id, $decision, $actor, [
                'reviewed_value' => $reviewed,
                'reason' => $reason
            ]);
        });
    }
}
