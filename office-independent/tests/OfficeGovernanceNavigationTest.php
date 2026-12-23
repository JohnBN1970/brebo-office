<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Intake/OfficeNavigation.php';
require_once dirname(__DIR__).'/src/Intake/OfficeMount.php';
use Brebo\Office\Intake\OfficeNavigation;
use Brebo\Office\Intake\OfficeMount;
$check=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_GOVERNANCE_ENABLED=enabled');
$navDbPath = tempnam(sys_get_temp_dir(), 'cc-nav-');
register_shutdown_function(static function() use ($navDbPath): void {
    @unlink($navDbPath);
});

putenv('OFFICE_INTAKE_PDO_DSN=sqlite:'.$navDbPath);
putenv('OFFICE_INTAKE_DB_USER=');
putenv('OFFICE_INTAKE_DB_PASSWORD=');

$navDb = new PDO('sqlite:'.$navDbPath);
$navDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$navDb->exec("
CREATE TABLE office_operator_accounts(
    id INTEGER PRIMARY KEY,
    active INTEGER,
    can_edit_crm INTEGER
);
CREATE TABLE office_operator_sessions(
    token_hash TEXT PRIMARY KEY,
    operator_id TEXT,
    expires_at TEXT,
    revoked_at TEXT
);
CREATE TABLE office_module_permissions(
    operator_id INTEGER,
    module TEXT,
    permission TEXT
);
CREATE TABLE office_test_site_administrators(
    operator_id INTEGER PRIMARY KEY
);
INSERT INTO office_operator_accounts VALUES
    (17,1,1),(18,1,0);
INSERT INTO office_module_permissions VALUES
    (17,'crm','read_all'),(17,'crm','edit');
INSERT INTO office_test_site_administrators VALUES(17);
");

$navCookie = \Brebo\Office\Intake\OfficeMount::cookieName('session');
$navAdminToken = bin2hex(random_bytes(32));
$navEmployeeToken = bin2hex(random_bytes(32));

$navInsert = $navDb->prepare(
    'INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)'
);

foreach ([17=>$navAdminToken,18=>$navEmployeeToken] as $id=>$token) {
    $navInsert->execute([
        hash('sha256',$token),
        (string)$id,
        gmdate('Y-m-d H:i:s',time()+3600)
    ]);
}



foreach (['procurement','quality','risk'] as $module) {
    $stmt = $navDb->prepare(
        'INSERT INTO office_module_permissions
         (operator_id,module,permission) VALUES (?,?,?)'
    );
    $stmt->execute([17,$module,'read']);
}

$_COOKIE[$navCookie]=$navAdminToken;

putenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED=disabled');
$check(!str_contains(OfficeNavigation::mainV2('/office-test/'),'/office-test/risicos'),'schema gate');
putenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED=enabled');
foreach(['kwaliteit','risicos','inkoop'] as $route){
    $check(str_contains(OfficeNavigation::mainV2('/office-test/'.$route),'/office-test/'.$route),'native menu destination');
    $check(str_contains(OfficeNavigation::main($route),'/office-test/'.$route),'legacy menu destination');
    $check(OfficeMount::route($route,['project_id'=>10])==='/office-test/'.$route.'?project_id=10','native context route');
}

$_COOKIE[$navCookie]=$navEmployeeToken;

foreach(['kwaliteit','risicos','inkoop'] as $route){
    $check(
        !str_contains(
            OfficeNavigation::mainV2('/office-test/'),
            '/office-test/'.$route
        ),
        'unauthorized V2 menu hidden: '.$route
    );

    $check(
        !str_contains(
            OfficeNavigation::main('bedrijf'),
            '/office-test/'.$route
        ),
        'unauthorized legacy menu hidden: '.$route
    );
}

unset($_COOKIE[$navCookie]);

$check(
    !OfficeNavigation::permissionLinkVisible('/office-test/inkoop'),
    'anonymous procurement navigation denied'
);

putenv('OFFICE_BASE_PATH=/office');
$check(!OfficeNavigation::governanceVisible(),'test rollout does not leak to production');
echo "PASS native navigation: deployment gates and project context\n";
