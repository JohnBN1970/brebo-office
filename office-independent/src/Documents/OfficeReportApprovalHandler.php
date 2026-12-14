<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportApprovalHandler
{
    public function __construct(
        private readonly OfficeReportApprovalService $service
    ) {}

    public function handle(
        string $actor,
        string $type,
        string $id,
        string $report,
        array $post,
        string $csrf
    ):array {
        $token=$post['csrf']??null;

        if (strlen($csrf)!==64
            || !ctype_xdigit($csrf)
            || !is_string($token)
            || !hash_equals($csrf,$token)) {
            return [403,['error'=>'invalid_csrf']];
        }

        $action=$post['approval_action']??null;

        if (!is_string($action)
            || !in_array(
                $action,['submit','approve','reject'],true
            )) {
            return [400,['error'=>'invalid_action']];
        }

        $revision=filter_var(
            $post['revision']??null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        $comment=$post['comment']??'';
        $expected=$type==='building'?($post['snapshot_hash']??null):null;
        if($type==='building'&&(!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected)))
            return [400,['error'=>'invalid_approval_request']];

        if ($revision===false
            || !is_string($comment)
            || strlen($comment)>16000) {
            return [400,['error'=>'invalid_request']];
        }

        try {
            $result=match ($action) {
                'submit'=>$this->service->submit(
                    $actor,$type,$id,$report,$revision,$expected
                ),
                'approve','reject'=>$this->service->review(
                    $actor,$type,$id,$report,$revision,
                    $action==='approve',$comment,$expected
                )
            };

            return [200,$result];

        } catch (\InvalidArgumentException $error) {
            return [400,['error'=>'invalid_approval_request']];

        } catch (\RuntimeException $error) {
            $code=match ($error->getMessage()) {
                'approval_access_denied',
                'report_context_access_denied',
                'four_eyes_required'=>403,

                'report_approval_disabled'=>404,

                'report_revision_changed',
                'approval_not_found',
                'approval_conflict',
                'invalid_review_status',
                'report_revision_locked',
                'maintenance_pdf_archive_required'=>409,

                default=>503
            };

            return [$code,[
                'error'=>$code===503
                    ?'approval_unavailable'
                    :$error->getMessage()
            ]];
        }
    }
}
