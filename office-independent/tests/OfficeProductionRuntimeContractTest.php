<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Intake/OfficeProductionRuntime.php';
require_once __DIR__.'/../src/Intake/OfficeMount.php';

use Brebo\Office\Intake\OfficeProductionRuntime as Runtime;
use Brebo\Office\Intake\OfficeMount;

function verify(bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: '.$label);
    }
    echo "PASS: $label\n";
}

// No network, MariaDB or actual production directory is used in this test.
// The production router stays disabled. Only this process's environment changes.
$sha = str_repeat('a', 40);
$otherSha = str_repeat('b', 40);
$tmp = sys_get_temp_dir().'/office-runtime-fixture-'.bin2hex(random_bytes(12));
if (!mkdir($tmp, 0700)) {
    throw new RuntimeException('fixture_directory_failed');
}
$release = $tmp.'/'.$sha;
$wrongRelease = $tmp.'/'.$otherSha;
mkdir($release, 0700);
mkdir($wrongRelease, 0700);
$marker = $release.'/.office-source-sha';
$wrongMarker = $wrongRelease.'/.office-source-sha';

try {
    putenv('OFFICE_PRODUCTION_RUNTIME_ENABLED=disabled');
    putenv('OFFICE_PRODUCTION_RELEASE_SHA='.$sha);
    file_put_contents($marker, $sha."\n");
    verify(Runtime::releaseIdentityVerified($release), 'Exact release directory and marker');
    file_put_contents($marker, $otherSha."\n");
    verify(!Runtime::releaseIdentityVerified($release), 'Wrong source marker rejected');
    file_put_contents($wrongMarker, $sha."\n");
    verify(!Runtime::releaseIdentityVerified($wrongRelease), 'Wrong directory despite matching marker rejected');
    unlink($marker);
    symlink($wrongMarker, $marker);
    verify(!Runtime::releaseIdentityVerified($release), 'Symlink marker rejected');
    unlink($marker);
    file_put_contents($marker, $sha."\n");
    putenv('OFFICE_PRODUCTION_RELEASE_SHA');
    verify(!Runtime::releaseIdentityVerified($release), 'Missing release SHA rejected');
    putenv('OFFICE_PRODUCTION_RELEASE_SHA='.$sha);

    // Check DSN policy only, never connect to the production database.
    putenv('OFFICE_INTAKE_PDO_DSN=mysql:host=localhost;dbname=brebo_office_prod;charset=utf8mb4');
    putenv('OFFICE_INTAKE_DB_USER=brebo_office_prod');
    putenv('OFFICE_INTAKE_DB_PASSWORD=fixture_only');
    verify(Runtime::databaseIsolated(), 'Exact local production DB configuration');
    putenv('OFFICE_INTAKE_PDO_DSN=mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_office_prod;charset=utf8mb4');
    verify(Runtime::databaseIsolated(), 'Dedicated local socket configuration');
    foreach ([
        'mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4',
        'mysql:host=remote.invalid;dbname=brebo_office_prod;charset=utf8mb4',
        'mysql:host=localhost;dbname=brebo_office_prod;charset=utf8mb4;dbname=brebo_office_test',
    ] as $dsn) {
        putenv('OFFICE_INTAKE_PDO_DSN='.$dsn);
        verify(!Runtime::databaseIsolated(), 'Noncanonical DSN rejected');
    }
    putenv('OFFICE_INTAKE_PDO_DSN=mysql:host=localhost;dbname=brebo_office_prod;charset=utf8mb4');
    putenv('OFFICE_INTAKE_DB_USER=brebo_office_test');
    verify(!Runtime::databaseIsolated(), 'Sandbox DB account rejected');
    putenv('OFFICE_INTAKE_DB_USER=brebo_office_prod');
    putenv('OFFICE_INTAKE_DB_PASSWORD=');
    verify(!Runtime::databaseIsolated(), 'Missing DB credential rejected');
    putenv('OFFICE_DOCUMENT_STORAGE_ROOT=/srv/brebo/office-test/shared/documents');
    verify(!Runtime::storageIsolated(), 'Sandbox document root rejected');

    // Isolate fixture settings from any CI variables.
    foreach (getenv() as $name => $value) {
        if (str_starts_with($name, 'OFFICE_TEST_')) {
            putenv($name);
        }
    }
    verify(Runtime::sandboxSettingsAbsent(), 'Clean production environment');
    putenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED=enabled');
    verify(!Runtime::sandboxSettingsAbsent(), 'Inherited sandbox write flag rejected');
    putenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED=disabled');
    verify(Runtime::sandboxSettingsAbsent(), 'Explicitly disabled sandbox flag allowed');
    putenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED');
    putenv('OFFICE_TEST_INZET_CSRF_SECRET=fixture_only');
    verify(!Runtime::sandboxSettingsAbsent(), 'Inherited sandbox secret rejected');
    putenv('OFFICE_TEST_INZET_CSRF_SECRET');

    putenv('OFFICE_BASE_PATH=/office');
    verify(OfficeMount::cookieName('session') === 'office_session', 'Production session cookie');
    putenv('OFFICE_BASE_PATH=/office-test');
    verify(OfficeMount::cookieName('session') === 'office_test_session'
        && OfficeMount::cookiePath('session') === '/office-test', 'Sandbox session namespace stays separate');
    putenv('OFFICE_BASE_PATH=/office');
    putenv('OFFICE_PUBLIC_HOST=office.brebobv.nl');
    verify(!Runtime::allows($release, ['HTTP_HOST'=>'office.brebobv.nl', 'HTTPS'=>'on']),
        'Fixture path and disabled runtime cannot start production');
    putenv('OFFICE_NATIVE_PROJECTS_ENABLED=enabled');
    putenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED=enabled');
    verify(!Runtime::projectsEnabled(), 'Project flags do not override runtime disabled');

    $routes = Runtime::routes();
    verify(($routes['/office/projecten'] ?? '') === 'office-projects.php'
        && ($routes['/office/projecten/detail'] ?? '') === 'office-project.php', 'Reuse native project controllers');
    foreach ($routes as $path => $handler) {
        verify(Runtime::allowedMethods($path) !== [], 'Every handler has explicit method policy');
        verify(is_file(__DIR__.'/../public/'.$handler), 'Allowlisted native handler exists');
    }
    foreach (['/office/projecten', '/office/projecten/detail', '/office/home', '/'] as $path) {
        verify(Runtime::allowedMethods($path) === ['GET'], 'Initial project pilot is GET only');
    }
    verify(Runtime::allowedMethods('/office/inloggen') === ['GET','POST'], 'Existing login POST retained');
    verify(Runtime::allowedMethods('/office/uitloggen') === ['POST'], 'Logout POST only');
    foreach (['/office-test/projecten', '/office/crm/deals', '/office/projecten/nieuw',
        '/api/onsite/v1/bootstrap', '/office/assets/../production-index.php'] as $path) {
        verify(!isset($routes[$path]) && Runtime::allowedMethods($path) === [], 'Unaccepted route rejected');
    }

    // Fixture-only route/dispatch contracts. Never enable the real runtime.
    $projectHandler=realpath(__DIR__.'/../public/office-project.php');
    verify(is_string($projectHandler), 'Native project handler fixture exists');
    $getProject=['REQUEST_URI'=>'/office/projecten/detail','REQUEST_METHOD'=>'GET'];
    $postProject=['REQUEST_URI'=>'/office/projecten/detail','REQUEST_METHOD'=>'POST'];
    verify(Runtime::productionHandlerContext($projectHandler, ['HTTP_HOST'=>Runtime::HOST]),
        'Production host requires checked dispatch');
    verify(Runtime::productionHandlerContext(Runtime::ROOT.'/releases/'.$sha.'/public/office-project.php', []),
        'Production release requires checked dispatch independent of Host');
    verify(!Runtime::dispatchMatches($projectHandler,$getProject,null),
        'Direct native handler without checked dispatch denied');
    verify(Runtime::dispatchMatches($projectHandler,$getProject,$projectHandler),
        'Checked native GET dispatch matches exact handler');
    verify(!Runtime::dispatchMatches($projectHandler,$postProject,$projectHandler),
        'Read-only project dispatch cannot authorize write method');
    verify(!Runtime::dispatchMatches($projectHandler,$getProject,__DIR__.'/../public/office-projects.php'),
        'Dispatch authorization cannot cross handlers');
    foreach (array_unique(array_values($routes)) as $handler) {
        $source=file_get_contents(__DIR__.'/../public/'.$handler);
        verify(is_string($source) && str_contains($source,'OfficeProductionRuntime::requireDispatchedHandler(__FILE__, $_SERVER);'),
            'Native production handler enforces request-local dispatch guard');
    }

    $router = file_get_contents(__DIR__.'/../public/production-index.php');
    verify(is_string($router) && strpos($router, 'OfficeProductionRuntime::allowedMethods($path)') !== false
        && strpos($router, '$methods = OfficeProductionRuntime::allowedMethods($path);') < strpos($router, 'require $handler;'),
        'Router checks method policy before dispatch');
    verify(strpos($router, 'OfficeProductionRuntime::databaseConnectionVerified()') < strpos($router, "define('OFFICE_PRODUCTION_DISPATCH_HANDLER', \$handler)")
        && strpos($router, "define('OFFICE_PRODUCTION_DISPATCH_HANDLER', \$handler)") < strpos($router, 'require $handler;'),
        'Router marks checked dispatch only after database gate');
    $authenticator = file_get_contents(__DIR__.'/../src/Intake/WebsiteOfficeOperatorAuthenticator.php');
    verify(is_string($authenticator)
        && str_contains($authenticator, 'DUMMY_PASSWORD_HASH')
        && str_contains($authenticator, '$hasStoredPasswordHash')
        && str_contains($authenticator, '$verified=password_verify($password,$stored);')
        && strpos($authenticator, '$verified=password_verify') < strpos($authenticator, 'if(!is_array($account)||!$hasStoredPasswordHash||!$verified)'),
        'Unknown, missing-hash and known login attempts verify once; missing hashes are never accepted');
    verify(str_contains($authenticator, 'inTransaction()')
        && str_contains($authenticator, "' FOR UPDATE'")
        && strpos($authenticator, 'inTransaction()') < strpos($authenticator, '$q=$this->db->prepare'),
        'Login requires transaction ownership and locks the MariaDB account before verification');

    $recovery = file_get_contents(__DIR__.'/../public/office-password-reset.php');
    verify(is_string($recovery)
        && str_contains($recovery,'OFFICE_PRODUCTION_RECOVERY_QUEUE_VERIFIED')
        && str_contains($recovery,'->enqueue($email)')
        && !str_contains($recovery,'->findVerified')
        && !str_contains($recovery,'->issue(')
        && !str_contains($recovery,'->send(')
        && !str_contains($recovery,'sendmail'),
        'Public recovery initiation is queue-only and separately gated');
    verify(str_contains($recovery, 'href="/office/assets/office-theme.css"')
        && str_contains($recovery, 'href="/office/assets/office-navigation.css"')
        && str_contains($recovery, 'href="/office/assets/office-forms.css"')
        && str_contains($recovery, '<body class="office-login-page"><main class="office-login-card">'),
        'Both recovery views use the shared responsive login layout and central stylesheets');
} finally {
    if (is_file($marker) || is_link($marker)) unlink($marker);
    if (is_file($wrongMarker)) unlink($wrongMarker);
    rmdir($release);
    rmdir($wrongRelease);
    rmdir($tmp);
}

echo "PRODUCTION_RUNTIME_CONTRACT_PASS\n";
