<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

final class PurchaseInvoiceApprovalEvidence
{
    public const VERSION = 1;

    public static function fingerprint(
        array $allocation
    ): string {
        $fields = [
            'invoice_line_id',
            'posting_id',
            'project_id',
            'order_id',
            'order_ref',
            'supplier_id',
            'amount_cents',
            'source_document_id',
            'source_sha256',
            'source_reference',
            'posting_source_hash',
            'verified_by',
            'verified_at',
        ];

        $snapshot = [];

        foreach ($fields as $field) {
            if (!array_key_exists($field,$allocation)) {
                throw new DomainException(
                    'Approval evidence incomplete: '.$field
                );
            }

            $value = $allocation[$field];

            if (in_array($field,[
                'invoice_line_id',
                'posting_id',
                'project_id',
                'order_id',
                'supplier_id',
                'amount_cents',
                'source_document_id',
            ],true)) {
                if (is_string($value) &&
                    preg_match('/^[0-9]+$/D',$value) &&
                    (string)(int)$value === $value) {
                    $value = (int)$value;
                }

                if (!is_int($value) || $value < 1) {
                    throw new DomainException(
                        'Invalid numeric evidence: '.$field
                    );
                }
            } elseif (!is_string($value) ||
                      trim($value) === '') {
                throw new DomainException(
                    'Invalid textual evidence: '.$field
                );
            }

            $snapshot[$field] = $value;
        }

        return hash(
            'sha256',
            json_encode(
                $snapshot,
                JSON_THROW_ON_ERROR |
                JSON_UNESCAPED_SLASHES |
                JSON_UNESCAPED_UNICODE
            )
        );
    }

    public static function matches(
        array $allocation,
        array $evidence
    ): bool {
        try {
            return
                ($evidence['version'] ?? null)
                    === self::VERSION &&
                is_string(
                    $evidence['allocation_hash'] ?? null
                ) &&
                hash_equals(
                    self::fingerprint($allocation),
                    $evidence['allocation_hash']
                );
        } catch (\Throwable) {
            return false;
        }
    }
}
