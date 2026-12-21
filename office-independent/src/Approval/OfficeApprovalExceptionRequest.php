<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

/**
 * Immutable data for an exception REQUEST, not an approval or a release grant.
 * A caller must separately authenticate and authorize the requester, read the
 * current revision from server-owned state and persist an audit event.
 * This value object is deliberately not connected to any workflow transition.
 */
final class OfficeApprovalExceptionRequest
{
    public readonly string $process;
    public readonly int $projectId;
    public readonly int $revision;
    public readonly int $requesterId;
    public readonly string $reason;
    public readonly \DateTimeImmutable $requestedAt;

    public function __construct(
        string $process,
        int $projectId,
        int $revision,
        int $requesterId,
        string $reason,
        \DateTimeImmutable $requestedAt
    ) {
        // Initial request scope is project start only. No implicit inclusion
        // of other processes known by the central approval policy.
        if ($process !== 'project_start') {
            throw new \DomainException('Unsupported exception request process');
        }
        if ($projectId < 1 || $revision < 1 || $requesterId < 1) {
            throw new \DomainException('Project, revision and requester required');
        }
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 2000 || preg_match('//u', $reason) !== 1
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reason) === 1
            || preg_match('/\S/u', $reason) !== 1) {
            throw new \DomainException('Valid reason required');
        }
        $this->process = $process;
        $this->projectId = $projectId;
        $this->revision = $revision;
        $this->requesterId = $requesterId;
        $this->reason = $reason;
        $this->requestedAt = $requestedAt->setTimezone(new \DateTimeZone('UTC'));
    }

    /** Structured request event; not evidence of authorization or persistence. */
    public function auditData(): array
    {
        return [
            'event' => 'approval_exception_requested',
            'process' => $this->process,
            'project_id' => $this->projectId,
            'revision' => $this->revision,
            'requester_id' => $this->requesterId,
            'reason' => $this->reason,
            'requested_at' => $this->requestedAt->format('Y-m-d\\TH:i:s.u\\Z'),
        ];
    }
}
