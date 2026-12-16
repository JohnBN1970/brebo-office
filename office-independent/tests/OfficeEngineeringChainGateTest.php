<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringChainGate.php';
use Brebo\Office\Engineering\OfficeEngineeringChainGate;

$questions=[
 ['status'=>'open','impact'=>'assumption','question'=>'Bevestiging controleren'],
 ['status'=>'open','impact'=>'informational','question'=>'Kleur opgeven'],
];
$calc=OfficeEngineeringChainGate::evaluate('calculation',$questions);
$execution=OfficeEngineeringChainGate::evaluate('execution',$questions);
if ($calc['status']!=='reviewable' || $calc['assumption_count']!==1
    || $execution['status']!=='blocked' || $execution['blocking_count']!==1) {
 throw new RuntimeException('Engineering lifecycle assumption gate regression');
}
$unknown=OfficeEngineeringChainGate::evaluate('quotation_issue',[
 ['status'=>'open','impact'=>'unclassified']
]);
if ($unknown['status']!=='blocked' || $unknown['technical_approval']!==false) {
 throw new RuntimeException('Unknown engineering risk must fail closed');
}
echo "Engineering chain gate PASS\n";
