<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

require_once __DIR__.'/OfficeReportIssuanceService.php';

final class OfficeReportIssuanceHandler
{
    public function __construct(
        private readonly OfficeReportIssuanceService $service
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

        if (!is_string($token)
            || !preg_match('/^[a-f0-9]{64}$/D',$csrf)
            || !hash_equals($csrf,$token)) {
            return [403,['error'=>'invalid_csrf']];
        }

        if ($type!=='project'
            || ($post['approval_action']??null)!=='issue') {
            return [400,['error'=>'invalid_issuance_action']];
        }

        $revision=filter_var(
            $post['revision']??null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        if ($revision===false) {
            return [400,['error'=>'invalid_revision']];
        }

        try {
            return [
                200,
                $this->service->issue(
                    $actor,$id,$report,$revision
                )
            ];
        } catch (\InvalidArgumentException $error) {
            return [400,['error'=>'invalid_issuance_context']];
        } catch (\RuntimeException $error) {
            $code=$error->getMessage();

            $status=match ($code) {
                'approval_access_denied',
                'report_access_denied',
                'report_context_access_denied',
                'project_access_denied'=>403,

                'report_issuance_disabled'=>404,

                'report_revision_changed',
                'report_not_approved',
                'approved_snapshot_changed',
                'approved_photo_manifest_changed',
                'approval_manifest_missing'=>409,

                default=>503
            };

            return [
                $status,
                ['error'=>$status===503
                    ?'issuance_unavailable'
                    :$code]
            ];
        }
    }
}
