<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\WebsiteOfficeLoginCsrf;
use Brebo\Office\Intake\WebsiteOfficeLoginThrottle;
use Brebo\Office\Inzet\OfficePersonnelAccountActivation;
use Brebo\Office\Inzet\OfficePersonnelActivationForm;

$root = dirname(__DIR__);

require_once $root.'/src/Intake/OfficeMount.php';
require_once $root.'/src/Intake/WebsiteOfficeLoginCsrf.php';
require_once $root.'/src/Intake/WebsiteOfficeLoginThrottle.php';
require_once $root.'/src/Inzet/OfficePersonnelAccountActivation.php';
require_once $root.'/src/Inzet/OfficePersonnelActivationForm.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

if (
    !OfficeMount::isTest()
    || getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_TEST_PERSONNEL_ACCOUNT_ACTIVATION_ENABLED')
        !== 'enabled'
) {
    http_response_code(404);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if (!in_array($method,['GET','POST'],true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}

$path = parse_url(
    $_SERVER['REQUEST_URI'] ?? '',
    PHP_URL_PATH
);

if ($path !== '/office-test/account-activeren') {
    http_response_code(404);
    exit;
}

$cookieName = OfficeMount::cookieName('login_csrf');

$message = '';

$rawToken = $method === 'POST'
    ? ($_POST['token'] ?? '')
    : ($_GET['token'] ?? '');

$token = is_string($rawToken) ? $rawToken : '';

if ($method === 'POST') {

    if (
        ($_SERVER['HTTP_ORIGIN'] ?? '')
            !== 'https://office-test.brebobv.nl'
        || !WebsiteOfficeLoginCsrf::verify(
            $_POST['csrf_token'] ?? null,
            $_COOKIE[$cookieName] ?? null
        )
    ) {
        http_response_code(403);
        exit('Ongeldige formulierbevestiging.');
    }

    try {
        $db = new PDO(
            (string)getenv('OFFICE_INTAKE_PDO_DSN'),
            (string)getenv('OFFICE_INTAKE_DB_USER'),
            (string)getenv('OFFICE_INTAKE_DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES=>false
            ]
        );

        if (
            $db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
        ) {
            throw new RuntimeException('Invalid environment');
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        if (!filter_var($ip,FILTER_VALIDATE_IP)) {
            throw new RuntimeException('Invalid request');
        }

        $throttle = new WebsiteOfficeLoginThrottle($db);

        if (!$throttle->reserveAttempt(
            'personnel-activation-ip:'.$ip,
            time()
        )) {
            http_response_code(429);
            exit('Te veel verzoeken. Probeer het later opnieuw.');
        }

        $password = $_POST['password'] ?? '';
        $confirmation = $_POST['confirmation'] ?? '';

        if (!is_string($password) || !is_string($confirmation)) {
            throw new DomainException('Ongeldige invoer.');
        }

        (new OfficePersonnelAccountActivation($db))
            ->activate($token,$password,$confirmation);

        setcookie(
            $cookieName,
            '',
            WebsiteOfficeLoginCsrf::cookieOptions(time()-3600)
        );

        header(
            'Location: /office-test/inloggen',
            true,
            303
        );

        exit;

    } catch (DomainException $error) {

        http_response_code(400);

        $message = 'Activering niet gelukt. Controleer uw '
            .'uitnodiging en wachtwoord.';

    } catch (Throwable $error) {

        http_response_code(503);

        error_log('Personnel account activation unavailable');

        $message = 'Activering tijdelijk niet beschikbaar.';
    }
}

$csrf = WebsiteOfficeLoginCsrf::issue();

setcookie(
    $cookieName,
    $csrf,
    WebsiteOfficeLoginCsrf::cookieOptions(time()+900)
);

echo OfficePersonnelActivationForm::render(
    $token,
    $csrf,
    $message
);
