<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

require_once __DIR__.'/PurchaseInvoiceCostForecast.php';

final class PurchaseInvoiceDashboardProjection
{
    public static function project(
        ?int $budget,
        ?int $contract,
        ?int $posted,
        ?array $reconciliation
    ): array {
        if ($reconciliation === null) {
            return [
                'state' => 'unavailable',
                'automatic' => false,
                'open_commitment_cents' => null,
                'provisional_open_cents' => null,
                'review_count' => null,
                'forecast' => null,
            ];
        }

        $forecast = PurchaseInvoiceCostForecast::calculate(
            $budget,
            $contract,
            $posted,
            $reconciliation,
            [
                'labor_cents' => 0,
                'material_cents' => 0,
                'other_cents' => 0,
            ]
        );

        $automatic = $forecast['forecast_ready'] === true;

        return [
            'state' => $automatic
                ? 'verified'
                : 'provisional',

            'automatic' => $automatic,

            'open_commitment_cents'
                => $forecast['open_commitment_cents'],

            'provisional_open_cents'
                => $forecast['provisional_open_cents'],

            'posted_purchase_cents'
                => $forecast['posted_purchase_cents'],

            'matched_purchase_cents'
                => $forecast['matched_purchase_cents'],

            'unmatched_purchase_cents'
                => $forecast['unmatched_purchase_cents'],

            'review_count'
                => $forecast['review_count'],

            'blocking_reasons'
                => $forecast['blocking_reasons'],

            'forecast' => $forecast,
        ];
    }
}
