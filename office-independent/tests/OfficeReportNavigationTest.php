<?php
declare(strict_types=1);

use Brebo\Office\Crm\OfficeCrmFunnelViews;

require_once __DIR__.'/../src/Crm/OfficeCrmFunnel.php';
require_once __DIR__.'/../src/Crm/OfficeCrmFunnelViews.php';

$items=[
    ['id'=>1,'name'=>'Open Deal','stage'=>'proposal','due_date'=>'2026-12-07'],
    ['id'=>2,'name'=>'Gegund','stage'=>'won','project_id'=>12,'due_date'=>'2026-12-07'],
    ['id'=>3,'name'=>'Verloren','stage'=>'lost','due_date'=>'2026-12-07']
];

function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

putenv('OFFICE_TEST_REPORT_STUDIO_ENABLED=disabled');
putenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED=enabled');

check(
    !str_contains(OfficeCrmFunnelViews::render($items,'list'),'rapportagestudio?'),
    'DISABLED_LINK_HIDDEN'
);

putenv('OFFICE_TEST_REPORT_STUDIO_ENABLED=enabled');

foreach (['kanban','list','calendar'] as $view) {
    $html=OfficeCrmFunnelViews::render(
        $items,$view,'/office-test/crm/verkoopkansen',true
    );

    foreach ([1,2,3] as $id) {
        check(
            str_contains($html,'context=deal&amp;id='.$id.'&amp;report=rapportage'),
            strtoupper($view).'_DEAL_'.$id
        );
    }

    check(str_contains($html,'calculatie/start?opportunity_id=1'),
        strtoupper($view).'_CALC_PRESERVED');

    check(str_contains($html,'projecten/detail?id=12'),
        strtoupper($view).'_PROJECT_PRESERVED');
}

putenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED=disabled');

check(
    !str_contains(OfficeCrmFunnelViews::render($items,'list'),'rapportagestudio?'),
    'UNVERIFIED_SCHEMA_LINK_HIDDEN'
);

echo "REPORT_NAVIGATION=PASS\n";
