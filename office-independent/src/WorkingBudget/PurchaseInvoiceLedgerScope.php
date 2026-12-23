<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceLedgerProjection.php';

final class PurchaseInvoiceLedgerScope
{
    private PDO $db;
    private PurchaseInvoiceAccess $access;

    public function __construct(PDO $db,string $actor)
    {
        $this->db = $db;
        $this->access =
            new PurchaseInvoiceAccess($db,$actor);
    }

    public function verify(
        int $projectId,
        array $authorizedPostings
    ): array {
        if ($projectId <= 0 ||
            !$this->access->allows($projectId,'read')) {
            throw new DomainException(
                'Project access denied.'
            );
        }

        $visible =
            PurchaseInvoiceLedgerProjection::project(
                $projectId,$authorizedPostings
            );

        $q = $this->db->prepare(
            "SELECT COUNT(*)
             FROM office_finance_posting_lines l
             INNER JOIN office_finance_postings p
                ON p.id=l.posting_id
             WHERE l.office_project_id=?
               AND p.status='booked'
               AND p.source_kind IN (
                   'purchase','purchase_credit'
               )"
        );

        $q->execute([$projectId]);

        $count = $q->fetchColumn();

        if ($count === false ||
            !ctype_digit((string)$count)) {
            throw new DomainException(
                'Ledger scope unavailable.'
            );
        }

        $result = self::evaluate(
            (int)$count,$visible
        );

        if (!$result['ledger_line_count_matches'] ||
            !$this->db->inTransaction()) {
            return $result;
        }

        $q = $this->db->prepare(
            "SELECT l.id,l.net_cents,p.source_kind
             FROM office_finance_posting_lines l
             INNER JOIN office_finance_postings p
                ON p.id=l.posting_id
             WHERE l.office_project_id=?
               AND p.status='booked'
               AND p.source_kind IN (
                   'purchase','purchase_credit'
               )"
        );

        $q->execute([$projectId]);

        $canonical = [];

        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $canonical[] = [
                'id' => (int)$row['id'],
                'net_cents' => (int)$row['net_cents'],
                'source_kind' => $row['source_kind'],
            ];
        }

        $comparison =
            PurchaseInvoiceLedgerCompleteness::compare(
                $canonical,
                $visible,
                true,
                false
            );

        $result['ledger_lines_compared'] = true;

        $result['state'] =
            $comparison['ledger_line_identity_matches']
            && $comparison['ledger_amounts_match']
                ? 'line_comparison_matches_snapshot_pending'
                : 'ledger_comparison_mismatch';

        return array_merge($result,$comparison);
    }

    public static function evaluate(
        int $canonicalCount,
        array $visible
    ): array {
        if ($canonicalCount < 0) {
            throw new DomainException(
                'Invalid ledger count.'
            );
        }

        $ids = [];

        foreach ($visible as $line) {
            $id = $line['id'] ?? null;

            if (!is_int($id) ||
                $id <= 0 ||
                isset($ids[$id])) {
                throw new DomainException(
                    'Invalid visible ledger line.'
                );
            }

            $ids[$id] = true;
        }

        $countMatches =
            count($ids) === $canonicalCount;

        return [
            'ledger_line_count_matches' =>
                $countMatches,

            'ledger_scope_complete' => false,
            'ledger_totals_verified' => false,
            'consistent_snapshot' => false,
            'finance_complete' => false,

            'state' => $countMatches
                ? 'count_verified_snapshot_pending'
                : 'incomplete_ledger_scope',
        ];
    }
}
