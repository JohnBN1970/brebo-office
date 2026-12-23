<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceReceiptProjection.php';

final class PurchaseInvoiceReceiptReader
{
    private readonly PurchaseInvoiceAccess $access;

    public function __construct(
        private readonly PDO $db,
        string $actor
    ) {
        $this->access =
            new PurchaseInvoiceAccess($db,$actor);
    }

    public function read(int $projectId): array
    {
        if ($projectId < 1 ||
            !$this->access->allows(
                $projectId,'read'
            )) {
            throw new DomainException(
                'Receipt project access denied.'
            );
        }

        $q = $this->db->prepare(
            "SELECT
                o.id AS order_id,
                o.project_id,
                l.id AS order_line_id,
                l.quantity_milli
             FROM office_work_budget_purchase_orders o
             INNER JOIN
                office_work_budget_purchase_order_lines l
                ON l.order_id=o.id
             WHERE o.project_id=?
             AND o.status='issued'
             ORDER BY o.id,l.id"
        );

        $q->execute([$projectId]);

        $lines = $q->fetchAll(PDO::FETCH_ASSOC);

        $q = $this->db->prepare(
            "SELECT
                r.id,
                r.order_line_id,
                r.receipt_key,
                r.quantity_milli
             FROM office_work_budget_receipts r
             INNER JOIN
                office_work_budget_purchase_order_lines l
                ON l.id=r.order_line_id
             INNER JOIN
                office_work_budget_purchase_orders o
                ON o.id=l.order_id
             WHERE o.project_id=?
             AND o.status='issued'
             ORDER BY r.id"
        );

        $q->execute([$projectId]);

        $receipts = $q->fetchAll(PDO::FETCH_ASSOC);

        $result =
            PurchaseInvoiceReceiptProjection::project(
                $projectId,
                $lines,
                $receipts
            );

        $result['source'] =
            'office_work_budget_receipts';

        $result['scope'] = 'issued_orders_only';

        $result['consistent_snapshot_verified'] =
            false;

        $result['financial_reconciliation_complete'] =
            false;

        return $result;
    }
}
