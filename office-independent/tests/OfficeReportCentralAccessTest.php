<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportCentralAccess;
use Brebo\Office\Documents\OfficeReportApprovalView;

require_once __DIR__.'/../src/Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/../src/Documents/OfficeReportCentralAccess.php';
require_once __DIR__.'/../src/Documents/OfficeReportApprovalView.php';

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

$db=new PDO('sqlite::memory:');
$db->setAttribute(
    PDO::ATTR_ERRMODE,
    PDO::ERRMODE_EXCEPTION
);

$db->exec(
    "CREATE TABLE office_projects(id INTEGER PRIMARY KEY);
     CREATE TABLE office_operator_accounts(
         id INTEGER PRIMARY KEY,active INTEGER
     );
     CREATE TABLE office_project_memberships(
         project_id INTEGER,operator_id INTEGER,permission TEXT
     );
     CREATE TABLE office_module_permissions(
         operator_id INTEGER,module TEXT,permission TEXT
     );

     INSERT INTO office_projects VALUES (12),(13);

     INSERT INTO office_operator_accounts VALUES
         (7,1),(8,1),(9,1),(10,0),(11,1);

     INSERT INTO office_project_memberships VALUES
         (12,7,'manage'),
         (12,8,'read'),
         (12,9,'manage'),
         (12,10,'manage'),
         (13,11,'manage');

     INSERT INTO office_module_permissions VALUES
         (7,'reports','read'),
         (8,'reports','read'),
         (9,'reports','read'),
         (10,'reports','read'),
         (11,'reports','read'),
         (7,'reports','submit'),
         (8,'reports','review'),
         (9,'reports','issue'),
         (10,'reports','review'),
         (11,'reports','review');"
);

$acl=new OfficeReportCentralAccess($db);

$cases=[
    ['7','report.submit','project','12',true],
    ['7','report.review','project','12',false],
    ['8','report.review','project','12',true],
    ['8','report.issue','project','12',false],
    ['9','report.issue','project','12',true],
    ['10','report.review','project','12',false],
    ['11','report.review','project','12',false],
    ['8','report.review','deal','12',false],
    ['8','unknown','project','12',false],
    ['99','report.review','project','12',false]
];

foreach ($cases as $i=>$case) {
    [$actor,$permission,$type,$id,$expected]=$case;

    check(
        'CENTRAL_ACL_'.($i+1),
        $acl($actor,$permission,$type,$id)===$expected
    );
}

$db->exec("DELETE FROM office_module_permissions
    WHERE operator_id=8 AND module='reports'
    AND permission='read'");

check(
    'MISSING_MODULE_READ_DENIED',
    !$acl('8','report.review','project','12')
);

$html=OfficeReportApprovalView::render(
    ['status'=>'draft','revision'=>2],
    ['submit'=>true],
    '/office-test/rapportagestudio',
    'test-token'
);

check('SUBMIT_BUTTON',str_contains(
    $html,'Indienen ter beoordeling'
));

check('CSRF_PRESENT',str_contains(
    $html,'test-token'
));

$html=OfficeReportApprovalView::render(
    ['status'=>'submitted','revision'=>2],
    ['review'=>true],
    '/office-test/rapportagestudio',
    'test-token'
);

check('APPROVE_BUTTON',str_contains($html,'Goedkeuren'));
check('REJECT_BUTTON',str_contains($html,'Afkeuren'));

$html=OfficeReportApprovalView::render(
    ['status'=>'submitted','revision'=>2],
    [],
    '/office-test/rapportagestudio',
    'test-token'
);

check('UNAUTHORIZED_BUTTONS_HIDDEN',
    !str_contains($html,'<button')
);

echo "REPORT_CENTRAL_ACCESS=PASS\n";
