<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringDealPanel.php';
use Brebo\Office\Engineering\OfficeEngineeringDealPanel;
$reflection=new ReflectionMethod(OfficeEngineeringDealPanel::class,'forAuthorizedDealBuilding');
if ($reflection->getNumberOfRequiredParameters()!==5) {
 throw new RuntimeException('Deal and building permissions must be explicit');
}
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach ([[false,true],[true,false],[false,false]] as [$dealGranted,$buildingGranted]) {
        try {
            OfficeEngineeringDealPanel::forAuthorizedDealBuilding($db,10,8,$dealGranted,$buildingGranted);
            throw new RuntimeException('Unauthorized engineering history was allowed');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Geen toegang tot engineeringgegevens') throw $error;
        }
    }
}
echo "Engineering Deal panel contract PASS\n";
