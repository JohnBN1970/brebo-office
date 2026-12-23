<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditBooking.php';

use Brebo\Office\Finance\Center\PurchaseCreditBooking as Booking;
use Brebo\Office\Finance\Center\PurchaseCreditHistory as History;

function bookingCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function bookingRejected(Closure $action): bool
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
            'category'=>'material',
            'net_cents'=>400000,
            'vat_cents'=>84000,
            'gross_cents'=>484000,
        ],
        502=>[
            'category'=>'subcontract',
            'net_cents'=>200000,
            'vat_cents'=>42000,
            'gross_cents'=>242000,
        ],
    ],
];

$history = History::project($original,[]);

$lines = [
    [
        'original_line_id'=>501,
        'net_cents'=>100000,
        'vat_cents'=>21000,
        'gross_cents'=>121000,
    ],
    [
        'original_line_id'=>502,
        'net_cents'=>50000,
        'vat_cents'=>10500,
        'gross_cents'=>60500,
    ],
];

$r = Booking::prepare(
    $original,$history,'CN-2026-001',$lines
);

bookingCheck(
    $r['net_cents'] === -150000,
    'Combined net credit correct'
);

bookingCheck(
    $r['vat_cents'] === -31500,
    'Combined VAT credit correct'
);

bookingCheck(
    $r['gross_cents'] === -181500,
    'Combined gross credit correct'
);

bookingCheck(
    count($r['lines']) === 2,
    'Multiple credit lines retained'
);

bookingCheck(
    $r['lines'][0]['category'] === 'material',
    'Material category retained'
);

bookingCheck(
    $r['lines'][1]['category'] === 'subcontract',
    'Subcontract category retained'
);

bookingCheck(
    $r['lines'][0]['office_project_id'] === 4,
    'Project retained'
);

bookingCheck(
    $r['supplier_id'] === 20,
    'Supplier retained'
);

bookingCheck(
    $r['original_posting_id'] === 101,
    'Original invoice reference retained'
);

$reordered = Booking::prepare(
    $original,$history,'CN-2026-001',
    array_reverse($lines)
);

bookingCheck(
    $reordered['proposal_hash'] === $r['proposal_hash'],
    'Stable proposal hash'
);

bookingCheck(
    bookingRejected(fn()=>Booking::prepare(
        $original,$history,'',$lines
    )),
    'Missing credit number rejected'
);

bookingCheck(
    bookingRejected(fn()=>Booking::prepare(
        $original,$history,'CN-001',[]
    )),
    'Empty credit rejected'
);

bookingCheck(
    bookingRejected(fn()=>Booking::prepare(
        $original,$history,'CN-001',
        [$lines[0],$lines[0]]
    )),
    'Duplicate original line rejected'
);

$changed = $lines;
$changed[0]['original_line_id'] = 999;

bookingCheck(
    bookingRejected(fn()=>Booking::prepare(
        $original,$history,'CN-001',$changed
    )),
    'Unknown original line rejected'
);

$changed = $lines;
$changed[0]['net_cents'] = 500000;
$changed[0]['vat_cents'] = 105000;
$changed[0]['gross_cents'] = 605000;

bookingCheck(
    bookingRejected(fn()=>Booking::prepare(
        $original,$history,'CN-001',$changed
    )),
    'Overcredit rejected'
);

$changedHistory = $history;
$changedHistory['original_posting_id'] = 999;

bookingCheck(
    bookingRejected(fn()=>Booking::prepare(
        $original,$changedHistory,'CN-001',$lines
    )),
    'Unrelated credit history rejected'
);

bookingCheck(
    $r['booking_authorized'] === false,
    'Proposal cannot authorize booking'
);

bookingCheck(
    $r['transaction_required'] === true,
    'Transaction explicitly required'
);

bookingCheck(
    $r['duplicate_check_required'] === true,
    'Duplicate check explicitly required'
);

echo "PURCHASE_CREDIT_BOOKING_TEST=PASS\n";
