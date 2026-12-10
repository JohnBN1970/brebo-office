<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDwellingRepository.php';
use Brebo\Office\Buildings\OfficeBuildingDwellingRepository;
function verify(bool $ok,string $why):void {if (!$ok) throw new RuntimeException($why);}
$dsn=getenv('OFFICE_BAG_CI_DSN');
if ($dsn!=='mysql:host=127.0.0.1;port=3306;dbname=bag_dwellings_ci;charset=utf8mb4') throw new RuntimeException('Dedicated fixture required.');
$db=new PDO($dsn,getenv('OFFICE_BAG_CI_USER'),getenv('OFFICE_BAG_CI_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_buildings(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL,can_edit_crm TINYINT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_building_register_grants(building_id BIGINT UNSIGNED NOT NULL,operator_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(building_id,operator_id)) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_housing_types(id BIGINT UNSIGNED PRIMARY KEY,building_id BIGINT UNSIGNED NOT NULL,code VARCHAR(100),name VARCHAR(100)) ENGINE=InnoDB');
$db->exec(file_get_contents(dirname(__DIR__).'/deployment/hostinger/sql/office-test-building-dwellings-schema-review.sql'));
$db->exec('INSERT INTO office_buildings VALUES(1,1),(2,1)');
$db->exec('INSERT INTO office_operator_accounts VALUES(1,1,1),(2,1,1)');
$db->exec('INSERT INTO office_building_register_grants VALUES(1,1),(2,2)');
$db->exec("INSERT INTO office_housing_types VALUES(1,1,'A','Type A'),(2,2,'B','Type B')");
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_BUILDING_DWELLING_BAG_SCHEMA_VERIFIED=enabled');
$r=new OfficeBuildingDwellingRepository($db);
verify(!$r->bagReady(),'Missing schema must remain gated');
$manual=$r->create(1,1,['dwelling_code'=>'M1','house_number'=>'92']);
$row=$r->listing(1,1)[0];
verify($r->classify(1,1,[$manual.':'.OfficeBuildingDwellingRepository::classificationRevision($row)],['floor_label'=>'1','housing_type_id'=>'1'])===1,'Existing schema group classification');
$db->exec(file_get_contents(dirname(__DIR__).'/deployment/vps/sql/office-building-dwelling-bag-REVIEW.sql'));
verify($r->bagReady(),'Schema and unique keys');
$entry=static fn($id,$address,$number)=>['id'=>$id,'address_id'=>$address,'street'=>'Voorbeeldstraat','number'=>$number,'postal'=>'1234 AB','city'=>'Test','area'=>75,'use'=>'woonfunctie','pands'=>['0518100000000001']];
$a=$entry('0518010000000001','0518200000000001','91A');
$b=$entry('0518010000000002','0518200000000002','92');
verify($r->importBag(1,1,[$a,$b])===['added'=>1,'skipped'=>1],'Import and manual duplicate');
verify($r->importBag(1,1,[$a])===['added'=>0,'skipped'=>1],'Idempotent import');
verify($r->importBag(2,2,[$a])===['added'=>0,'skipped'=>1],'No duplicate across blocks');
$rows=$r->listing(1,1);$bag=array_values(array_filter($rows,static fn($v)=>!empty($v['bag_vbo_id'])))[0];
verify($bag['bag_street']==='Voorbeeldstraat'&&(int)$bag['bag_area_m2']===75&&$bag['floor_label']===null,'Official fields and unknown floor');
$selection=$bag['id'].':'.OfficeBuildingDwellingRepository::classificationRevision($bag);
verify($r->classify(1,1,[$selection],['floor_label'=>'2','entrance_label'=>'P1','housing_type_id'=>'1'])===1,'Portiek and type classification');
try {$r->classify(1,1,[$selection],['floor_label'=>'3']);throw new LogicException('Stale revision accepted');} catch (DomainException) {}
$bag=array_values(array_filter($r->listing(1,1),static fn($v)=>!empty($v['bag_vbo_id'])))[0];
verify($bag['floor_label']==='2'&&$bag['entrance_label']==='P1','Classification persisted');
try {$r->update(1,1,(int)$bag['id'],['dwelling_code'=>$bag['dwelling_code'],'house_number'=>'99','floor_label'=>'2','housing_type_id'=>'1'],OfficeBuildingDwellingRepository::revision($bag));throw new LogicException('Official address overwritten');} catch (DomainException) {}
try {$r->classify(2,1,[$bag['id'].':'.OfficeBuildingDwellingRepository::classificationRevision($bag)],['floor_label'=>'9']);throw new LogicException('Unauthorized building updated');} catch (DomainException) {}
verify($r->listing(2,1)===[],'Building isolation');
echo "OFFICE_BAG_DWELLINGS_MARIADB_OK\n";
