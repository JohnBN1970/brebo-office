<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use DomainException;
use OverflowException;

final class PurchaseInvoiceProcurementSource
{
    public function __construct(
        private readonly PDO $db,
        private readonly Closure $authorizeProject
    ) {}

    public function read(
        int $projectId,
        int $actorId
    ): array {
        if ($projectId < 1 || $actorId < 1 ||
            ($this->authorizeProject)(
                $projectId,
                $actorId
            ) !== true) {
            throw new DomainException(
                'Procurement read access denied.'
            );
        }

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

        return self::project(
            $projectId,
            $query->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    private static function integer(
        mixed $value,
        int $minimum = 0
    ): int {
        $number = filter_var(
            $value,
            FILTER_VALIDATE_INT
        );

        if ($number === false || $number < $minimum) {
            throw new DomainException(
                'Invalid procurement integer.'
            );
        }

        return $number;
    }

    public static function project(
        int $projectId,
        array $rows
    ): array {
        if ($projectId < 1) {
            throw new DomainException('Invalid project.');
        }

        $orders = [];
        $seen = [];

        foreach ($rows as $row) {
            if (self::integer($row['project_id'], 1)
                !== $projectId) {
                throw new DomainException(
                    'Procurement project mismatch.'
                );
            }

            if (($row['status'] ?? null) !== 'issued') {
                continue;
            }

            $id = self::integer($row['order_id'], 1);
            $lineId = self::integer(
                $row['order_line_id'] ?? null,
                1
            );

            if (isset($seen[$lineId])) {
                throw new DomainException(
                    'Duplicate procurement line.'
                );
            }

            $seen[$lineId] = true;

            $supplier = self::integer(
                $row['supplier_relation_id'],
                1
            );

            $quantity = self::integer(
                $row['quantity_milli'],
                1
            );

            $price = self::integer(
                $row['unit_price_cents']
            );

            $reference = trim(
                (string)($row['order_ref'] ?? '')
            );

            if ($reference === '') {
                throw new DomainException(
                    'Missing order reference.'
                );
            }

            if ($price > intdiv(
                PHP_INT_MAX - 500,
                $quantity
            )) {
                throw new OverflowException(
                    'Procurement amount overflow.'
                );
            }

            $amount = intdiv(
                $quantity * $price + 500,
                1000
            );

            if (!isset($orders[$id])) {
                $orders[$id] = [
                    'order_id' => $id,
                    'project_id' => $projectId,
                    'supplier_relation_id' => $supplier,
                    'order_ref' => $reference,
                    'awarded_cents' => 0,
                    'closed' => false,
                    'order_line_ids' => [],
                ];
            }

            if ($orders[$id]['supplier_relation_id']
                    !== $supplier ||
                $orders[$id]['order_ref'] !== $reference) {
                throw new DomainException(
                    'Inconsistent procurement order.'
                );
            }

            if ($orders[$id]['awarded_cents']
                > PHP_INT_MAX - $amount) {
                throw new OverflowException(
                    'Order total overflow.'
                );
            }

            $orders[$id]['awarded_cents'] += $amount;
            $orders[$id]['order_line_ids'][] = $lineId;
        }

        return [
            'project_id' => $projectId,
            'orders' => array_values($orders),
            'source' => 'office_work_budget_purchase_orders',
            'currency' => 'EUR',
            'vat_basis' => 'excluding',
            'scope' => 'issued_orders_only',
            'procurement_complete' => false,
        ];
    }
}
