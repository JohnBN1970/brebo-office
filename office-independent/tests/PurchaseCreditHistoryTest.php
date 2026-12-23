<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditHistory.php';

use Brebo\Office\Finance\Center\PurchaseCreditHistory as History;
use Brebo\Office\Finance\Center\PurchaseCreditOriginal as Original;

function historyCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function historyRejected(Closure $action): bool
{
    try {
        $action();
    } catch (DomainException $error) {
        return true;
    }

    return false;
}

$original = [
    'original_posting_id'=>101,
    'original_source_hash'=>str_repeat('a',64),
    'supplier_id'=>20,
    'project_id'=>4,
    'lines'=>[
        501=>[
            'net_cents'=>400000,
            'vat_cents'=>84000,
            'gross_cents'=>484000,
        ],
    ],
];

function creditPosting(
    int $id,
    int $lineId,
    int $net
): array {
    $vat = intdiv($net*21,100);

    return [
        'id'=>$id,
        'source_kind'=>'purchase_credit',
        'status'=>'booked',
        'snapshot_json'=>json_encode([
            'original_posting_id'=>101,
            'original_source_hash'=>str_repeat('a',64),
            'supplier_id'=>20,
            'currency'=>'EUR',
            'credit_line_references'=>[
                $lineId=>501,
            ],
        ]),
        'lines'=>[
            [
                'id'=>$lineId,
                'office_project_id'=>4,
                'net_cents'=>-$net,
                'vat_cents'=>-$vat,
                'gross_cents'=>-($net+$vat),
            ],
        ],
    ];
}

$c1 = creditPosting(201,601,100000);
$c2 = creditPosting(202,602,50000);

$r = History::project($original,[$c1,$c2]);

historyCheck(
    $r['credit_posting_count'] === 2,
    'Two booked credits identified'
);

historyCheck(
    count($r['history_by_line'][501]) === 2,
    'Credits linked to original line'
);

$next = Original::validateLineCredit(
    $original,
    501,
    $r['history_by_line'][501],
    [
        'net_cents'=>50000,
        'vat_cents'=>10500,
        'gross_cents'=>60500,
    ]
);

historyCheck(
    $next['remaining']['net_cents'] === 200000,
    'Cumulative credit balance correct'
);

historyCheck(
    historyRejected(fn()=>History::project(
        $original,[$c1,$c1]
    )),
    'Duplicate credit posting rejected'
);

historyCheck(
    historyRejected(fn()=>History::project(
        $original,[$c1,creditPosting(203,603,350000)]
    )),
    'Cumulative overcredit rejected'
);

$changed = $c1;
$changed['status'] = 'reversed';

$r = History::project($original,[$changed]);

historyCheck(
    $r['credit_posting_count'] === 0,
    'Reversed credit excluded'
);

$changed = $c1;
$changed['status'] = 'draft';

$r = History::project($original,[$changed]);

historyCheck(
    $r['credit_posting_count'] === 0,
    'Draft credit excluded'
);

$changed = $c1;
$changed['lines'][0]['net_cents'] = 100000;

historyCheck(
    historyRejected(fn()=>History::project(
        $original,[$changed]
    )),
    'Positive credit posting rejected'
);

$changed = $c1;
$changed['lines'][0]['office_project_id'] = 5;

historyCheck(
    historyRejected(fn()=>History::project(
        $original,[$changed]
    )),
    'Cross-project credit rejected'
);

$changed = $c1;
$snapshot = json_decode(
    $changed['snapshot_json'],true
);
$snapshot['supplier_id'] = 21;
$changed['snapshot_json'] = json_encode($snapshot);

historyCheck(
    historyRejected(fn()=>History::project(
        $original,[$changed]
    )),
    'Supplier mismatch rejected'
);

$changed = $c1;
$snapshot = json_decode(
    $changed['snapshot_json'],true
);
$snapshot['original_source_hash'] = str_repeat('b',64);
$changed['snapshot_json'] = json_encode($snapshot);

historyCheck(
    historyRejected(fn()=>History::project(
        $original,[$changed]
    )),
    'Changed original source rejected'
);

$changed = $c1;
$snapshot = json_decode(
    $changed['snapshot_json'],true
);
$snapshot['credit_line_references'] = [];
$changed['snapshot_json'] = json_encode($snapshot);

historyCheck(
    historyRejected(fn()=>History::project(
        $original,[$changed]
    )),
    'Missing line reference rejected'
);

$r = History::project($original,[$c1,$c2]);

historyCheck(
    $r['credit_history_complete'] === false,
    'Database completeness not assumed'
);

historyCheck(
    $r['booking_authorized'] === false,
    'History projection cannot authorize booking'
);

echo "PURCHASE_CREDIT_HISTORY_TEST=PASS\n";
