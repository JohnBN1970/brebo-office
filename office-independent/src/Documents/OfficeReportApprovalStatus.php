<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportApprovalStatus
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly OfficeReportContextGate $gate
    ) {}

    public function read(
        string $actor,
        string $type,
        string $id,
        string $report,
        int $revision
    ):array {
        $this->gate->requireAccess(
            $actor,$type,$id,'read'
        );

        $query=$this->pdo->prepare(
            'SELECT status,revision,submitted_by,
                    submitted_at,reviewed_by,
                    reviewed_at,review_comment
             FROM office_report_approvals
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision=?'
        );

        $query->execute([
            $type,$id,$report,$revision
        ]);

        $row=$query->fetch(\PDO::FETCH_ASSOC);

        return $row?:[
            'status'=>'draft',
            'revision'=>$revision
        ];
    }
}
