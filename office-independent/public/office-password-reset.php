<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Intake/OfficeProductionRuntime.php';
\Brebo\Office\Intake\OfficeProductionRuntime::requireDispatchedHandler(__FILE__, $_SERVER);


use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\OfficeProductionRuntime;
use Brebo\Office\Intake\OfficeProductionPasswordReset;
use Brebo\Office\Intake\OfficeProductionRecoveryQueue;
use Brebo\Office\Intake\WebsiteOfficeLoginCsrf;
use Brebo\Office\Intake\WebsiteOfficeLoginThrottle;

$root = dirname(__DIR__);
$src = $root . '/src/Intake/';

foreach ([
    'OfficeMount',
    'OfficeProductionRuntime',
    'OfficeProductionPasswordReset',
    'OfficeProductionRecoveryQueue',
    'WebsiteOfficeLoginCsrf',
    'WebsiteOfficeLoginThrottle'
] as $class) {
    require_once $src . $class . '.php';
}

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Content-Type: text/html; charset=utf-8');

if (
    !OfficeProductionRuntime::allows($root, $_SERVER)
    || !OfficeProductionRuntime::databaseConnectionVerified()
    || !OfficeProductionRuntime::storageIsolated()
    || getenv('OFFICE_PRODUCTION_PASSWORD_RESET_ENABLED') !== 'enabled'
) {
    http_response_code(503);
    exit('Wachtwoordherstel is niet beschikbaar.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}

$recover = $path === '/office/wachtwoord-herstellen';

if (!$recover && $path !== '/office/wachtwoord-vergeten') {
    http_response_code(404);
    exit;
}

// New requests remain unavailable until the independently verified queue
// worker and delivery adapter have actually been accepted for production.
if (!$recover && getenv('OFFICE_PRODUCTION_RECOVERY_QUEUE_VERIFIED') !== 'enabled') {
    http_response_code(503);
    exit('Wachtwoordherstel is niet beschikbaar.');
}

$h = static fn(string $s): string =>
    htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

$message = '';
$completed = false;

if ($method === 'POST') {
    if (
        ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://office.brebobv.nl'
        || !WebsiteOfficeLoginCsrf::verify(
            $_POST['csrf_token'] ?? null,
            $_COOKIE[OfficeMount::cookieName('login_csrf')] ?? null
        )
    ) {
        http_response_code(403);
        exit('Ongeldig verzoek.');
    }

    try {
        $db = new PDO(
            getenv('OFFICE_INTAKE_PDO_DSN'),
            getenv('OFFICE_INTAKE_DB_USER'),
            getenv('OFFICE_INTAKE_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $throttle = new WebsiteOfficeLoginThrottle($db);

        $identity = 'password-reset-ip:'
            . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        if (!$throttle->reserveAttempt($identity, time())) {
            http_response_code(429);
            exit('Probeer het later opnieuw.');
        }

        if ($recover) {
            $reset = new OfficeProductionPasswordReset($db);
            $token = $_POST['token'] ?? '';
            $password = $_POST['password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';

            if (
                is_string($token)
                && is_string($password)
                && is_string($confirm)
                && hash_equals($password, $confirm)
                && $reset->redeem($token, $password)
            ) {
                header('Location: /office/inloggen', true, 303);
                exit;
            }

            $message = 'Ongeldige of verlopen herstellink, of wachtwoorden voldoen niet aan de voorwaarden.';
        } else {
            $email = $_POST['email'] ?? '';

            if (is_string($email) && strlen($email) <= 254) {
                $emailIdentity = 'password-reset-email:'
                    . strtolower(trim($email));

                if ($throttle->reserveAttempt($emailIdentity, time())) {
                    // Uniform queue admission. Account resolution, token issue
                    // and delivery are exclusively worker-side.
                    (new OfficeProductionRecoveryQueue($db))->enqueue($email);
                }
            }

            $completed = true;
        }
    } catch (Throwable $e) {
        error_log('Office password recovery: ' . get_class($e));

        if ($recover) {
            $message = 'Wachtwoordherstel is tijdelijk niet beschikbaar.';
        } else {
            $completed = true;
        }
    }
}

$csrf = WebsiteOfficeLoginCsrf::issue();

setcookie(
    OfficeMount::cookieName('login_csrf'),
    $csrf,
    WebsiteOfficeLoginCsrf::cookieOptions(time() + 900)
);

echo '<!doctype html><html lang="nl"><head>';
echo '<meta charset="utf-8">';
echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
echo '<title>CompanyControl - Wachtwoordherstel</title>';
echo '<link rel="stylesheet" href="/office/assets/office-theme.css">';
echo '<link rel="stylesheet" href="/office/assets/office-navigation.css">';
echo '<link rel="stylesheet" href="/office/assets/office-forms.css">';
echo '</head><body class="office-login-page"><main class="office-login-card">';
echo '<h1>CompanyControl</h1>';

if ($message !== '') {
    echo '<p role="alert">' . $h($message) . '</p>';
}

if ($completed) {
    echo '<p>Als het adres geregistreerd is, ontvangt u een herstelmail.</p>';
} elseif ($recover) {
    $token = $_POST['token'] ?? $_GET['token'] ?? '';

    if (
        !is_string($token)
        || !preg_match('/^[a-f0-9]{64}$/D', $token)
    ) {
        echo '<p>Ongeldige herstellink.</p>';
    } else {
        echo '<h2>Nieuw wachtwoord instellen</h2>';
        echo '<form method="post" action="/office/wachtwoord-herstellen">';
        echo '<input type="hidden" name="csrf_token" value="' . $h($csrf) . '">';
        echo '<input type="hidden" name="token" value="' . $h($token) . '">';
        echo '<label>Nieuw wachtwoord <input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>';
        echo '<label>Wachtwoord herhalen <input type="password" name="confirm_password" autocomplete="new-password" minlength="12" maxlength="72" required></label>';
        echo '<button type="submit">Wachtwoord opslaan</button></form>';
    }
} else {
    echo '<h2>Wachtwoord vergeten?</h2>';
    echo '<form method="post" action="/office/wachtwoord-vergeten">';
    echo '<input type="hidden" name="csrf_token" value="' . $h($csrf) . '">';
    echo '<label>E-mailadres <input type="email" name="email" maxlength="254" autocomplete="email" required></label>';
    echo '<button type="submit">Herstellink versturen</button></form>';
}

echo '<p><a href="/office/inloggen">Terug naar inloggen</a></p>';
echo '</main></body></html>';
