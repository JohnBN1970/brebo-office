<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptDashboardView.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptProjection.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptReconciliation.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptDashboardView;
use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptProjection;
use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptReconciliation;

function viewCheck(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$receipt =
    PurchaseInvoiceReceiptProjection::project(
        4,
        [
            [
                'order_id'=>10,
                'order_line_id'=>100,
                'project_id'=>4,
                'quantity_milli'=>10000,
            ],
        ],
        [
            [
                'id'=>1,
                'order_line_id'=>100,
                'receipt_key'=>'R-1',
                'quantity_milli'=>12000,
            ],
        ]
    );

$snapshot =
    PurchaseInvoiceReceiptReconciliation::combine(
        4,
        [
            'project_id'=>4,
            'provisional_open_cents'=>400000,
            'forecast_ready'=>false,
        ],
        $receipt
    );

$html =
    PurchaseInvoiceReceiptDashboardView::render(
        $snapshot
    );

foreach ([
    'Materiaalontvangsten',
    'Uitgegeven orders',
    'Volledig ontvangen',
    'Gedeeltelijk ontvangen',
    'Nog te ontvangen',
    'Leveringsafwijkingen',
    '1 ontvangstafwijking(en) beoordelen',
    'momentopname nog niet geverifieerd',
    'niet opnieuw als kosten geboekt',
] as $text) {
    viewCheck(
        str_contains($html,$text),
        'Visible: '.$text
    );
}

viewCheck(
    !str_contains($html,'<input'),
    'No additional manual input fields'
);

viewCheck(
    !str_contains($html,'<script'),
    'No additional scripts'
);

viewCheck(
    $snapshot['provisional_open_cents']
        === 400000,
    'Open order amount unchanged'
);

viewCheck(
    $snapshot['forecast_ready'] === false,
    'Forecast protection preserved'
);

viewCheck(
    str_contains(
        PurchaseInvoiceReceiptDashboardView::render([]),
        'niet beschikbaar'
    ),
    'Missing source not shown as zero'
);

echo "PURCHASE_INVOICE_RECEIPT_DASHBOARD_VIEW=PASS\n";
