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
            'SELECT status,revision,snapshot_hash,submitted_by,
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

        if ($row
            && $row['status']==='approved'
            && $type==='project'
            && getenv('OFFICE_TEST_REPORT_ISSUANCE_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED')==='enabled') {

            $issued=$this->pdo->prepare(
                'SELECT report_number,document_id,
                        issued_at,issued_by,pdf_hash
                 FROM office_report_issuances
                 WHERE project_id=? AND report_id=?
                   AND revision=?'
            );

            $issued->execute([$id,$report,$revision]);

            $receipt=$issued->fetch(\PDO::FETCH_ASSOC);

            if ($receipt) {
                $row=array_merge($row,$receipt);
                $row['status']='issued';
            }
        }

        return $row?:[
            'status'=>'draft',
            'revision'=>$revision
        ];
    }
}
