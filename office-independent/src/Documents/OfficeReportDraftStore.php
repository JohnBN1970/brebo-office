<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

/**
 * Implementations must scope every operation to the dossier and atomically
 * compare the expected revision before appending an immutable revision.
 */
interface OfficeReportDraftStore
{
    public function read(string $contextType, string $contextId, string $reportId): ?array;

    /**
     * Return the committed revision; reject stale expected revisions.
     * Revision zero denotes creation only.
     */
    public function append(string $contextType, string $contextId, string $reportId,
        int $expectedRevision, string $actor, array $draft): int;
}
