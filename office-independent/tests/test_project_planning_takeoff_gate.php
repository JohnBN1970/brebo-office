<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Project/OfficeProjectKickstartPolicy.php';
require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningTakeoffGate.php';

use Brebo\Office\Project\OfficeProjectKickstartPolicy;
use Brebo\Office\Project\OfficeProjectPlanningTakeoffGate;

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "PROJECT_PLANNING_TAKEOFF_GATE=SKIP_NO_SQLITE\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_project_start_dossiers (id INTEGER PRIMARY KEY,project_id INTEGER,scope_type TEXT,scope_id INTEGER,status TEXT,critical_open_points INTEGER,items_json TEXT)');
$db->exec('CREATE TABLE office_project_start_questions (dossier_id INTEGER,is_critical INTEGER,answer TEXT,decision_text TEXT)');
$items = array_fill_keys(OfficeProjectKickstartPolicy::REQUIRED_ITEMS, true);
$insert = $db->prepare('INSERT INTO office_project_start_dossiers (id,project_id,scope_type,scope_id,status,critical_open_points,items_json) VALUES (?,?,?,?,?,?,?)');
$insert->execute([1,4,'project',0,'draft',0,json_encode($items,JSON_THROW_ON_ERROR)]);
$gate = new OfficeProjectPlanningTakeoffGate($db);
$assert = static function(bool $actual,bool $expected,string $name): void {
    if ($actual !== $expected) throw new RuntimeException($name);
};
$assert($gate->isReleased(4),false,'Draft dossier allowed');
$db->exec("UPDATE office_project_start_dossiers SET status='released',critical_open_points=2 WHERE id=1");
$assert($gate->isReleased(4),false,'Critical open points allowed');
$db->exec('UPDATE office_project_start_dossiers SET critical_open_points=0 WHERE id=1');
$assert($gate->isReleased(4),true,'Valid released dossier blocked');
$db->exec("INSERT INTO office_project_start_questions (dossier_id,is_critical,answer,decision_text) VALUES (1,1,'','')");
$assert($gate->isReleased(4),false,'Unresolved critical question allowed');
$db->exec("UPDATE office_project_start_questions SET answer='Ja',decision_text='Akkoord'");
$assert($gate->isReleased(4),true,'Resolved critical question blocked');
$missing = $items;
$missing['projectteam'] = false;
$update = $db->prepare('UPDATE office_project_start_dossiers SET items_json=? WHERE id=1');
$update->execute([json_encode($missing,JSON_THROW_ON_ERROR)]);
$assert($gate->isReleased(4),false,'Incomplete checklist allowed');
$assert($gate->isReleased(5),false,'Other project dossier allowed');
$assert($gate->isReleased(0),false,'Invalid project allowed');
$db->exec("UPDATE office_project_start_dossiers SET scope_type='building',scope_id=9 WHERE id=1");
$assert($gate->isReleased(4),false,'Building dossier allowed as project dossier');
echo "PROJECT_PLANNING_TAKEOFF_GATE=PASS\n";
