<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Inzet/OnSiteOfficeProjectMapSeed.php';
require_once dirname(__DIR__).'/src/Inzet/OnSiteOfficeProjectMapRepository.php';
use Brebo\Office\Inzet\OnSiteOfficeProjectMapRepository;
$dsn=getenv('OFFICE_INZET_TEST_DSN') ?: '';
if (!str_contains($dsn,'dbname=office_inzet_ci')) throw new RuntimeException('CI database required');
$db=new PDO($dsn,getenv('OFFICE_INZET_TEST_USER') ?: '',getenv('OFFICE_INZET_TEST_PASSWORD') ?: '',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TEMPORARY TABLE office_projects (id BIGINT PRIMARY KEY)');
$db->exec('CREATE TEMPORARY TABLE office_operator_accounts (id BIGINT PRIMARY KEY, active TINYINT)');
$db->exec('CREATE TEMPORARY TABLE office_project_memberships (project_id BIGINT, operator_id BIGINT, permission VARCHAR(20))');
$db->exec('CREATE TEMPORARY TABLE office_buildings (id BIGINT PRIMARY KEY, latitude DECIMAL(10,7), longitude DECIMAL(10,7), active TINYINT)');
$db->exec('CREATE TEMPORARY TABLE office_project_buildings (project_id BIGINT, building_id BIGINT)');
$db->exec("INSERT INTO office_projects VALUES (17),(18),(19)");
$db->exec("INSERT INTO office_buildings VALUES (1,NULL,NULL,1),(2,51.5,4.3,1),(3,52,5,1),(4,53,6,0),(5,0,0,1),(6,51,4,1)");
$db->exec("INSERT INTO office_project_buildings VALUES (17,1),(17,2),(17,4),(17,5),(17,6),(18,3),(19,1)");
$db->exec("INSERT INTO office_operator_accounts VALUES (10,1),(11,0),(12,1)");
$db->exec("INSERT INTO office_project_memberships VALUES (17,10,'manage'),(18,10,'read'),(17,11,'manage'),(19,12,'manage')");
$repo=new OnSiteOfficeProjectMapRepository($db);
if ($repo->forManager(10,17)['project_id']!=='17') throw new RuntimeException('Authorized project missing');
if ($repo->forManager(10,17)['latitude']!==51.5 || $repo->forManager(10,17,6)['latitude']!==51.0) throw new RuntimeException('Building selection failed');
foreach ([1,3,4,5] as $building) {
  $denied=false;
  try {$repo->forManager(10,17,$building);} catch (RuntimeException | InvalidArgumentException $e) {$denied=true;}
  if (!$denied) throw new RuntimeException('Invalid or unrelated building accepted');
}
foreach ([[10,18],[11,17],[12,17],[12,19]] as [$operator,$project]) {
  $denied=false;
  try {$repo->forManager($operator,$project);} catch (RuntimeException | InvalidArgumentException $e) {$denied=true;}
  if (!$denied) throw new RuntimeException('Project map access not denied');
}
echo "Office project map MySQL access checks passed\n";
