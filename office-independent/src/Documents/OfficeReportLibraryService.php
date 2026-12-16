<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportLibraryService
{
    public function __construct(
        private readonly OfficeReportContextGate $gate,
        private readonly OfficePdoReportDraftStore $store
    ) {}

    public function listReports(
        string $actor,
        string $contextType,
        string $contextId
    ): array {
        $this->gate->requireAccess(
            $actor,$contextType,$contextId,'read'
        );

        return $this->store->listReports(
            $contextType,$contextId
        );
    }
}
