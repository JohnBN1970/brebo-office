<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Inzet/OnSiteZoneTestDatabase.php';
use Brebo\Office\Inzet\OnSiteZoneTestDatabase;
foreach ([
 ['localhost','brebo_office_test','brebo_office_test',true],
 ['127.0.0.1','u213420663_office_test','u213420663_office_test',true],
 ['localhost','brebo_office','brebo_office',false],
 ['localhost','brebo_office_test','brebo_office',false],
 ['localhost','brebo_office_test','u213420663_office_test',false],
 ['remote.example','brebo_office_test','brebo_office_test',false],
] as [$host,$name,$user,$expected]) {
 $dsn="mysql:host=$host;dbname=$name;charset=utf8mb4";
 if (OnSiteZoneTestDatabase::allows($dsn,$user)!==$expected) throw new RuntimeException('Unexpected database scope decision');
 if (OnSiteZoneTestDatabase::allows($dsn.';dbname=brebo_office',$user)) throw new RuntimeException('Duplicate database accepted');
}
echo "ONSITE_ZONE_DATABASE_SCOPE_PASS\n";
