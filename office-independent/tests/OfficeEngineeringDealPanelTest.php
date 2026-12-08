<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringDealPanel.php';
use Brebo\Office\Engineering\OfficeEngineeringDealPanel;
$reflection=new ReflectionMethod(OfficeEngineeringDealPanel::class,'forAuthorizedDealBuilding');
if ($reflection->getNumberOfRequiredParameters()!==5) {
 throw new RuntimeException('Deal and building permissions must be explicit');
}
echo "Engineering Deal panel contract PASS\n";
