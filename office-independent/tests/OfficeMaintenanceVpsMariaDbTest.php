<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceSchema.php';
use Brebo\Office\Maintenance\OfficeMaintenanceSchema;

$dsn = (string)(getenv('MJOP_SCHEMA_CI_DSN') ?: '');
if (!str_starts_with($dsn, 'mysql:host=127.0.0.1;port=3306;dbname=brebo_office_test;')
    || getenv('MJOP_SCHEMA_CI_USER') !== 'root') {
    throw new RuntimeException('Dedicated disposable MJOP MariaDB fixture required');
}
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root',
    (string)getenv('MJOP_SCHEMA_CI_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$admin->exec('CREATE DATABASE brebo_office_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db = new PDO($dsn, 'root', (string)getenv('MJOP_SCHEMA_CI_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec("CREATE TABLE office_buildings (
 id BIGINT UNSIGNED NOT NULL PRIMARY KEY, building_name VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT INTO office_buildings VALUES (10,'CI fictief onderhoudsgebouw')");
$assert = static function(bool $truth, string $reason): void {
    if (!$truth) throw new RuntimeException('MJOP_MARIADB: '.$reason);
};
$assert(!OfficeMaintenanceSchema::ready($db), 'maintenance must start uninstalled');
OfficeMaintenanceSchema::migrate($db);
$assert(OfficeMaintenanceSchema::ready($db), 'real database migration applies');
OfficeMaintenanceSchema::migrate($db);
$assert(count(OfficeMaintenanceSchema::COLUMNS) === 3, 'exactly three additive tables');
$expected = [
  'office_maintenance_dossiers'=>'office_buildings',
  'office_maintenance_revisions'=>'office_maintenance_dossiers',
  'office_maintenance_reports'=>'office_maintenance_dossiers',
];
foreach ($expected as $child=>$parent) {
    $q=$db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME=?");
    $q->execute([$child,$parent]);
    $assert((int)$q->fetchColumn() === 1, 'FK from '.$child.' to '.$parent);
}
$db->exec("INSERT INTO office_maintenance_dossiers
 (building_id,revision,payload,created_by_operator_id,updated_by_operator_id)
 VALUES (10,1,'{}',1,1)");
$db->exec("INSERT INTO office_maintenance_revisions
 (building_id,revision,payload,action,actor_operator_id)
 VALUES (10,1,'{}','initial',1)");
$rejected=false;
try {
    $db->exec("INSERT INTO office_maintenance_dossiers
        (building_id,revision,payload,created_by_operator_id,updated_by_operator_id)
        VALUES (999,1,'{}',1,1)");
} catch (PDOException $e) { $rejected=true; }
$assert($rejected, 'foreign key prevents orphan maintenance dossier');
$expectedHash=hash('sha256',implode(";\n",OfficeMaintenanceSchema::statements()));
$q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$q->execute([OfficeMaintenanceSchema::MIGRATION]);
$assert(hash_equals($expectedHash,(string)$q->fetchColumn()),'migration ledger checksum');
$db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64)
    WHERE migration_id='building-maintenance-v1'");
$rejected=false;
try { OfficeMaintenanceSchema::migrate($db); }
catch (RuntimeException $e) { $rejected=str_contains($e->getMessage(),'MAINTENANCE_MIGRATION_CHECKSUM_CHANGED'); }
$assert($rejected,'changed migration checksum must fail closed');
echo "MJOP_MARIADB_SCHEMA_LEDGER_FK=PASS\n";
