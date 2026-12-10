<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use InvalidArgumentException;

final class OfficeReportDraftService
{
    public function __construct(
        private readonly OfficeReportContextGate $gate,
        private readonly OfficeReportDraftStore $store
    ) {}

    public function read(string $actor, string $type, string $id, string $reportId): ?array
    {
        $this->gate->requireAccess($actor, $type, $id, 'read');
        $this->validateId($reportId);
        return $this->store->read($type, $id, $reportId);
    }

    public function save(string $actor, string $type, string $id, string $reportId,
        int $expectedRevision, array $draft): int
    {
        $this->gate->requireAccess($actor, $type, $id, 'edit');
        $this->validateId($reportId);
        if ($expectedRevision < 0 || ($draft['schema_version'] ?? null) !== 1
            || ($draft['status'] ?? null) !== 'draft'
            || !is_array($draft['chapters'] ?? null)) {
            throw new InvalidArgumentException('invalid_report_draft');
        }
        require_once __DIR__.'/OfficeReportTemplates.php';
        require_once __DIR__.'/OfficeReportDraftValidator.php';
        OfficeReportDraftValidator::validate($draft);
        return $this->store->append($type, $id, $reportId, $expectedRevision, $actor, $draft);
    }

    private function validateId(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id)) {
            throw new InvalidArgumentException('invalid_report_id');
        }
    }
}
