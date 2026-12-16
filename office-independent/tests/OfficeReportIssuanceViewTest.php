<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Documents/OfficeReportApprovalView.php';

use Brebo\Office\Documents\OfficeReportApprovalView;

function check(string $label,bool $valid):void {
    if (!$valid) {
        throw new RuntimeException($label.' FAIL');
    }

    echo $label." PASS\n";
}

$url='/office-test/rapportagestudio?context=project&id=12&report=R1';
$csrf=str_repeat('a',64);

$approved=[
    'status'=>'approved',
    'revision'=>3
];

$issued=[
    'status'=>'issued',
    'revision'=>3,
    'report_number'=>'R2026-000001'
];

$render=static fn(array $state,array $rights):string =>
    OfficeReportApprovalView::render(
        $state,$rights,$url,$csrf
    );

$html=$render($approved,[
    'issue'=>true,
    'issuance_enabled'=>true
]);

check(
    'ISSUE_BUTTON_VISIBLE',
    str_contains($html,'Definitief uitgeven')
);

check(
    'ISSUE_ACTION_PRESENT',
    str_contains($html,'value="issue"')
);

check(
    'CSRF_PRESENT',
    str_contains($html,$csrf)
);

check(
    'REVISION_PRESENT',
    str_contains($html,'value="3"')
);

check(
    'UNAUTHORIZED_ISSUE_HIDDEN',
    !str_contains(
        $render($approved,[
            'issue'=>false,
            'issuance_enabled'=>true
        ]),
        'Definitief uitgeven'
    )
);

check(
    'DISABLED_ISSUE_HIDDEN',
    !str_contains(
        $render($approved,['issue'=>true]),
        'Definitief uitgeven'
    )
);

$html=$render($issued,['download'=>true]);

check(
    'ISSUED_STATUS_VISIBLE',
    str_contains($html,'Uitgegeven')
);

check(
    'REPORT_NUMBER_VISIBLE',
    str_contains($html,'R2026-000001')
);

check(
    'FINAL_DOWNLOAD_VISIBLE',
    str_contains($html,'view=issued-pdf&amp;revision=3')
);

check(
    'NO_SECOND_ISSUE_BUTTON',
    !str_contains($html,'Definitief uitgeven')
);

check(
    'UNAUTHORIZED_DOWNLOAD_HIDDEN',
    !str_contains(
        $render($issued,['download'=>false]),
        'view=issued-pdf'
    )
);

echo "REPORT_ISSUANCE_VIEW=PASS\n";
