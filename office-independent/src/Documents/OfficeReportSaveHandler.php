<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class OfficeReportSaveHandler
{
    public function __construct(
        private readonly OfficeReportDraftService $service,
        private readonly Closure $verifyCsrf
    ) {}

    /** Actor and dossier identifiers must be resolved by the authenticated Office route. */
    public function handle(string $actor, string $type, string $id, string $reportId,
        string $csrf, string $body): array
    {
        if ($actor === '' || $csrf === '' || ($this->verifyCsrf)($actor, $csrf) !== true) {
            return [403, ['error' => 'forbidden']];
        }
        if (strlen($body) > 2000000) {
            return [413, ['error' => 'draft_too_large']];
        }
        try {
            $input = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($input) || !is_int($input['expected_revision'] ?? null)
                || !is_array($input['draft'] ?? null)) {
                throw new InvalidArgumentException('invalid_request');
            }
            $revision = $this->service->save($actor, $type, $id, $reportId,
                $input['expected_revision'], $input['draft']);
            return [200, ['revision' => $revision]];
        } catch (JsonException | InvalidArgumentException $e) {
            return [400, ['error' => 'invalid_request']];
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'report_revision_locked') {
                return [409, ['error' => 'report_revision_locked']];
            }
            if ($e->getMessage() === 'report_deal_locked') {
                return [409, ['error' => 'report_deal_locked']];
            }
            if ($e->getMessage() === 'report_revision_conflict') {
                return [409, ['error' => 'revision_conflict']];
            }
            if ($e->getMessage() === 'report_context_access_denied') {
                return [403, ['error' => 'forbidden']];
            }
            throw $e;
        }
    }
}
