<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DomainException;

/**
 * Pure validation gate for a future Office procurement -> Finance adapter.
 * No writes, no automatic performance verification, no financial posting.
 */
final class ProcurementFinanceLinkGuard
{
    public static function validate(array $order, array $receipt, array $commitment, array $invoiceLine): array
    {
        foreach (['project_id','order_id','order_line_id','supplier_relation_id'] as $key) {
            if (!isset($order[$key]) || !is_int($order[$key]) || $order[$key] < 1) {
                throw new DomainException('Incomplete Office order identity.');
            }
        }
        if (($order['status'] ?? null) !== 'issued') {
            throw new DomainException('Only issued Office orders may be linked.');
        }
        foreach (['project_id','order_line_id','receipt_id','quantity_milli'] as $key) {
            if (!isset($receipt[$key]) || !is_int($receipt[$key]) || $receipt[$key] < 1) {
                throw new DomainException('Incomplete receipt identity.');
            }
        }
        if ($receipt['project_id'] !== $order['project_id']
            || $receipt['order_line_id'] !== $order['order_line_id']) {
            throw new DomainException('Receipt does not belong to Office order.');
        }
        foreach (['project_id','supplier_relation_id','commitment_line_id'] as $key) {
            if (!isset($commitment[$key]) || !is_int($commitment[$key]) || $commitment[$key] < 1) {
                throw new DomainException('Unverified Finance commitment identity.');
            }
        }
        if ($commitment['project_id'] !== $order['project_id']
            || $commitment['supplier_relation_id'] !== $order['supplier_relation_id']) {
            throw new DomainException('Finance commitment project/supplier mismatch.');
        }
        if (!isset($invoiceLine['project_id'], $invoiceLine['commitment_line_id'], $invoiceLine['invoice_line_id'])
            || !is_int($invoiceLine['project_id']) || !is_int($invoiceLine['commitment_line_id'])
            || !is_int($invoiceLine['invoice_line_id']) || $invoiceLine['invoice_line_id'] < 1
            || $invoiceLine['project_id'] !== $order['project_id']
            || $invoiceLine['commitment_line_id'] !== $commitment['commitment_line_id']) {
            throw new DomainException('Invoice line not coded to verified Finance commitment.');
        }
        return [
            'office_order_line_id'=>$order['order_line_id'],
            'office_receipt_id'=>$receipt['receipt_id'],
            'finance_commitment_line_id'=>$commitment['commitment_line_id'],
            'finance_invoice_line_id'=>$invoiceLine['invoice_line_id'],
            'state'=>'requires_performance_verification',
        ];
    }
}
