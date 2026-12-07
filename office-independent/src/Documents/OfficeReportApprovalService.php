<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportApprovalService
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly OfficeReportApprovalAuthorization $auth,
        private readonly ?\Closure $resolvePhotoBytes=null
    ) {}

    private function execute(
        string $actor,
        string $type,
        string $id,
        string $report,
        int $revision,
        string $action,
        \Closure $operation
    ):array {
        if (getenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED')!=='enabled'
            || getenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED')!=='enabled') {
            throw new \RuntimeException('report_approval_disabled');
        }

        // Approval is performed in the project dossier.
        if ($type!=='project') {
            throw new \RuntimeException('approval_access_denied');
        }

        if (!preg_match('/^[1-9][0-9]*$/D',$actor)
            || !preg_match('/^[1-9][0-9]*$/D',$id)
            || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$report)
            || $revision<1) {
            throw new \InvalidArgumentException('invalid_approval_request');
        }

        if ($this->pdo->inTransaction()) {
            throw new \RuntimeException('report_transaction_conflict');
        }

        $this->pdo->beginTransaction();

        try {
            $this->auth->requireAccess(
                $actor,$type,$id,$action
            );

            $store=new OfficeReportApprovalStore(
                $this->pdo,$this->resolvePhotoBytes
            );

            $result=$operation($store);

            $this->pdo->commit();

            return $result;

        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    public function submit(
        string $actor,
        string $type,
        string $id,
        string $report,
        int $revision
    ):array {
        return $this->execute(
            $actor,$type,$id,$report,$revision,'submit',
            static fn(OfficeReportApprovalStore $store):array =>
                $store->submit(
                    $type,$id,$report,$revision,$actor
                )
        );
    }

    public function review(
        string $actor,
        string $type,
        string $id,
        string $report,
        int $revision,
        bool $approved,
        string $comment=''
    ):array {
        return $this->execute(
            $actor,$type,$id,$report,$revision,'review',
            static fn(OfficeReportApprovalStore $store):array =>
                $store->review(
                    $type,$id,$report,$revision,
                    $actor,$approved,$comment
                )
        );
    }
}
