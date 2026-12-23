<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;
use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/../Finance/OfficeFinanceAccess.php';
require_once __DIR__.'/../Finance/Center/Ledger.php';
require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceReadSnapshot.php';
require_once __DIR__.'/PurchaseInvoiceLedgerReader.php';
require_once __DIR__.'/PurchaseInvoiceOrderReader.php';
require_once __DIR__.'/PurchaseInvoiceLedgerScope.php';
require_once __DIR__.'/PurchaseInvoiceReceiptReader.php';
require_once __DIR__.'/PurchaseInvoiceCombinedSnapshot.php';
require_once __DIR__.'/PurchaseInvoiceReceiptReconciliation.php';

final class PurchaseInvoiceFullSnapshot
{
    public function __construct(
        private readonly PDO $db,
        private readonly string $actor
    ) {}

    public function read(int $projectId): array
    {
        $access = new PurchaseInvoiceAccess(
            $this->db,$this->actor
        );

        if (!$access->allows($projectId,'read')) {
            throw new DomainException(
                'Project access denied.'
            );
        }

        return PurchaseInvoiceReadSnapshot::read(
            $this->db,
            function () use (
                $projectId,$access
            ): array {
                if (!$access->allows(
                    $projectId,'read'
                )) {
                    throw new DomainException(
                        'Project access denied.'
                    );
                }

                $ledger = new Ledger(
                    $this->db,$this->actor
                );

                $finance =
                    (new PurchaseInvoiceLedgerReader(
                        $ledger
                    ))->read($projectId);

                $procurement =
                    (new PurchaseInvoiceOrderReader(
                        $this->db,$ledger
                    ))->read($projectId);

                $proof =
                    (new PurchaseInvoiceLedgerScope(
                        $this->db,$this->actor
                    ))->verify(
                        $projectId,
                        $finance['postings']
                    );

                $financial =
                    PurchaseInvoiceCombinedSnapshot::assemble(
                        $projectId,
                        $finance,
                        $procurement,
                        $proof
                    );

                $receipts =
                    (new PurchaseInvoiceReceiptReader(
                        $this->db,$this->actor
                    ))->read($projectId);

                return
                    PurchaseInvoiceReceiptReconciliation::combine(
                        $projectId,
                        $financial,
                        $receipts
                    );
            }
        );
    }
}
