<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

require_once __DIR__.'/PurchaseInvoiceLedgerCompleteness.php';

final class PurchaseInvoiceLedgerProjection
{
    private static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) &&
            preg_match('/^-?(0|[1-9][0-9]*)$/D',$value)) {
            $number = (int)$value;

            if ((string)$number === $value) {
                return $number;
            }
        }

        throw new DomainException(
            'Invalid ledger integer.'
        );
    }

    public static function project(
        int $projectId,
        array $postings
    ): array {
        if ($projectId <= 0) {
            throw new DomainException(
                'Invalid project.'
            );
        }

        $rows = [];

        foreach ($postings as $posting) {
            $kind = $posting['source_kind'] ?? null;

            if (($posting['status'] ?? null) !== 'booked' ||
                !in_array($kind,[
                    'purchase',
                    'purchase_credit',
                ],true)) {
                continue;
            }

            foreach ($posting['lines'] as $line) {
                $project = $line['office_project_id'] ?? null;

                if ($project === null ||
                    self::integer($project) !== $projectId) {
                    continue;
                }

                $rows[] = [
                    'id' => self::integer($line['id']),
                    'net_cents' =>
                        self::integer($line['net_cents']),
                    'source_kind' => $kind,
                ];
            }
        }

        return $rows;
    }

    public static function verify(
        int $projectId,
        array $canonicalPostings,
        array $authorizedPostings,
        bool $scopeVerified,
        bool $consistentSnapshot
    ): array {
        return PurchaseInvoiceLedgerCompleteness::compare(
            self::project($projectId,$canonicalPostings),
            self::project($projectId,$authorizedPostings),
            $scopeVerified,
            $consistentSnapshot
        );
    }
}
