<?php
declare(strict_types=1);

require_once __DIR__.'/PurchaseInvoiceProjectServiceTest.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceLedgerReader.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceProjectService;
use Brebo\Office\WorkingBudget\PurchaseInvoiceLedgerReader;
use Brebo\Office\Finance\Center\Amounts;

$first = projectPosting(1,400000);
$second = projectPosting(2,300000);

$first['source_hash'] = str_repeat('a',64);
$second['source_hash'] = str_repeat('b',64);

$snapshot = [
    'original_posting_id'=>1,
    'original_source_hash'=>$first['source_hash'],
    'supplier_id'=>7,
    'currency'=>'EUR',
    'credit_line_references'=>[601=>101],
];

$credit = [
    'id'=>201,
    'source_id'=>1,
    'source_kind'=>'purchase_credit',
    'status'=>'booked',
    'snapshot_json'=>json_encode($snapshot),
    'source_hash'=>Amounts::hash($snapshot),
    'lines'=>[
        [
            'id'=>601,
            'office_project_id'=>4,
            'net_cents'=>-100000,
        ],
    ],
];

$finance = PurchaseInvoiceLedgerReader::selectProject(
    4,[$first,$second,$credit]
);

projectCheck(
    3,
    count($finance['postings']),
    'Runtime reader retains booked credit'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    $finance['postings'],
    [projectOrder()],
    [
        projectEvidence(1,400000),
        projectEvidence(2,300000),
    ],
    [70=>7]
);

projectCheck(
    700000,
    $r['gross_posted_purchase_cents'],
    'Gross purchase costs before credits'
);

projectCheck(
    100000,
    $r['booked_credit_cents'],
    'Booked credit included'
);

projectCheck(
    600000,
    $r['posted_purchase_cents'],
    'Net posted purchase costs'
);

projectCheck(
    600000,
    $r['matched_purchase_cents'],
    'Net matched order costs'
);

projectCheck(
    0,
    $r['unmatched_purchase_cents'],
    'All purchase costs reconciled'
);

projectCheck(
    400000,
    $r['provisional_open_cents'],
    'Remaining purchase commitment'
);

projectCheck(
    1000000,
    $r['provisional_purchase_exposure_cents'],
    'No double counting'
);

projectCheck(
    false,
    $r['forecast_ready'],
    'Incomplete sources remain provisional'
);

$reversed = $credit;
$reversed['status'] = 'reversed';

$finance = PurchaseInvoiceLedgerReader::selectProject(
    4,[$first,$second,$reversed]
);

projectCheck(
    2,
    count($finance['postings']),
    'Reversed credit excluded by reader'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    $finance['postings'],
    [projectOrder()],
    [
        projectEvidence(1,400000),
        projectEvidence(2,300000),
    ],
    [70=>7]
);

projectCheck(
    700000,
    $r['posted_purchase_cents'],
    'Reversed credit excluded from costs'
);

projectCheck(
    300000,
    $r['provisional_open_cents'],
    'Original remaining commitment restored'
);

$foreign = $credit;
$foreign['lines'][0]['office_project_id'] = 99;

$finance = PurchaseInvoiceLedgerReader::selectProject(
    4,[$first,$second,$foreign]
);

projectCheck(
    2,
    count($finance['postings']),
    'Foreign project credit excluded'
);

echo "PURCHASE_INVOICE_PROJECT_CREDIT_TEST=PASS\n";
