<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringAuthorizationGuard.php';
use Brebo\Office\Engineering\OfficeEngineeringAuthorizationGuard as Guard;

$memo=['created_by'=>'operator-1','building_id'=>8,'status'=>'review'];
Guard::requireReviewer($memo,'operator-2',true,8);
$cases=[
    [$memo,'operator-1',true,8],
    [$memo,'operator-2',false,8],
    [$memo,'operator-2',true,9],
    [$memo,'',true,8],
    [array_diff_key($memo,['created_by'=>true]),'operator-2',true,8],
    [array_merge($memo,['status'=>'draft']),'operator-2',true,8],
];
foreach ($cases as [$persisted,$actor,$canApprove,$building]) {
    try {
        Guard::requireReviewer($persisted,$actor,$canApprove,$building);
        throw new LogicException('Unauthorized review accepted');
    } catch (RuntimeException $expected) {
        if ($expected instanceof LogicException) throw $expected;
    }
}
echo "Engineering reviewer authorization guard PASS\n";
