<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

require_once __DIR__.'/PurchaseInvoiceReceiptDashboard.php';

final class PurchaseInvoiceReceiptDashboardView
{
    public static function render(
        array $snapshot
    ): string {
        $data =
            PurchaseInvoiceReceiptDashboard::project(
                $snapshot
            );

        if (!$data['available']) {
            return '<p>Ontvangstgegevens niet beschikbaar.</p>';
        }

        $metrics = [
            'Uitgegeven orders'=>'order_count',
            'Volledig ontvangen'=>'received_orders',
            'Gedeeltelijk ontvangen'=>'partial_orders',
            'Nog te ontvangen'=>'pending_orders',
            'Leveringsafwijkingen'=>'excess_orders',
        ];

        $html = '<section aria-label="Materiaalontvangsten">';
        $html .= '<h3>Materiaalontvangsten</h3>';
        $html .= '<dl>';

        foreach ($metrics as $label=>$key) {
            $html .= '<dt>'.
                htmlspecialchars(
                    $label,
                    ENT_QUOTES,
                    'UTF-8'
                ).
                '</dt><dd>'.
                (int)$data[$key].
                '</dd>';
        }

        $html .= '</dl>';

        if ($data['review_count'] > 0) {
            $html .= '<p role="status">'.
                (int)$data['review_count'].
                ' ontvangstafwijking(en) beoordelen.'.
                '</p>';
        }

        if (!$data['snapshot_verified']) {
            $html .= '<p>Ontvangstgegevens indicatief; '.
                'momentopname nog niet geverifieerd.</p>';
        }

        $html .= '<p>Ontvangsten worden niet opnieuw '.
            'als kosten geboekt en verminderen niet '.
            'het openstaande orderbedrag.</p>';

        return $html.'</section>';
    }
}
