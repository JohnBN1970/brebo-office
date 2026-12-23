<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/PurchaseInvoiceLedgerReader.php';
require_once __DIR__.'/PurchaseInvoiceOrderReader.php';
require_once __DIR__.'/PurchaseInvoiceProjectService.php';
require_once __DIR__.'/PurchaseInvoiceVerifiedMatching.php';

final class PurchaseInvoiceRuntimeReader
{
    private readonly PurchaseInvoiceLedgerReader $finance;
    private readonly PurchaseInvoiceOrderReader $procurement;

    public function __construct(
        PDO $db,
        string $authenticatedActor
    ) {
        if (trim($authenticatedActor) === '') {
            throw new \InvalidArgumentException(
                'Authenticated actor required.'
            );
        }

        $ledger = new Ledger(
            $db,
            $authenticatedActor
        );

        $this->finance =
            new PurchaseInvoiceLedgerReader($ledger);

        $this->procurement =
            new PurchaseInvoiceOrderReader(
                $db,
                $ledger
            );
    }

    public function read(int $projectId): array
    {
        $finance = $this->finance->read($projectId);

        $procurement =
            $this->procurement->read($projectId);

        return self::combine(
            $projectId,
            $finance,
            $procurement
        );
    }

    public static function combine(
        int $projectId,
        array $finance,
        array $procurement
    ): array {
        if ($projectId < 1 ||
            ($finance['project_id'] ?? null)
                !== $projectId ||
            ($procurement['project_id'] ?? null)
                !== $projectId) {
            throw new \DomainException(
                'Project source mismatch.'
            );
        }

        // No guessed supplier mapping or document evidence.
        // These are connected in batch 5A.2.

        $result = PurchaseInvoiceProjectService::project(
            $projectId,
            $finance['postings'],
            $procurement['rows'],
            [],
            [],
            []
        );

        $result['source_mode'] =
            'authorized_read_only';

        $result['document_verification_complete'] =
            false;

        $result['supplier_mapping_complete'] =
            false;

        $result['forecast_ready'] = false;

        return $result;
    }

    /**
     * Internal reviewed-source projection.
     * Never pass HTTP request data into this method.
     */
    public static function combineReviewed(
        int $projectId,
        array $finance,
        array $procurement,
        array $relations,
        array $suppliers,
        array $supplierLinks,
        array $allocations,
        array $documents
    ): array {
        return PurchaseInvoiceVerifiedMatching::project(
            $projectId,
            $finance,
            $procurement,
            $relations,
            $suppliers,
            $supplierLinks,
            $allocations,
            $documents
        );
    }

}
