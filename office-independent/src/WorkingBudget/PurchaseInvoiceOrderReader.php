<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/PurchaseInvoiceProcurementSource.php';

final class PurchaseInvoiceOrderReader
{
    public function __construct(
        private readonly PDO $db,
        private readonly Ledger $ledger
    ) {}

    public function read(int $projectId): array
    {
        if ($projectId < 1) {
            throw new \InvalidArgumentException(
                'Invalid project.'
            );
        }

        // Both readers use the same authenticated actor.
        $this->ledger->authorize();
        $this->ledger->project($projectId);

        $query = $this->db->prepare(
            "SELECT
                o.id AS order_id,
                o.project_id,
                o.supplier_relation_id,
                o.order_ref,
                o.status,
                l.id AS order_line_id,
                l.quantity_milli,
                l.unit_price_cents
             FROM office_work_budget_purchase_orders o
             LEFT JOIN office_work_budget_purchase_order_lines l
                ON l.order_id = o.id
             WHERE o.project_id = ?
               AND o.status = 'issued'
             ORDER BY o.id, l.id"
        );

        $query->execute([$projectId]);

        $rows = $query->fetchAll(PDO::FETCH_ASSOC);

        return [
            'project_id' => $projectId,
            'rows' => $rows,

            'projection' =>
                PurchaseInvoiceProcurementSource::project(
                    $projectId,
                    $rows
                ),

            'procurement_complete' => false,
        ];
    }
}
