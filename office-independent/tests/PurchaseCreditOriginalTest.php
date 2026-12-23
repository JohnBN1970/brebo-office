<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditOriginal.php';

use Brebo\Office\Finance\Center\PurchaseCreditOriginal as Original;

function creditCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function creditRejected(Closure $action): bool
{
    try {
        $action();
    } catch (DomainException $error) {
        return true;
    }

    return false;
}

$posting = [
    'id'=>101,
    'source_kind'=>'purchase',
    'status'=>'booked',
    'source_hash'=>str_repeat('a',64),
    'snapshot_json'=>json_encode([
        'supplier_id'=>20,
        'currency'=>'EUR',
    ]),
    'lines'=>[
        [
            'id'=>501,
            'office_project_id'=>4,
            'category'=>'material',
            'net_cents'=>400000,
            'vat_cents'=>84000,
            'gross_cents'=>484000,
        ],
        [
            'id'=>502,
            'office_project_id'=>5,
            'category'=>'material',
            'net_cents'=>300000,
            'vat_cents'=>63000,
            'gross_cents'=>363000,
        ],
    ],
];

$r = Original::validate($posting,4,20);

creditCheck(
    $r['original_posting_id'] === 101,
    'Original posting identified'
);

creditCheck(
    count($r['lines']) === 1,
    'Only requested project lines retained'
);

creditCheck(
    $r['lines'][501]['net_cents'] === 400000,
    'Original line amount retained'
);

creditCheck(
    $r['lines'][501]['category'] === 'material',
    'Original cost category retained'
);

creditCheck(
    creditRejected(fn()=>Original::validate(
        $posting,4,21
    )),
    'Different supplier rejected'
);

creditCheck(
    creditRejected(fn()=>Original::validate(
        $posting,99,20
    )),
    'Unknown project rejected'
);

$changed = $posting;
$changed['status'] = 'reversed';

creditCheck(
    creditRejected(fn()=>Original::validate(
        $changed,4,20
    )),
    'Reversed invoice rejected'
);

$changed = $posting;
$changed['status'] = 'draft';

creditCheck(
    creditRejected(fn()=>Original::validate(
        $changed,4,20
    )),
    'Draft invoice rejected'
);

$changed = $posting;
$changed['source_kind'] = 'manual';

creditCheck(
    creditRejected(fn()=>Original::validate(
        $changed,4,20
    )),
    'Nonpurchase posting rejected'
);

$changed = $posting;
$changed['source_hash'] = '';

creditCheck(
    creditRejected(fn()=>Original::validate(
        $changed,4,20
    )),
    'Missing source hash rejected'
);

$changed = $posting;
$changed['lines'][] = $changed['lines'][0];

creditCheck(
    creditRejected(fn()=>Original::validate(
        $changed,4,20
    )),
    'Duplicate original line rejected'
);

$requested = [
    'net_cents'=>100000,
    'vat_cents'=>21000,
    'gross_cents'=>121000,
];

$credit = Original::validateLineCredit(
    $r,501,[],$requested
);

creditCheck(
    $credit['credit_net_cents'] === -100000,
    'Partial line credit calculated'
);

creditCheck(
    $credit['remaining']['net_cents'] === 300000,
    'Remaining original line amount'
);

creditCheck(
    creditRejected(
        fn()=>Original::validateLineCredit(
            $r,502,[],$requested
        )
    ),
    'Other project line cannot be credited'
);

$previous = [
    [
        'id'=>1,
        'original_line_id'=>501,
    ] + $requested,
];

$credit = Original::validateLineCredit(
    $r,501,$previous,$requested
);

creditCheck(
    $credit['remaining']['net_cents'] === 200000,
    'Cumulative line credit calculated'
);

$previous[0]['original_line_id'] = 502;

creditCheck(
    creditRejected(
        fn()=>Original::validateLineCredit(
            $r,501,$previous,$requested
        )
    ),
    'Unrelated credit rejected'
);

creditCheck(
    $r['booking_authorized'] === false,
    'Validation does not authorize booking'
);

echo "PURCHASE_CREDIT_ORIGINAL_TEST=PASS\n";
