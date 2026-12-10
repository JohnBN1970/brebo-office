<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportAuthorization;

require_once __DIR__
    .'/../src/Documents/OfficeReportAuthorization.php';

$auth = new OfficeReportAuthorization(
    static fn($actor,$type,$id,$action) =>
        $actor === '7' && $id === '12',
    static fn($actor,$type,$id,$action) =>
        $actor === '7' && $id === '15'
        && $action !== 'export'
);

$cases = [
    ['7','project','12','read',true],
    ['7','project','12','edit',true],
    ['7','project','12','export',true],
    ['7','deal','15','read',true],
    ['7','deal','15','edit',true],
    ['7','deal','15','export',false],
    ['8','project','12','read',false],
    ['8','deal','15','edit',false],
    ['7','deal','12','read',false],
    ['7','project','15','read',false],
    ['7','unknown','12','read',false],
    ['0','project','12','read',false],
    ['7','deal','0','read',false],
    ['7','deal','15','delete',false]
];

foreach ($cases as $i => $case) {
    [$actor,$type,$id,$action,$expected] = $case;

    if ($auth($actor,$type,$id,$action) !== $expected) {
        throw new RuntimeException('Case '.$i.' FAIL');
    }

    echo 'CASE_'.($i+1)." PASS\n";
}

echo "REPORT_AUTHORIZATION=PASS\n";
