<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceProcurementSource.php';

final class PurchaseInvoiceProcurementProof
{
    public function __construct(
        private readonly PDO $db,
        private readonly string $actor
    ) {}

    public function verify(
        int $projectId,
        array $rows
    ): array {
        $access = new PurchaseInvoiceAccess(
            $this->db,$this->actor
        );

        if (!$access->allows($projectId,'read')) {
            throw new DomainException(
                'Procurement proof access denied.'
            );
        }

        if (!$this->db->inTransaction()) {
            return self::compare([],[],false);
        }

        $projection =
            PurchaseInvoiceProcurementSource::project(
                $projectId,$rows
            );

        $q = $this->db->prepare(
            "SELECT
                o.id AS order_id,
                COUNT(l.id) AS line_count,
                COALESCE(
                    SUM(
                        FLOOR(
                            (
                                CAST(l.quantity_milli AS DECIMAL(40,0))
                                * l.unit_price_cents + 500
                            ) / 1000
                        )
                    ),0
                ) AS awarded_cents
             FROM office_work_budget_purchase_orders o
             LEFT JOIN office_work_budget_purchase_order_lines l
                ON l.order_id=o.id
             WHERE o.project_id=?
               AND o.status='issued'
             GROUP BY o.id
             ORDER BY o.id"
        );

        $q->execute([$projectId]);

        $canonical = $q->fetchAll(PDO::FETCH_ASSOC);

        $q = $this->db->prepare(
            "SELECT o.id AS order_id,l.id AS order_line_id
             FROM office_work_budget_purchase_orders o
             INNER JOIN office_work_budget_purchase_order_lines l
                ON l.order_id=o.id
             WHERE o.project_id=?
               AND o.status='issued'
             ORDER BY o.id,l.id"
        );

        $q->execute([$projectId]);

        $identities = [];

        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $identities[(int)$line['order_id']][] =
                (int)$line['order_line_id'];
        }

        foreach ($canonical as &$order) {
            $order['order_line_ids'] =
                $identities[(int)$order['order_id']] ?? [];
        }

        unset($order);

        return self::compare(
            $canonical,
            $projection['orders'],
            true
        );
    }

    private static function normalize(
        array $orders
    ): array {
        $result = [];
        $seen = [];

        foreach ($orders as $order) {
            $id = filter_var(
                $order['order_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $amount = filter_var(
                $order['awarded_cents'] ?? null,
                FILTER_VALIDATE_INT
            );

            $lines = $order['order_line_ids'] ?? null;

            if ($id === false || $id < 1 ||
                $amount === false || $amount < 0 ||
                isset($result[$id]) ||
                !is_array($lines) || $lines === []) {
                throw new DomainException(
                    'Invalid procurement proof.'
                );
            }

            $normalized = [];

            foreach ($lines as $line) {
                $lineId = filter_var(
                    $line,FILTER_VALIDATE_INT
                );

                if ($lineId === false ||
                    $lineId < 1 ||
                    isset($seen[$lineId])) {
                    throw new DomainException(
                        'Duplicate procurement proof line.'
                    );
                }

                $seen[$lineId] = true;
                $normalized[] = $lineId;
            }

            if (isset($order['line_count']) &&
                (int)$order['line_count']
                    !== count($normalized)) {
                throw new DomainException(
                    'Procurement line count mismatch.'
                );
            }

            sort($normalized,SORT_NUMERIC);

            $result[$id] = [
                'awarded_cents'=>$amount,
                'order_line_ids'=>$normalized,
            ];
        }

        ksort($result,SORT_NUMERIC);

        return $result;
    }

    public static function compare(
        array $canonical,
        array $projected,
        bool $comparisonExecuted
    ): array {
        $expected = self::normalize($canonical);
        $actual = self::normalize($projected);

        $expectedScope = array_map(
            static fn(array $order): array =>
                $order['order_line_ids'],
            $expected
        );

        $actualScope = array_map(
            static fn(array $order): array =>
                $order['order_line_ids'],
            $actual
        );

        $scope = $comparisonExecuted &&
            $expectedScope === $actualScope;

        $totals = $scope && $expected === $actual;

        return [
            'procurement_comparison_executed'
                =>$comparisonExecuted,
            'procurement_scope_matches'=>$scope,
            'procurement_amounts_match'=>$totals,

            // Final release requires a completed snapshot.
            'procurement_scope_complete'=>false,
            'procurement_totals_verified'=>false,
        ];
    }

    public static function release(
        array $proof,
        bool $snapshotCompleted
    ): array {
        $scope = $snapshotCompleted &&
            ($proof['procurement_comparison_executed']
                ?? null) === true &&
            ($proof['procurement_scope_matches']
                ?? null) === true;

        $totals = $scope &&
            ($proof['procurement_amounts_match']
                ?? null) === true;

        return [
            'procurement_scope_complete'=>$scope,
            'procurement_totals_verified'=>$totals,
            'procurement_snapshot_verified'=>$totals,
        ];
    }
}
