<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;
use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/../Finance/Center/Ledger.php';
require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceReadSnapshot.php';
require_once __DIR__.'/PurchaseInvoiceLedgerReader.php';
require_once __DIR__.'/PurchaseInvoiceLedgerScope.php';
require_once __DIR__.'/PurchaseInvoiceOrderReader.php';

final class PurchaseInvoiceCombinedSnapshot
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

                $financeReader =
                    new PurchaseInvoiceLedgerReader(
                        $ledger
                    );

                $orderReader =
                    new PurchaseInvoiceOrderReader(
                        $this->db,$ledger
                    );

                $finance =
                    $financeReader->read($projectId);

                $procurement =
                    $orderReader->read($projectId);

                $scope =
                    new PurchaseInvoiceLedgerScope(
                        $this->db,$this->actor
                    );

                $proof = $scope->verify(
                    $projectId,
                    $finance['postings']
                );

                return self::assemble(
                    $projectId,
                    $finance,
                    $procurement,
                    $proof
                );
            }
        );
    }

    public static function assemble(
        int $projectId,
        array $finance,
        array $procurement,
        array $proof
    ): array {
        if ($projectId <= 0 ||
            ($finance['project_id'] ?? null)
                !== $projectId ||
            ($procurement['project_id'] ?? null)
                !== $projectId ||
            !is_array($finance['postings'] ?? null) ||
            !is_array($procurement['rows'] ?? null)) {
            throw new DomainException(
                'Inconsistent project sources.'
            );
        }

        return [
            'project_id' => $projectId,
            'postings' => $finance['postings'],
            'procurement_rows' =>
                $procurement['rows'],
            'ledger_proof' => $proof,
            'finance_complete' => false,
            'procurement_complete' => false,
            'forecast_ready' => false,
        ];
    }
}
