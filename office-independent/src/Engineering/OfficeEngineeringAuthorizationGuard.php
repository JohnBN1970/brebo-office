<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use RuntimeException;

/**
 * Server-side authorization guard. Caller must obtain these values from the
 * authenticated Office session and persisted memo, never from POST fields.
 * This guard does not send mail or persist approval.
 */
final class OfficeEngineeringAuthorizationGuard
{
    public static function requireReviewer(
        array $persistedMemo,
        string $authenticatedOperatorId,
        bool $canApproveEngineering,
        int $expectedBuildingId
    ): void {
        $actor = trim($authenticatedOperatorId);
        $author = trim((string) ($persistedMemo['created_by'] ?? ''));
        $buildingId = filter_var($persistedMemo['building_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$canApproveEngineering || $actor === '' || $author === ''
            || $buildingId === false || $buildingId < 1
            || $expectedBuildingId < 1 || $buildingId !== $expectedBuildingId) {
            throw new RuntimeException('Engineeringautorisatie geweigerd: rechten, gebouw of identiteit ontbreken');
        }
        if (hash_equals($author, $actor)) {
            throw new RuntimeException('Vierogencontrole: opsteller mag eigen memo niet autoriseren');
        }
        if (($persistedMemo['status'] ?? '') !== 'review') {
            throw new RuntimeException('Engineeringmemo staat niet ter beoordeling');
        }
    }
}
