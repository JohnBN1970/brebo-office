<?php
declare(strict_types=1);

/**
 * Office-test-only machine-to-machine intake entrypoint.
 * Must be routed ONLY by the isolated Office-test router after its host/TLS guard.
 * Disabled until isolated source secrets and explicit feature flag are provisioned.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$fail = static function (int $status, string $code): never {
    http_response_code($status);
    echo json_encode(['error' => $code], JSON_THROW_ON_ERROR);
    exit;
};

if (getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_INTAKE_RECEIVER_ENABLED') !== 'enabled'
    || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    $fail(404, 'not_found');
}
$expectedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($expectedHost) || !hash_equals($expectedHost, (string)($_SERVER['HTTP_HOST'] ?? ''))) {
    $fail(404, 'not_found');
}
$source = $_SERVER['HTTP_X_OFFICE_INTAKE_SOURCE'] ?? '';
$timestamp = $_SERVER['HTTP_X_OFFICE_INTAKE_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_X_OFFICE_INTAKE_SIGNATURE'] ?? '';
$nonce = $_SERVER['HTTP_X_OFFICE_INTAKE_NONCE'] ?? '';
if (!is_string($source) || !in_array($source, ['website', 'email', 'kozijnklaar', 'kozijnklaar-photo'], true)
    || !is_string($timestamp) || !is_string($signature) || !is_string($nonce)) {
    $fail(401, 'unauthorized');
}
$kozijnKlaarEnabled = getenv('OFFICE_KOZIJNKLAAR_INTAKE_ENABLED') === 'enabled';
if ($source === 'kozijnklaar' && !$kozijnKlaarEnabled) {
    $fail(404, 'not_found');
}
$photoEnabled = $kozijnKlaarEnabled
    && getenv('OFFICE_KOZIJNKLAAR_PHOTO_RECEIVER_ENABLED') === 'enabled'
    && getenv('OFFICE_VPS_TEST_ROUTER_ENABLED') === 'enabled';
if ($source === 'kozijnklaar-photo' && !$photoEnabled) {
    $fail(404, 'not_found');
}
$maxBytes = $source === 'kozijnklaar' ? 49152 : 8192;
if ($source === 'kozijnklaar-photo') {
    $maxBytes = 14000000;
}
$raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
if (!is_string($raw) || $raw === '' || strlen($raw) > $maxBytes
    || (isset($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > $maxBytes)) {
    $fail(413, 'invalid_payload_size');
}
$secretVariables = [
    'website' => 'OFFICE_INTAKE_SECRET_WEBSITE',
    'email' => 'OFFICE_INTAKE_SECRET_EMAIL',
];
if ($kozijnKlaarEnabled) {
    $secretVariables['kozijnklaar'] = 'OFFICE_INTAKE_SECRET_KOZIJNKLAAR';
}
if ($photoEnabled) {
    $secretVariables['kozijnklaar-photo'] = 'OFFICE_INTAKE_SECRET_KOZIJNKLAAR_PHOTO';
}
$secrets = [];
foreach ($secretVariables as $name => $variable) {
    $secret = getenv($variable);
    if (is_string($secret) && strlen($secret) >= 32) {
        $secrets[$name] = $secret;
    }
}
if (!isset($secrets[$source])) {
    $fail(503, 'receiver_not_configured');
}
$dsn = getenv('OFFICE_INTAKE_PDO_DSN');
$user = getenv('OFFICE_INTAKE_DB_USER');
$password = getenv('OFFICE_INTAKE_DB_PASSWORD');
require_once dirname(__DIR__).'/src/Intake/OfficeIntakeReceiverEnvironment.php';
// Preserve the shared-host u213420663_office_test boundary and allow only the
// separately guarded native VPS test database, never an arbitrary DSN.
$databaseName = \Brebo\Office\Intake\OfficeIntakeReceiverEnvironment::databaseName(
    is_string($dsn) ? $dsn : '', is_string($user) ? $user : '', $expectedHost,
    getenv('OFFICE_VPS_TEST_ROUTER_ENABLED') === 'enabled'
);
if ($databaseName === null
    || !is_string($password) || $password === '') {
    $fail(503, 'receiver_not_configured');
}
$src = dirname(__DIR__) . '/src';
foreach ([
    '/Intake/OfficeDisciplineCatalog.php',
    '/Intake/OfficeProcessBlueprint.php',
    '/Intake/OfficeIntakeProcessPlan.php',
    '/Intake/OfficeCanonicalIntakeRepository.php',
    '/Intake/OfficeCanonicalIntakeAdapter.php',
    '/Buildings/OfficeIntakeBuildingResolver.php',
    '/Intake/OfficeCanonicalIntakeBuildingHandoff.php',
    '/Intake/OfficeIntakeSourceAuthenticator.php',
    '/Intake/OfficeIntakeReplayGuard.php',
    '/Intake/OfficeIntakeSecureReceiver.php',
] as $file) {
    require_once $src . $file;
}
try {
    $db = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== $databaseName) {
        $fail(503, 'receiver_not_configured');
    }
    if ($source === 'kozijnklaar-photo') {
        if ($databaseName !== 'brebo_office_test'
            || !isset($secrets['kozijnklaar'])
            || in_array($secrets[$source], array_diff_key($secrets, [$source => true]), true)) {
            $fail(503, 'receiver_not_configured');
        }
        foreach ([
            '/Documents/OfficePrivateFileStorage.php',
            '/Documents/OfficeDocumentRegistry.php',
            '/Intake/OfficeKozijnKlaarPhotoRegistry.php',
            '/Intake/OfficeKozijnKlaarPhotoReceiver.php',
        ] as $file) {
            require_once $src . $file;
        }
        $photoReceiver = new \Brebo\Office\Intake\OfficeKozijnKlaarPhotoReceiver(
            new \Brebo\Office\Intake\OfficeIntakeSourceAuthenticator($secrets),
            new \Brebo\Office\Intake\OfficeIntakeReplayGuard($db),
            new \Brebo\Office\Intake\OfficeKozijnKlaarPhotoRegistry(
                $db,
                new \Brebo\Office\Documents\OfficePrivateFileStorage((string) getenv('OFFICE_DOCUMENT_STORAGE_ROOT')),
                new \Brebo\Office\Documents\OfficeDocumentRegistry($db)
            )
        );
        $result = $photoReceiver->receive($raw, $timestamp, $signature, $nonce, time());
        http_response_code(202);
        echo json_encode($result, JSON_THROW_ON_ERROR);
        exit;
    }
    $receiver = new \Brebo\Office\Intake\OfficeIntakeSecureReceiver(
        new \Brebo\Office\Intake\OfficeIntakeSourceAuthenticator($secrets),
        new \Brebo\Office\Intake\OfficeIntakeReplayGuard($db),
        new \Brebo\Office\Intake\OfficeCanonicalIntakeBuildingHandoff(
            new \Brebo\Office\Buildings\OfficeIntakeBuildingResolver($db),
            new \Brebo\Office\Intake\OfficeCanonicalIntakeRepository($db)
        )
    );
    $result = $receiver->receive($source, $raw, $timestamp, $signature, $nonce, time());
    http_response_code(202);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (\DomainException $error) {
    // Avoid disclosing whether a source, signature or nonce was valid.
    $fail(401, 'unauthorized');
} catch (\InvalidArgumentException $error) {
    $fail(422, 'invalid_intake');
} catch (\Throwable $error) {
    error_log('office_intake_receive_failed: ' . get_class($error));
    $fail(503, 'intake_unavailable');
}
