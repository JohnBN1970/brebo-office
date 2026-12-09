<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

use Brebo\Office\Intake\OfficeDisciplineCatalog;

/**
 * Side-effect-free boundary after an explicitly verified upstream field mapping.
 * It deliberately does not guess the 12Build response schema or import CRM data.
 *
 * A later adapter still needs confirmed authentication, response/pagination and
 * credential contracts, bounded transport, an authorized caller and a durable
 * sync/review record retaining provider + external_id. Persistence must use the
 * existing canonical repository's unique (source, source_request_id) contract.
 * No GET screen may fetch remote data or treat a draft as a completed sync.
 */
final class OfficeTwelveBuildIntakeDraft
{
    /**
     * $invitation is a normalized record, not an assumed remote JSON shape.
     * It must contain external_id and title. All other fields are ignored.
     * $manualDisciplines must come from explicit operator classification; source
     * text and upstream fields never select a discipline or a local identity.
     *
     * request_id v1 = "twelvebuild:" + sha256("12build:" + exact external_id).
     * This stable 76-byte identity fits the existing 80-byte intake contract,
     * preserves case/leading zeroes through the hash and is independent of title
     * changes. Do not change this algorithm without an identity migration plan.
     */
    public static function fromMappedInvitation(array $invitation, array $manualDisciplines = []): array
    {
        $externalId = $invitation['external_id'] ?? null;
        if (!is_string($externalId) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $externalId)) {
            throw new \InvalidArgumentException('invalid_twelvebuild_external_id');
        }
        $title = $invitation['title'] ?? null;
        if (!is_string($title) || !mb_check_encoding($title, 'UTF-8') || trim($title) === ''
            || mb_strlen($title, 'UTF-8') > 255 || preg_match('/[\x00-\x1f\x7f]/', $title)) {
            throw new \InvalidArgumentException('invalid_twelvebuild_title');
        }
        require_once dirname(__DIR__, 2).'/Intake/OfficeDisciplineCatalog.php';
        $disciplines = $manualDisciplines === [] ? [] : OfficeDisciplineCatalog::validate($manualDisciplines);
        $sourceKey = '12build:'.$externalId;
        $requestId = 'twelvebuild:'.hash('sha256', $sourceKey);

        return [
            'provider' => '12build',
            'source' => 'twelvebuild',
            'external_id' => $externalId,
            'source_key' => $sourceKey,
            'request_id' => $requestId,
            'title' => $title,
            'status' => 'review_required',
            'discipline_review_required' => $disciplines === [],
            'identity_review_required' => true,
            'manual_disciplines' => $disciplines,
            // An unclassified remote record cannot reach the canonical adapter.
            // Even a classified envelope contains no inferred identity/attribution.
            'envelope' => $disciplines === [] ? null : [
                'source' => 'twelvebuild',
                'request_id' => $requestId,
                'disciplines' => $disciplines,
                'relation_id' => null,
                'building_id' => null,
            ],
        ];
    }
}
