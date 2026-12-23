<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;
use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/../Finance/Center/Ledger.php';
require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceLedgerReader.php';
require_once __DIR__.'/PurchaseInvoiceLedgerScope.php';
require_once __DIR__.'/PurchaseInvoiceReadSnapshot.php';

final class PurchaseInvoiceFinancialSnapshot
{
    public function __construct(
        private PDO $db,
        private string $actor
    ) {}

    public function read(int $projectId): array
    {
        $access = new PurchaseInvoiceAccess(
            $this->db,$this->actor
        );

        if ($projectId <= 0 ||
            !$access->allows($projectId,'read')) {
            throw new DomainException(
                'Project access denied.'
            );
        }

        return PurchaseInvoiceReadSnapshot::read(
            $this->db,
            function () use ($projectId,$access): array {
                if (!$access->allows($projectId,'read')) {
                    throw new DomainException(
                        'Project access denied.'
                    );
                }

                $ledger = new Ledger(
                    $this->db,$this->actor
                );

                $reader =
                    new PurchaseInvoiceLedgerReader(
                        $ledger
                    );

                $finance = $reader->read($projectId);

                $scope =
                    new PurchaseInvoiceLedgerScope(
                        $this->db,$this->actor
                    );

                $proof = $scope->verify(
                    $projectId,
                    $finance['postings']
                );

                return [
                    'project_id' => $projectId,
                    'finance' => $finance,
                    'proof' => $proof,
                    'finance_complete' => false,
                    'forecast_ready' => false,
                ];
            }
        );
    }
}
