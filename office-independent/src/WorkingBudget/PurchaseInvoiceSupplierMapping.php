<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceSupplierMapping
{
    public static function project(
        array $relations,
        array $suppliers,
        array $verifiedLinks
    ): array {
        $relationIds = [];
        $supplierIds = [];
        $mapping = [];
        $review = [];
        $candidates = [];

        foreach ($relations as $relation) {
            $id = $relation['id'] ?? null;

            if (!is_int($id) || $id < 1 ||
                isset($relationIds[$id])) {
                throw new \DomainException(
                    'Invalid or duplicate relation.'
                );
            }

            $relationIds[$id] = true;
        }

        foreach ($suppliers as $supplier) {
            $id = $supplier['id'] ?? null;

            if (!is_int($id) || $id < 1 ||
                isset($supplierIds[$id])) {
                throw new \DomainException(
                    'Invalid or duplicate supplier.'
                );
            }

            $supplierIds[$id] = true;
        }

        foreach ($verifiedLinks as $link) {
            $relation = $link['relation_id'] ?? null;
            $supplier = $link['supplier_id'] ?? null;
            $evidence = $link['evidence_ref'] ?? null;

            if (!is_int($relation) ||
                !is_int($supplier) ||
                !isset($relationIds[$relation]) ||
                !isset($supplierIds[$supplier]) ||
                ($link['verified'] ?? false) !== true ||
                !is_string($evidence) ||
                trim($evidence) === '') {

                $review[] = [
                    'relation_id' => $relation,
                    'supplier_id' => $supplier,
                    'reason' => 'unverified_supplier_link',
                ];

                continue;
            }

            $candidates[$relation][$supplier] = true;
        }

        $reverse = [];

        foreach ($candidates as $relation => $matches) {
            foreach ($matches as $supplier => $_) {
                $reverse[$supplier][$relation] = true;
            }
        }

        foreach ($relationIds as $relation => $_) {
            $matches = array_keys(
                $candidates[$relation] ?? []
            );

            if (count($matches) !== 1) {
                $review[] = [
                    'relation_id' => $relation,
                    'reason' => count($matches) === 0
                        ? 'supplier_mapping_missing'
                        : 'supplier_mapping_ambiguous',
                ];

                continue;
            }

            $supplier = $matches[0];

            if (count($reverse[$supplier]) !== 1) {
                $review[] = [
                    'relation_id' => $relation,
                    'supplier_id' => $supplier,
                    'reason' => 'supplier_identity_ambiguous',
                ];

                continue;
            }

            $mapping[$relation] = $supplier;
        }

        return [
            'supplier_map' => $mapping,
            'review_lines' => $review,
            'mapping_complete' => $review === [],
        ];
    }
}
