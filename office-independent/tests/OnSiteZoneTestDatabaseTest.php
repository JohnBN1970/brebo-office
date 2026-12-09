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

[$groups,$routes,$schemas,$dependencies]=require __DIR__.'/../src/Approval/office-test-diagnostic-profiles.php';
foreach (['office_onsite_event_inbox','office_building_zones','office_project_memberships','office_account_personnel_links','office_inzet_people'] as $table) {
 if (!in_array($table,$groups['OnSite'][1],true) || empty($schemas['OnSite'][$table])) throw new RuntimeException('Missing OnSite diagnostic contract: '.$table);
}
if (!in_array('revision',$schemas['OnSite']['office_building_zones'],true)) throw new RuntimeException('Missing zone revision check');
echo "ONSITE_DIAGNOSTIC_CONTRACT_PASS\n";
