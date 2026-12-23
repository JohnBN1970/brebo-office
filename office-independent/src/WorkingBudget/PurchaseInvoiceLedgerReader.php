<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/PurchaseInvoiceFinanceSource.php';

final class PurchaseInvoiceLedgerReader
{
    public function __construct(
        private readonly Ledger $ledger
    ) {}

    public function read(int $projectId): array
    {
        if ($projectId < 1) {
            throw new \InvalidArgumentException(
                'Invalid project.'
            );
        }

        // Reuse existing Finance and project permissions.
        $this->ledger->authorize();
        $this->ledger->project($projectId);

        return self::selectProject(
            $projectId,
            $this->ledger->postings()
        );
    }

    public static function selectProject(
        int $projectId,
        array $authorizedPostings
    ): array {
        if ($projectId < 1) {
            throw new \InvalidArgumentException(
                'Invalid project.'
            );
        }

        $result = [];
        $seen = [];

        foreach ($authorizedPostings as $posting) {
            if (!in_array(
                    $posting['source_kind'] ?? null,
                    ['purchase','purchase_credit'],
                    true
                )
                || ($posting['status'] ?? null)
                !== 'booked') {
                continue;
            }

            $lines = [];

            foreach ($posting['lines'] ?? [] as $line) {
                if ((int)($line['office_project_id'] ?? 0)
                    !== $projectId) {
                    continue;
                }

                $id = filter_var(
                    $line['id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if ($id === false ||
                    $id < 1 ||
                    isset($seen[$id])) {
                    throw new \DomainException(
                        'Invalid or duplicate posting line.'
                    );
                }

                $seen[$id] = true;
                $lines[] = $line;
            }

            if ($lines === []) {
                continue;
            }

            $posting['lines'] = $lines;
            $result[] = $posting;
        }

        return [
            'project_id' => $projectId,
            'postings' => $result,

            'projection' =>
                PurchaseInvoiceFinanceSource::project(
                    $projectId,
                    $result
                ),

            // Ledger visibility is not proof of completeness.
            'finance_complete' => false,
        ];
    }
}
