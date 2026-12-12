<?php
declare(strict_types=1);

use Brebo\Office\Maintenance\OfficeMaintenanceReferenceLibrary;

if(PHP_SAPI!=='cli'||$argc!==2){fwrite(STDERR,"Gebruik: php maintenance-reference-check.php <private Office-documentroot>\n");exit(2);}
require_once dirname(__DIR__,2).'/src/Maintenance/OfficeMaintenanceReferenceLibrary.php';
try {
    $result=OfficeMaintenanceReferenceLibrary::load($argv[1]);
    foreach($result['counts'] as $key=>$value)echo 'MJOP_REFERENCE_'.strtoupper($key).'='.$value."\n";
    foreach($result['hashes'] as $key=>$value)echo 'MJOP_REFERENCE_SHA256_'.strtoupper($key).'='.$value."\n";
    echo "MJOP_REFERENCE_READ_ONLY=PASS\n";
}catch(Throwable $e){fwrite(STDERR,"MJOP_REFERENCE_CHECK=FAILED\n");exit(1);}
