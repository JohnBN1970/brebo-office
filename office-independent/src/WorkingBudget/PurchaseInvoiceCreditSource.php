<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;
use Brebo\Office\Finance\Center\Amounts;
use Brebo\Office\Finance\Center\PurchaseCreditOriginal;
use Brebo\Office\Finance\Center\PurchaseCreditHistory;


require_once dirname(__DIR__).'/Finance/Center/Amounts.php';
require_once dirname(__DIR__).'/Finance/Center/PurchaseCreditOriginal.php';
require_once dirname(__DIR__).'/Finance/Center/PurchaseCreditHistory.php';


final class PurchaseInvoiceCreditSource
{
    public static function validateHistory(
        int $projectId,
        array $postings
    ): array {
        if ($projectId < 1) {
            throw new DomainException('Invalid project.');
        }

        $originals = [];
        $credits = [];
        $review = [];
        $seen = [];

        foreach ($postings as $posting) {
            if (($posting['status'] ?? '') !== 'booked') {
                continue;
            }

            $kind = $posting['source_kind'] ?? '';

            if (!in_array(
                $kind,['purchase','purchase_credit'],true
            )) {
                continue;
            }

            $id = (int)($posting['id'] ?? 0);

            if ($id < 1 || isset($seen[$id])) {
                throw new DomainException(
                    'Invalid or duplicate posting.'
                );
            }

            $seen[$id] = true;

            if ($kind === 'purchase') {
                $originals[$id] = $posting;
            } else {
                $credits[] = $posting;
            }
        }

        $groups = [];

        foreach ($credits as $credit) {
            $id = (int)$credit['id'];

            try {
                $snapshot = json_decode(
                    (string)($credit['snapshot_json'] ?? ''),
                    true,512,JSON_THROW_ON_ERROR
                );

                if (!is_array($snapshot) ||
                    !hash_equals(
                        (string)($credit['source_hash'] ?? ''),
                        Amounts::hash($snapshot)
                    )) {
                    throw new DomainException(
                        'Credit integrity failed.'
                    );
                }

                $originalId = (int)(
                    $snapshot['original_posting_id'] ?? 0
                );

                if ($originalId < 1 ||
                    $originalId !==
                        (int)($credit['source_id'] ?? 0) ||
                    !isset($originals[$originalId])) {
                    throw new DomainException(
                        'Original credit posting unavailable.'
                    );
                }

                $groups[$originalId][] = $credit;

            } catch (DomainException | \JsonException $error) {
                $review[] = [
                    'credit_posting_id'=>$id,
                    'reason'=>'credit_history_integrity_failed',
                ];
            }
        }

        $validated = 0;

        foreach ($groups as $originalId=>$entries) {
            try {
                $posting = $originals[$originalId];

                $snapshot = json_decode(
                    (string)($posting['snapshot_json'] ?? ''),
                    true,512,JSON_THROW_ON_ERROR
                );

                if (!is_array($snapshot) ||
                    !hash_equals(
                        (string)($posting['source_hash'] ?? ''),
                        Amounts::hash($snapshot)
                    )) {
                    throw new DomainException(
                        'Original invoice integrity failed.'
                    );
                }

                $supplierId = (int)(
                    $snapshot['supplier_id'] ?? 0
                );

                $original = PurchaseCreditOriginal::validate(
                    $posting,$projectId,$supplierId
                );

                $history = PurchaseCreditHistory::project(
                    $original,$entries
                );

                if (($history['history_projection_valid']
                        ?? false) !== true ||
                    ($history['credit_posting_count']
                        ?? null) !== count($entries)) {
                    throw new DomainException(
                        'Incomplete credit history.'
                    );
                }

                $validated += count($entries);

            } catch (DomainException | \JsonException $error) {
                $review[] = [
                    'original_posting_id'=>$originalId,
                    'reason'=>'cumulative_credit_history_invalid',
                ];
            }
        }

        return [
            'credit_posting_count'=>count($credits),
            'validated_credit_posting_count'=>$validated,
            'credit_history_projection_valid'=>
                $review === [] &&
                $validated === count($credits),
            'review_lines'=>$review,

            // Source completeness and runtime release
            // remain separate requirements.
            'credit_history_complete'=>false,
            'credit_booking_supported'=>false,
        ];
    }

    public static function project(
        int $projectId,
        array $postings,
        array $verifiedLinks
    ): array {
        if ($projectId < 1) {
            throw new DomainException('Invalid project.');
        }

        $links = [];
        $originals = [];
        $credits = [];
        $review = [];
        $seen = [];

        foreach ($verifiedLinks as $link) {
            if (($link['verified'] ?? false) !== true ||
                (int)($link['project_id'] ?? 0)
                    !== $projectId) {
                continue;
            }

            $id = (int)($link['invoice_line_id'] ?? 0);

            if ($id < 1 || isset($links[$id])) {
                throw new DomainException(
                    'Invalid or duplicate verified link.'
                );
            }

            $links[$id] = $link;
        }

        foreach ($postings as $posting) {
            if (($posting['source_kind'] ?? '')
                    === 'purchase' &&
                ($posting['status'] ?? '')
                    === 'booked') {

                $id = (int)($posting['id'] ?? 0);

                if ($id < 1 || isset($originals[$id])) {
                    throw new DomainException(
                        'Duplicate original posting.'
                    );
                }

                $originals[$id] = $posting;
            }
        }

        foreach ($postings as $posting) {
            if (($posting['source_kind'] ?? '')
                    !== 'purchase_credit' ||
                ($posting['status'] ?? '')
                    !== 'booked') {
                continue;
            }

            $snapshot = json_decode(
                (string)($posting['snapshot_json'] ?? ''),
                true
            );

            foreach ($posting['lines'] ?? [] as $line) {
                if ((int)($line['office_project_id'] ?? 0)
                    !== $projectId) {
                    continue;
                }

                $id = (int)($line['id'] ?? 0);

                if ($id < 1 || isset($seen[$id])) {
                    throw new DomainException(
                        'Duplicate credit line.'
                    );
                }

                $seen[$id] = true;

                $reason = null;

                $originalId = (int)(
                    $snapshot['original_posting_id'] ?? 0
                );

                $original = $originals[$originalId]
                    ?? null;

                $originalLineId = (int)(
                    $snapshot['credit_line_references'][$id]
                    ?? 0
                );

                $link = $links[$originalLineId] ?? null;

                $amount = filter_var(
                    $line['net_cents'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (!is_array($snapshot) ||
                    !hash_equals(
                        (string)($posting['source_hash'] ?? ''),
                        Amounts::hash($snapshot)
                    )) {
                    $reason = 'credit_snapshot_invalid';
                } elseif (
                    $original === null ||
                    (int)($posting['source_id'] ?? 0)
                        !== $originalId ||
                    ($snapshot['original_source_hash'] ?? '')
                        !== ($original['source_hash'] ?? null)
                ) {
                    $reason = 'credit_original_unverified';
                } elseif ($link === null) {
                    $reason = 'original_order_link_missing';
                } elseif (
                    (int)($link['supplier_id'] ?? 0) < 1 ||
                    (int)($link['supplier_id'] ?? 0)
                        !== (int)($snapshot['supplier_id'] ?? 0)
                ) {
                    $reason = 'credit_supplier_mismatch';
                } elseif (
                    $amount === false ||
                    $amount >= 0 ||
                    $amount === PHP_INT_MIN
                ) {
                    $reason = 'credit_amount_invalid';
                }

                $originalLine = null;

                foreach ($original['lines'] ?? [] as $ol) {
                    if ((int)$ol['id'] === $originalLineId) {
                        $originalLine = $ol;
                        break;
                    }
                }

                if ($reason === null &&
                    ($originalLine === null ||
                     (int)$originalLine['office_project_id']
                         !== $projectId ||
                     -$amount > (int)$originalLine['net_cents']
                    )) {
                    $reason = 'credit_original_line_invalid';
                }

                if ($reason !== null) {
                    $review[] = [
                        'credit_line_id'=>$id,
                        'reason'=>$reason,
                    ];

                    continue;
                }

                $credits[] = [
                    'id'=>$id,
                    'project_id'=>$projectId,
                    'order_id'=>(int)$link['order_id'],
                    'original_id'=>$originalLineId,
                    'amount_cents'=>-$amount,
                    'verified'=>true,
                ];
            }
        }

        return [
            'project_id'=>$projectId,
            'credits'=>$credits,
            'review_lines'=>$review,
            'credit_projection_valid'=>$review === [],
            'credit_history_complete'=>false,
            'forecast_ready'=>false,
        ];
    }
}
