<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\OfficeProductionRuntime;
use Brebo\Office\Intake\OfficeProductionPasswordReset;
use Brebo\Office\Intake\OfficeProductionRecoveryAddress;
use Brebo\Office\Intake\OfficeProductionRecoveryMail;
use Brebo\Office\Intake\WebsiteOfficeLoginCsrf;
use Brebo\Office\Intake\WebsiteOfficeLoginThrottle;
use Brebo\Office\Mail\OfficeMailPostfixTransportAdapter;
use Brebo\MailGateway\Infrastructure\NativeStdinCommandRunner;
use Brebo\MailGateway\Infrastructure\PostfixSendmailTransport;

$root = dirname(__DIR__);
$src = $root . '/src/Intake/';

foreach ([
    'OfficeMount',
    'OfficeProductionRuntime',
    'OfficeProductionPasswordReset',
    'OfficeProductionRecoveryAddress',
    'OfficeProductionRecoveryMail',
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

        if (!$throttle->allowed($identity, time())) {
            http_response_code(429);
            exit('Probeer het later opnieuw.');
        }

        $throttle->failed($identity, time());

        $reset = new OfficeProductionPasswordReset($db);

        if ($recover) {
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

                if ($throttle->allowed($emailIdentity, time())) {
                    $throttle->failed($emailIdentity, time());

                    $account = (
                        new OfficeProductionRecoveryAddress($db)
                    )->findVerified($email);

                    if ($account !== null) {
                        $gateway = $root . '/packages/brebo-mail-gateway/src/';

                        foreach ([
                            $root . '/src/Mail/OfficeMailOutgoingPolicy.php',
                            $root . '/src/Mail/OfficeMailPostfixTransportAdapter.php',
                            $gateway . 'Contract/SmtpTransportInterface.php',
                            $gateway . 'Contract/StdinCommandRunnerInterface.php',
                            $gateway . 'Infrastructure/NativeStdinCommandRunner.php',
                            $gateway . 'Infrastructure/PostfixSendmailTransport.php'
                        ] as $dependency) {
                            require_once $dependency;
                        }

                        $command = '/usr/sbin/sendmail';

                        if (!is_executable($command)) {
                            throw new RuntimeException('Mail unavailable');
                        }

                        $transport = new PostfixSendmailTransport(
                            new NativeStdinCommandRunner([$command]),
                            true,
                            $command
                        );

                        $mail = new OfficeProductionRecoveryMail(
                            new OfficeMailPostfixTransportAdapter($transport)
                        );

                        $token = $reset->issue(
                            (int)$account['operator_id']
                        );

                        $mail->send($account['email'], $token);
                    }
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
echo '<link rel="stylesheet" href="/office/assets/office-navigation.css">';
echo '<link rel="stylesheet" href="/office/assets/office-forms.css">';
echo '</head><body><main class="office-login-card">';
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
