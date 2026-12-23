<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;
use Brebo\Office\Finance\Center\Ledger;

require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceLedgerReader.php';
require_once __DIR__.'/PurchaseInvoiceOrderReader.php';
require_once dirname(__DIR__).'/Finance/Center/Ledger.php';

final class PurchaseInvoiceSupplierSource
{
    private readonly PurchaseInvoiceAccess $access;

    private readonly Ledger $ledger;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor
    ) {
        $this->access = new PurchaseInvoiceAccess(
            $db,$actor
        );

        $this->ledger = new Ledger($db,$actor);
    }

    public function read(int $projectId): array
    {
        if (!$this->access->allows($projectId,'read')) {
            throw new DomainException(
                'Supplier source access denied.'
            );
        }

        $finance =
            (new PurchaseInvoiceLedgerReader(
                $this->ledger
            ))->read($projectId);

        $procurement =
            (new PurchaseInvoiceOrderReader(
                $this->db,$this->ledger
            ))->read($projectId);

        $q = $this->db->prepare(
            "SELECT DISTINCT r.id
             FROM office_crm_relations r
             INNER JOIN office_crm_relation_roles rr
                 ON rr.relation_id=r.id
             INNER JOIN office_work_budget_purchase_orders o
                 ON o.supplier_relation_id=r.id
             WHERE rr.role_code='supplier' AND r.status='active'
               AND o.project_id=?
               AND o.status='issued'"
        );

        $q->execute([$projectId]);

        return self::project(
            $projectId,
            $q->fetchAll(PDO::FETCH_ASSOC),
            $finance['postings'],
            $procurement['rows']
        );
    }

    public static function project(
        int $projectId,
        array $relationRows,
        array $postings,
        array $procurementRows
    ): array {
        if ($projectId < 1) {
            throw new DomainException(
                'Invalid project.'
            );
        }

        $relationIds = [];
        $financeIds = [];
        $review = [];

        foreach ($relationRows as $row) {
            $id = filter_var(
                $row['id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($id === false || $id < 1) {
                throw new DomainException(
                    'Invalid CRM supplier identity.'
                );
            }

            $relationIds[$id] = [
                'id' => $id,
            ];
        }

        foreach ($procurementRows as $row) {
            if ((int)($row['project_id'] ?? 0)
                !== $projectId) {
                throw new DomainException(
                    'Procurement project mismatch.'
                );
            }

            if (($row['status'] ?? '') !== 'issued') {
                continue;
            }

            $relation =
                (int)($row['supplier_relation_id'] ?? 0);

            if (!isset($relationIds[$relation])) {
                $review[] = [
                    'order_id' =>
                        (int)($row['order_id'] ?? 0),
                    'reason' =>
                        'crm_supplier_role_missing',
                ];
            }
        }

        foreach ($postings as $posting) {
            if (($posting['source_kind'] ?? '')
                    !== 'purchase' ||
                ($posting['status'] ?? '')
                    !== 'booked') {
                continue;
            }

            $hasProject = false;

            foreach ($posting['lines'] ?? [] as $line) {
                if ((int)($line['office_project_id'] ?? 0)
                    === $projectId) {
                    $hasProject = true;
                }
            }

            if (!$hasProject) {
                continue;
            }

            $snapshot = json_decode(
                (string)($posting['snapshot_json'] ?? ''),
                true
            );

            $id = filter_var(
                $snapshot['supplier_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $name = $snapshot['supplier_name'] ?? '';

            if ($id === false ||
                $id < 1 ||
                !is_string($name) ||
                trim($name) === '') {
                $review[] = [
                    'posting_id' =>
                        (int)($posting['id'] ?? 0),
                    'reason' =>
                        'finance_supplier_identity_missing',
                ];

                continue;
            }

            $name = trim($name);

            if (!isset($financeIds[$id])) {
                $financeIds[$id] = [
                    'id' => $id,
                    'names' => [],
                    'posting_ids' => [],
                ];
            }

            $financeIds[$id]['names'][$name] = true;

            $financeIds[$id]['posting_ids'][] =
                (int)$posting['id'];
        }

        $suppliers = [];

        foreach ($financeIds as $supplier) {
            $supplier['names'] =
                array_keys($supplier['names']);

            $supplier['posting_ids'] = array_values(
                array_unique($supplier['posting_ids'])
            );

            if (count($supplier['names']) !== 1) {
                $review[] = [
                    'supplier_id' => $supplier['id'],
                    'reason' =>
                        'finance_supplier_name_conflict',
                ];

                continue;
            }

            $suppliers[] = $supplier;
        }

        return [
            'project_id' => $projectId,
            'relations' => array_values($relationIds),
            'suppliers' => $suppliers,
            'review_lines' => $review,

            // Identity candidates are not verified links.
            'supplier_map' => [],
            'mapping_complete' => false,
        ];
    }
}
