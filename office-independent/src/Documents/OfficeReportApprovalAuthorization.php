<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportApprovalAuthorization
{
    public function __construct(
        private readonly OfficeReportContextGate $gate,
        private readonly \Closure $hasPermission
    ) {}

    public function requireAccess(
        string $actor,
        string $type,
        string $id,
        string $action
    ):void {
        $permission=match ($action) {
            'submit'=>'report.submit',
            'review'=>'report.review',
            'issue'=>'report.issue',
            default=>throw new \RuntimeException(
                'approval_access_denied'
            )
        };

        $this->gate->requireAccess(
            $actor,$type,$id,
            $action==='submit'?'edit':'read'
        );

        if (($this->hasPermission)(
            $actor,$permission,$type,$id
        )!==true) {
            throw new \RuntimeException(
                'approval_access_denied'
            );
        }

        if ($action==='issue') {
            $this->gate->requireAccess(
                $actor,$type,$id,'export'
            );
        }
    }

    public static function requireIndependentReviewer(
        string $reviewer,
        string $author,
        string $submitter
    ):void {
        foreach ([$reviewer,$author,$submitter] as $actor) {
            if (!preg_match('/^[1-9][0-9]*$/D',$actor)) {
                throw new \RuntimeException(
                    'invalid_approval_actor'
                );
            }
        }

        if ($reviewer===$author || $reviewer===$submitter) {
            throw new \RuntimeException(
                'four_eyes_required'
            );
        }
    }
}
