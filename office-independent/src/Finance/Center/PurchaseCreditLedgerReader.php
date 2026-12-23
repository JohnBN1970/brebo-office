<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

require_once __DIR__.'/Ledger.php';
require_once __DIR__.'/PurchaseCreditOriginal.php';

final class PurchaseCreditLedgerReader
{
    public function __construct(
        private readonly Ledger $ledger
    ) {}

    public function readOriginal(
        int $postingId,
        int $projectId,
        int $supplierId
    ): array {
        if (min($postingId,$projectId,$supplierId) < 1) {
            throw new DomainException(
                'Invalid credit reference.'
            );
        }

        $this->ledger->authorize();
        $this->ledger->project($projectId);

        return self::selectOriginal(
            $postingId,
            $projectId,
            $supplierId,
            $this->ledger->postings()
        );
    }

    public static function selectOriginal(
        int $postingId,
        int $projectId,
        int $supplierId,
        array $authorizedPostings
    ): array {
        if (min($postingId,$projectId,$supplierId) < 1) {
            throw new DomainException(
                'Invalid credit reference.'
            );
        }

        $original = null;

        foreach ($authorizedPostings as $posting) {
            if ((int)($posting['id'] ?? 0)
                !== $postingId) {
                continue;
            }

            if ($original !== null) {
                throw new DomainException(
                    'Duplicate original posting.'
                );
            }

            $original = $posting;
        }

        if ($original === null) {
            throw new DomainException(
                'Original posting unavailable.'
            );
        }

        $result = PurchaseCreditOriginal::validate(
            $original,
            $projectId,
            $supplierId
        );

        $result['source_mode'] =
            'authorized_ledger_projection';

        $result['credit_history_complete'] = false;
        $result['booking_authorized'] = false;

        return $result;
    }
}
