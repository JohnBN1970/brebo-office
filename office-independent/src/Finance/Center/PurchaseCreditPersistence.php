<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use PDO;
use DomainException;

require_once __DIR__.'/Amounts.php';
require_once __DIR__.'/LedgerPostingAmounts.php';

final class PurchaseCreditPersistence
{
    public static function insert(
        PDO $db,
        string $actor,
        array $proposal,
        string $date,
        string $reference,
        string $documentKey
    ): int {
        if (!$db->inTransaction()) {
            throw new DomainException(
                'Active transaction required.'
            );
        }

        $driver = $db->getAttribute(
            PDO::ATTR_DRIVER_NAME
        );

        if ($driver === 'mysql') {
            $database = (string)$db->query(
                'SELECT DATABASE()'
            )->fetchColumn();

            if (PHP_SAPI !== 'cli' ||
                $database !==
                    'purchase_invoice_reconciliation_ci' ||
                getenv(
                    'OFFICE_CREDIT_ISOLATED_TEST'
                ) !== 'enabled') {
                throw new DomainException(
                    'MariaDB credit persistence not released.'
                );
            }
        } elseif ($driver !== 'sqlite') {
            throw new DomainException(
                'Unsupported credit persistence driver.'
            );
        }

        if (trim($actor) === '' ||
            ($proposal['source_kind'] ?? null)
                !== 'purchase_credit') {
            throw new DomainException(
                'Invalid credit posting.'
            );
        }

        $date = Amounts::date($date);
        $reference = Amounts::text($reference);

        $lines = $proposal['lines'] ?? [];

        $totals = LedgerPostingAmounts::calculate(
            'purchase_credit',
            $lines
        );

        foreach ($totals as $key=>$value) {
            if (($proposal[$key] ?? null) !== $value) {
                throw new DomainException(
                    'Credit totals mismatch.'
                );
            }
        }

        foreach ([
            'original_posting_id',
            'supplier_id',
            'project_id'
        ] as $key) {
            if (!is_int($proposal[$key] ?? null) ||
                $proposal[$key] < 1) {
                throw new DomainException(
                    'Invalid canonical reference.'
                );
            }
        }

        if (!preg_match(
            '/^[a-f0-9]{64}$/D',
            $proposal['original_source_hash'] ?? ''
        ) ||
            !preg_match(
                '/^[a-f0-9]{64}$/D',
                $documentKey
            )) {
            throw new DomainException(
                'Invalid document hash.'
            );
        }

        $seen = [];

        foreach ($lines as $line) {
            $id = $line['original_line_id'] ?? null;

            if (!is_int($id) ||
                $id < 1 ||
                isset($seen[$id]) ||
                ($line['office_project_id'] ?? null)
                    !== $proposal['project_id'] ||
                ($line['gross_cents'] ?? null)
                    !== $line['net_cents']
                        + $line['vat_cents']) {
                throw new DomainException(
                    'Invalid credit allocation.'
                );
            }

            $seen[$id] = true;
        }

        $snapshot = [
            'original_posting_id'=>
                $proposal['original_posting_id'],
            'original_source_hash'=>
                $proposal['original_source_hash'],
            'supplier_id'=>$proposal['supplier_id'],
            'project_id'=>$proposal['project_id'],
            'invoice_number'=>$proposal['invoice_number'],
            'currency'=>'EUR',
            'credit_line_references'=>[],
        ];

        $created = gmdate('c');

        $q = $db->prepare(
            'INSERT INTO office_finance_postings
            (
                source_key,document_key,source_kind,
                source_id,document_ref,booking_date,
                operator_id,net_cents,vat_cents,
                gross_cents,g_cents,cash_due,
                source_hash,snapshot_json,created_at
            )
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );

        $q->execute([
            'purchase_credit:'.$documentKey,
            $documentKey,
            'purchase_credit',
            $proposal['original_posting_id'],
            $reference,
            $date,
            $actor,
            $totals['net_cents'],
            $totals['vat_cents'],
            $totals['gross_cents'],
            0,
            0,
            Amounts::hash($snapshot),
            json_encode($snapshot,JSON_THROW_ON_ERROR),
            $created,
        ]);

        $postingId = (int)$db->lastInsertId();

        $q = $db->prepare(
            'INSERT INTO office_finance_posting_lines
            (
                posting_id,office_project_id,
                category,net_cents,vat_cents,
                gross_cents,description
            )
            VALUES(?,?,?,?,?,?,?)'
        );

        foreach ($lines as $line) {
            $q->execute([
                $postingId,
                $line['office_project_id'],
                $line['category'],
                $line['net_cents'],
                $line['vat_cents'],
                $line['gross_cents'],
                'Credit '.$reference,
            ]);

            $lineId = (int)$db->lastInsertId();

            $snapshot['credit_line_references'][$lineId]
                = $line['original_line_id'];
        }

        $db->prepare(
            'UPDATE office_finance_postings
             SET snapshot_json=?,source_hash=?
             WHERE id=?'
        )->execute([
            json_encode($snapshot,JSON_THROW_ON_ERROR),
            Amounts::hash($snapshot),
            $postingId,
        ]);

        $db->prepare(
            'INSERT INTO office_finance_center_audit
            (
                operator_id,event,entity_id,
                detail_json,created_at
            )
            VALUES(?,?,?,?,?)'
        )->execute([
            $actor,
            'purchase_credit_booked',
            $postingId,
            json_encode([
                'original_posting_id'=>
                    $proposal['original_posting_id'],
                'document_key'=>$documentKey,
                'net_cents'=>$totals['net_cents'],
                'vat_cents'=>$totals['vat_cents'],
                'gross_cents'=>$totals['gross_cents'],
            ],JSON_THROW_ON_ERROR),
            $created,
        ]);

        return $postingId;
    }
}
