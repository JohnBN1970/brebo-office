<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportCreateService
{
    public function __construct(
        private readonly OfficeReportDraftService $drafts
    ) {}

    public function create(
        string $actor,
        string $contextType,
        string $contextId,
        string $title,
        string $reportType
    ): array {
        $draft=OfficeReportFactory::create(
            $title,$reportType
        );

        $reportId='R-'.bin2hex(random_bytes(16));

        $revision=$this->drafts->save(
            $actor,
            $contextType,
            $contextId,
            $reportId,
            0,
            $draft
        );

        return [
            'report_id'=>$reportId,
            'revision'=>$revision,
            'title'=>$draft['title'],
            'report_type'=>$draft['report_type']
        ];
    }
}
