<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Intake/OfficeProductionPasswordReset.php';
require_once __DIR__.'/../src/Intake/OfficeProductionRecoveryAddress.php';

use Brebo\Office\Intake\OfficeProductionPasswordReset;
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
    $service->redeem($token,'NewPassword456!'),
    'Password reset succeeds'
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

echo "PRODUCTION_PASSWORD_RESET_TEST_PASS\n";
