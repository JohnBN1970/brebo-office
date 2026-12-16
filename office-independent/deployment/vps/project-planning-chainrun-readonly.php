<?php
declare(strict_types=1);
/** Read-only isolated-chainrun planning evidence. Never connects to active Office-test. */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--check'
    || getenv('OFFICE_PLANNING_CHAINRUN_READ_ONLY') !== 'YES') {
    fwrite(STDERR, "PREFLIGHT=DENIED\n");
    exit(2);
}
$dsn = getenv('OFFICE_INTAKE_PDO_DSN');
if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
    fwrite(STDERR, "PREFLIGHT=INVALID_DSN\n");
    exit(2);
}
try {
    $db = new PDO($dsn, getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test_chainrun_20261202') {
        echo "DATABASE_IDENTITY=BLOCKED\nMUTATIONS=NONE\n";
        exit(2);
    }
    echo "DATABASE_IDENTITY=PASS\n";
    $required = [
        'office_projects'=>['id'],
        'office_project_plan_activities'=>['project_id','code','starts_at','ends_at','planned_minutes'],
        'office_project_start_dossiers'=>['id','project_id','scope_type','scope_id','status','critical_open_points','items_json'],
        'office_project_start_questions'=>['dossier_id','is_critical','answer','decision_text'],
        'office_calc_work_budget_baselines'=>['id','acceptance_transfer_id','locked_at'],
        'office_calc_crm_acceptance_transfers'=>['id','office_project_id'],
        'office_inzet_project_team'=>['project_id','person_id'],
        'office_inzet_people'=>['id','active'],
    ];
    $columns = [];
    foreach ($db->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()") as $row) {
        $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
    }
    $missing = [];
    foreach ($required as $table=>$names) foreach ($names as $name) {
        if (!isset($columns[$table][$name])) $missing[] = $table.'.'.$name;
    }
    echo 'SCHEMA='.($missing === [] ? 'PASS' : 'BLOCKED')."\n";
    echo 'MISSING_COLUMNS='.implode(',',$missing)."\n";
    if ($missing !== []) { echo "MUTATIONS=NONE\n"; exit(1); }
    $projectId = 4;
    $q = $db->prepare('SELECT COUNT(*) FROM office_projects WHERE id=?');
    $q->execute([$projectId]);
    echo 'PROJECT_EXISTS='.((int)$q->fetchColumn() > 0 ? 'YES' : 'NO')."\n";
    $q = $db->prepare('SELECT code,starts_at,ends_at,planned_minutes FROM office_project_plan_activities WHERE project_id=? ORDER BY code');
    $q->execute([$projectId]);
    $activities = $q->fetchAll();
    $q = $db->prepare("SELECT id,status,critical_open_points,items_json FROM office_project_start_dossiers WHERE project_id=? AND scope_type='project' AND scope_id=0 LIMIT 1");
    $q->execute([$projectId]);
    $dossier = $q->fetch();
    $q = $db->prepare('SELECT COUNT(*) FROM office_inzet_project_team t JOIN office_inzet_people p ON p.id=t.person_id WHERE t.project_id=? AND p.active=1');
    $q->execute([$projectId]);
    $staff = (int)$q->fetchColumn() > 0;
    $q = $db->prepare('SELECT COUNT(*) FROM office_calc_work_budget_baselines b JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id WHERE t.office_project_id=? AND b.locked_at IS NOT NULL');
    $q->execute([$projectId]);
    $budget = (int)$q->fetchColumn() > 0;
    require_once dirname(__DIR__,2).'/src/Project/OfficeProjectKickstartPolicy.php';
    require_once dirname(__DIR__,2).'/src/Project/OfficeProjectPlanningTakeoffGate.php';
    require_once dirname(__DIR__,2).'/src/Project/OfficeProjectPlanningReadiness.php';
    $takeoff = (new \Brebo\Office\Project\OfficeProjectPlanningTakeoffGate($db))->isReleased($projectId);
    $readiness = \Brebo\Office\Project\OfficeProjectPlanningReadiness::assess($activities,$takeoff,$staff,$budget);
    echo 'PROJECT_ID='.$projectId."\n";
    echo 'ACTIVITIES='.count($activities)."\n";
    echo 'TAKEOFF_RELEASED='.($takeoff?'YES':'NO')."\n";
    echo 'PERSONNEL_ASSIGNED='.($staff?'YES':'NO')."\n";
    echo 'WORK_BUDGET_LOCKED='.($budget?'YES':'NO')."\n";
    echo 'PLANNING_READY='.($readiness['ready']?'YES':'NO')."\n";
    echo 'BLOCKERS='.json_encode($readiness['blockers'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    echo "MUTATIONS=NONE\nPROJECT_PLANNING_CHAINRUN_PREFLIGHT=PASS\n";
} catch (Throwable $e) {
    fwrite(STDERR,'PROJECT_PLANNING_CHAINRUN_PREFLIGHT=BLOCKED CLASS='.get_class($e)."\nMUTATIONS=NONE\n");
    exit(1);
}
