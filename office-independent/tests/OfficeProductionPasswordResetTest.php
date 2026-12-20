<?php
declare(strict_types=1);

namespace Brebo\Office\Intake {
    // Fixture-only namespaced shim: count real hash calls and test expiry
    // between the cheap precheck and transactional redemption.
    final class OfficeProductionPasswordResetHashProbe {
        public static int $calls = 0;
        public static ?\Closure $beforeHash = null;
    }
    function password_hash(string $password, string|int|null $algo, array $options = []): string {
        OfficeProductionPasswordResetHashProbe::$calls++;
        if (OfficeProductionPasswordResetHashProbe::$beforeHash !== null) {
            (OfficeProductionPasswordResetHashProbe::$beforeHash)();
        }
        return \password_hash($password, $algo, $options);
    }
}

namespace {
require_once __DIR__.'/../src/Intake/OfficeProductionPasswordReset.php';
require_once __DIR__.'/../src/Intake/OfficeProductionRecoveryAddress.php';

use Brebo\Office\Intake\OfficeProductionPasswordReset;
use Brebo\Office\Intake\OfficeProductionPasswordResetHashProbe;
use Brebo\Office\Intake\OfficeProductionRecoveryAddress;

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: '.$label);
    }
    echo "PASS: $label\n";
}

// Only allow the dedicated disposable Docker database.
$db = new PDO(
    'mysql:host=127.0.0.1;port=13317;dbname=brebo_office_prod;charset=utf8mb4',
    'recovery_test',
    'recovery_fixture_only',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

check(
    $db->query('SELECT DATABASE()')->fetchColumn()
        === 'brebo_office_prod',
    'Isolated fixture database'
);

$old = password_hash('OldPassword123!', PASSWORD_DEFAULT);

$db->prepare(
    'INSERT INTO office_operator_accounts
    (id,display_name,username,password_hash,active,can_edit_crm)
    VALUES (1,?,?,?,?,1)'
)->execute(['Fixture Admin','fixture',$old,1]);

$db->exec(
    "INSERT INTO office_operator_recovery_addresses
    (operator_id,email,verified_at)
    VALUES (1,'fixture@example.invalid',UTC_TIMESTAMP())"
);

$db->exec(
    "INSERT INTO office_operator_sessions
    (token_hash,operator_id,expires_at)
    VALUES (REPEAT('a',64),1,
    DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR))"
);

$addresses = new OfficeProductionRecoveryAddress($db);
$service = new OfficeProductionPasswordReset($db);

check(
    $addresses->findVerified('fixture@example.invalid') !== null,
    'Verified recovery address'
);

check(
    $addresses->findVerified('unknown@example.invalid') === null,
    'Unknown recovery address rejected'
);

$token = $service->issue(1);

check(strlen($token) === 64, 'Secure token generated');

$stored = $db->query(
    'SELECT token_hash FROM office_production_password_resets'
)->fetchColumn();

check(
    hash_equals(hash('sha256',$token),$stored),
    'Only token hash stored'
);

check(
    !$service->redeem($token,'short'),
    'Weak password rejected'
);

check(
    !$service->redeem(hash('sha256','unknown synthetic recovery token'),'AnotherPassword123!'),
    'Unknown token rejected'
);
check(
    OfficeProductionPasswordResetHashProbe::$calls === 0,
    'Unknown or malformed recovery requests do not hash a password'
);

check(
    $service->redeem($token,'NewPassword456!'),
    'Password reset succeeds'
);
check(
    OfficeProductionPasswordResetHashProbe::$calls === 1,
    'Valid recovery request hashes exactly once'
);

$account = $db->query(
    'SELECT password_hash,can_edit_crm
    FROM office_operator_accounts WHERE id=1'
)->fetch(PDO::FETCH_ASSOC);

check(
    password_verify('NewPassword456!',$account['password_hash']),
    'New password valid'
);

check(
    !password_verify('OldPassword123!',$account['password_hash']),
    'Old password invalid'
);

check(
    (int)$account['can_edit_crm'] === 1,
    'CRM rights retained'
);

check(
    (int)$db->query(
        'SELECT COUNT(*) FROM office_operator_sessions'
    )->fetchColumn() === 0,
    'Existing sessions terminated'
);

check(
    !$service->redeem($token,'AnotherPassword123!'),
    'Token reuse rejected'
);

$expired = $service->issue(1);

$db->exec(
    'UPDATE office_production_password_resets
    SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)'
);

check(
    !$service->redeem($expired,'AnotherPassword123!'),
    'Expired token rejected'
);

$first = $service->issue(1);
$second = $service->issue(1);

check(
    !$service->redeem($first,'AnotherPassword123!'),
    'Superseded token rejected'
);

$db->exec(
    'UPDATE office_operator_accounts SET active=0 WHERE id=1'
);

check(
    !$service->redeem($second,'AnotherPassword123!'),
    'Inactive account rejected'
);

check(
    OfficeProductionPasswordResetHashProbe::$calls === 1,
    'Consumed, expired, superseded and inactive tokens do not hash passwords'
);

// A valid token that becomes invalid while hashing must still be rejected.
// Use the same isolated disposable fixture, never a production database.
$db->exec('UPDATE office_operator_accounts SET active=1 WHERE id=1');
$raceToken = $service->issue(1);
OfficeProductionPasswordResetHashProbe::$beforeHash = static function () use ($db): void {
    $db->exec('UPDATE office_production_password_resets SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)');
};
try {
    check(
        !$service->redeem($raceToken,'AnotherPassword123!'),
        'Token expiry between precheck and redemption prevents reset'
    );
} finally {
    OfficeProductionPasswordResetHashProbe::$beforeHash = null;
}
check(
    OfficeProductionPasswordResetHashProbe::$calls === 2,
    'Fresh token precheck succeeded but final transactional redemption rejected expiry'
);
check(
    password_verify('NewPassword456!', $db->query('SELECT password_hash FROM office_operator_accounts WHERE id=1')->fetchColumn()),
    'Rejected reset leaves existing password unchanged'
);

echo "PRODUCTION_PASSWORD_RESET_TEST_PASS\n";
}

