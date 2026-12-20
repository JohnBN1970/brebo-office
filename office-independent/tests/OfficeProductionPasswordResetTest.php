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
require_once __DIR__.'/../src/Intake/OfficeProductionRecoveryQueue.php';
require_once __DIR__.'/../src/Intake/OfficeProductionRecoveryWorker.php';

use Brebo\Office\Intake\OfficeProductionPasswordReset;
use Brebo\Office\Intake\OfficeProductionPasswordResetHashProbe;
use Brebo\Office\Intake\OfficeProductionRecoveryAddress;
use Brebo\Office\Intake\OfficeProductionRecoveryQueue;
use Brebo\Office\Intake\OfficeProductionRecoveryWorker;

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

// Uniform admission and worker-only disclosure, using fictitious accounts
// and an in-memory delivery spy. No real mailer or production host is used.
$queue = new OfficeProductionRecoveryQueue($db);
$tokensBefore = $db->query('SELECT token_hash FROM office_production_password_resets')->fetchColumn();
check($queue->enqueue(' Fixture@example.invalid '), 'Known request queued');
check($queue->enqueue('unknown@example.invalid'), 'Unknown request queued identically');
check($queue->enqueue('fixture@example.invalid'), 'Duplicate request accepted without another job');
check(!$queue->enqueue('invalid'), 'Malformed request not queued');
$storedHashes = $db->query('SELECT address_hash FROM office_production_recovery_requests ORDER BY address_hash')->fetchAll(PDO::FETCH_COLUMN);
$expectedHashes = [hash('sha256','fixture@example.invalid'),hash('sha256','unknown@example.invalid')];
sort($expectedHashes);
check($storedHashes===$expectedHashes, 'Exactly two normalized digests, no raw email or duplicate job');
check($db->query('SELECT token_hash FROM office_production_password_resets')->fetchColumn()===$tokensBefore,
    'HTTP queue admission never creates or replaces a token');
$sent = [];
$worker = new OfficeProductionRecoveryWorker($queue,$addresses,$service,
    static function(string $recipient,string $token) use (&$sent): void {
        $sent[] = [$recipient,$token];
    }
);
$outcomes = [$worker->processOne(),$worker->processOne()];
sort($outcomes);
check($outcomes===['DELIVERED','DISCARDED'], 'Worker alone resolves verified and unknown requests');
check(count($sent)===1 && $sent[0][0]==='fixture@example.invalid'
    && preg_match('/^[a-f0-9]{64}$/D',$sent[0][1])===1,
    'Only verified fixture recipient delivered to fake adapter');
check($worker->processOne()==='EMPTY', 'No replay after worker claim');
check($queue->enqueue('fixture@example.invalid'), 'New request after claim');
$db->exec('UPDATE office_production_recovery_requests SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)');
check($worker->processOne()==='EMPTY' && count($sent)===1, 'Expired request never delivers');
check($queue->enqueue('fixture@example.invalid'), 'New request after expiry cleanup');
$db->exec('UPDATE office_operator_recovery_addresses SET verified_at=NULL WHERE operator_id=1');
check($worker->processOne()==='DISCARDED' && count($sent)===1, 'Revoked verification discarded in worker');
$db->exec('UPDATE office_operator_recovery_addresses SET verified_at=UTC_TIMESTAMP() WHERE operator_id=1');

// An expired duplicate must be replaced even when no worker has run cleanup.
check($queue->enqueue('fixture@example.invalid'), 'Queue request before worker delay');
$db->exec('UPDATE office_production_recovery_requests SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)');
check($queue->enqueue('fixture@example.invalid'), 'Fresh retry replaces expired duplicate before worker cleanup');
check((int)$db->query('SELECT COUNT(*) FROM office_production_recovery_requests WHERE expires_at>UTC_TIMESTAMP()')->fetchColumn()===1,
    'Refreshed request has fresh expiry');
check($worker->processOne()==='DELIVERED' && count($sent)===2,
    'Fresh retry really reaches fixture delivery');
check($queue->enqueue('fixture@example.invalid'), 'Live request queued');
$db->exec('UPDATE office_production_recovery_requests SET expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)');
$liveExpiry=$db->query('SELECT expires_at FROM office_production_recovery_requests')->fetchColumn();
check($queue->enqueue('fixture@example.invalid') &&
    $db->query('SELECT expires_at FROM office_production_recovery_requests')->fetchColumn()===$liveExpiry,
    'Live duplicate does not extend expiry');
check($worker->processOne()==='DELIVERED' && count($sent)===3, 'Live duplicate still delivered exactly once');

// Anonymous work cannot consume the 128 slots reserved for verified operators.
$insert = $db->prepare(
    'INSERT INTO office_production_recovery_requests
        (address_hash,verified_address,requested_at,expires_at)
     VALUES (?,0,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))'
);
for ($i=0;$i<384;$i++) $insert->execute([hash('sha256','synthetic-capacity-'.$i)]);
check(!$queue->enqueue('another-unknown@example.invalid'), 'Unverified recovery pool is bounded');
check($queue->enqueue('fixture@example.invalid'), 'Verified operator retains reserved recovery capacity');
check((int)$db->query('SELECT COUNT(*) FROM office_production_recovery_requests WHERE verified_address=1')->fetchColumn()===1,
    'Reserved admission remains generic but is classified atomically');
// Verified work keeps access to the reserved capacity and service order.
// Use only the synthetic pending rows in this disposable fixture.
$db->exec('UPDATE office_production_recovery_requests SET requested_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE verified_address=0');
check($queue->takeOne()===hash('sha256','fixture@example.invalid'),
    'Verified recovery work is prioritized ahead of older unverified requests');
$db->exec('DELETE FROM office_production_recovery_requests');
echo "PRODUCTION_RECOVERY_QUEUE_FIXTURE_PASS\n";

// Login admission is verified against the same disposable database, using
// two independent PDO sessions; no real user, HTTP endpoint or mailer.
require_once __DIR__.'/../src/Intake/WebsiteOfficeLoginThrottle.php';
$db->exec('CREATE TABLE office_login_attempts (
    identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    failures INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL
) ENGINE=InnoDB');
$other = new PDO(
    'mysql:host=127.0.0.1;port=13317;dbname=brebo_office_prod;charset=utf8mb4',
    'recovery_test', 'recovery_fixture_only',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$other->exec('SET SESSION innodb_lock_wait_timeout=1');
$firstThrottle = new \Brebo\Office\Intake\WebsiteOfficeLoginThrottle($db);
$secondThrottle = new \Brebo\Office\Intake\WebsiteOfficeLoginThrottle($other);
$fixtureAccount = 'account:fixture-login-lock';
$fixtureIp = 'ip:fixture-login-lock';
$now = time();
$withoutTransaction = false;
try {
    $firstThrottle->lockAndCheck($fixtureAccount,$fixtureIp,$now);
} catch (\LogicException) {
    $withoutTransaction = true;
}
check($withoutTransaction,'Login admission requires transaction ownership');
$db->beginTransaction();
check($firstThrottle->lockAndCheck($fixtureAccount,$fixtureIp,$now),
    'Fixture account and client admission reserved');
$other->beginTransaction();
$locked = false;
try {
    $secondThrottle->lockAndCheck($fixtureAccount,$fixtureIp,$now);
} catch (PDOException $error) {
    $locked = (int)($error->errorInfo[1] ?? 0) === 1205;
} finally {
    if ($other->inTransaction()) $other->rollBack();
}
check($locked,'Independent database session cannot acquire reserved login admission');
$firstThrottle->failed($fixtureAccount,$now);
$firstThrottle->failed($fixtureIp,$now);
$db->commit();

$other->beginTransaction();
check($secondThrottle->lockAndCheck($fixtureAccount,$fixtureIp,$now),
    'Admission becomes available after completed outcome');
$secondThrottle->reset($fixtureAccount);
$other->commit();
check($db->query('SELECT SUM(failures) FROM office_login_attempts')->fetchColumn() == 1,
    'Successful login resets only account budget, preserving client failures');

$expired = gmdate('Y-m-d H:i:s',$now-901);
$set = $db->prepare('UPDATE office_login_attempts SET failures=5,window_started_at=?');
$set->execute([gmdate('Y-m-d H:i:s',$now)]);
$db->beginTransaction();
check(!$firstThrottle->lockAndCheck($fixtureAccount,$fixtureIp,$now),
    'Exhausted login budget denied under lock');
$db->rollBack();
$set->execute([$expired]);
$db->beginTransaction();
check($firstThrottle->lockAndCheck($fixtureAccount,$fixtureIp,$now),
    'Expired budget permits next legitimate attempt');
$db->rollBack();
echo "LOGIN_ADMISSION_LOCK_FIXTURE_PASS\n";

// Recovery consumes its budget in a short committed transaction before queue
// admission or token redemption. Only disposable database rows are used.
$recoveryIdentity = 'password-reset-ip:fixture-reservation';
$recoveryHash = hash('sha256',$recoveryIdentity);
$seed = $db->prepare('INSERT INTO office_login_attempts (identity_hash,failures,window_started_at) VALUES (?,4,?)');
$seed->execute([$recoveryHash,gmdate('Y-m-d H:i:s',$now)]);
$db->beginTransaction();
$held = $db->prepare('SELECT failures FROM office_login_attempts WHERE identity_hash=? FOR UPDATE');
$held->execute([$recoveryHash]);
check((int)$held->fetchColumn()===4,'Recovery fixture initially has one remaining reservation');
$held->closeCursor();
$blocked = false;
try {
    $secondThrottle->reserveAttempt($recoveryIdentity,$now);
} catch (PDOException $error) {
    $blocked = (int)($error->errorInfo[1] ?? 0) === 1205;
}
check($blocked && !$other->inTransaction(),'Recovery reservation respects independent database lock and rolls back');
$db->commit();
check($firstThrottle->reserveAttempt($recoveryIdentity,$now),'Last available recovery reservation committed');
check(!$secondThrottle->reserveAttempt($recoveryIdentity,$now),'Independent session denied after committed recovery limit');
$count = $db->prepare('SELECT failures FROM office_login_attempts WHERE identity_hash=?');
$count->execute([$recoveryHash]);
check((int)$count->fetchColumn()===5,'Denied recovery does not alter exhausted count');
$count->closeCursor();
$resetWindow = $db->prepare('UPDATE office_login_attempts SET window_started_at=? WHERE identity_hash=?');
$resetWindow->execute([gmdate('Y-m-d H:i:s',$now-901),$recoveryHash]);
check($secondThrottle->reserveAttempt($recoveryIdentity,$now),'Expired recovery window permits new reservation');
$count->execute([$recoveryHash]);
check((int)$count->fetchColumn()===1,'Expired recovery reservation starts a fresh count');
$count->closeCursor();
$emailBudget = 'password-reset-email:fixture@example.invalid';
check($firstThrottle->reserveAttempt($emailBudget,$now),'Separate fixture recovery address budget committed');
echo "RECOVERY_ADMISSION_RESERVATION_FIXTURE_PASS\n";

// The MariaDB account lock must remain held through the session issue transaction.
// Disposable account only; the independent connection verifies lock ownership.
require_once __DIR__.'/../src/Intake/WebsiteOfficeOperatorAuthenticator.php';
require_once __DIR__.'/../src/Intake/WebsiteOfficeCrmSessionIssuer.php';
require_once __DIR__.'/../src/Intake/WebsiteOfficeLoginController.php';
$login = new \Brebo\Office\Intake\WebsiteOfficeLoginController(
    new \Brebo\Office\Intake\WebsiteOfficeOperatorAuthenticator($db),
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionIssuer($db)
);
$resetToken = $service->issue(1);
$db->beginTransaction();
$issued = $login->login('fixture','NewPassword456!',$now);
check(is_string($issued),'Fixture login issues session within account transaction');
$other->beginTransaction();
$accountLocked = false;
try {
    $other->query('SELECT id FROM office_operator_accounts WHERE id=1 FOR UPDATE')->fetchColumn();
} catch (PDOException $error) {
    $accountLocked = (int)($error->errorInfo[1] ?? 0) === 1205;
} finally {
    if ($other->inTransaction()) $other->rollBack();
}
check($accountLocked,'Login retains exclusive account lock until session issuance commits');
$db->commit();
check($service->redeem($resetToken,'FixtureRotated789!'),'Fixture credential rotation succeeds');
check((int)$db->query('SELECT COUNT(*) FROM office_operator_sessions WHERE operator_id=1')->fetchColumn()===0,
    'Credential rotation removes previously committed sessions');
$db->beginTransaction();
check($login->login('fixture','NewPassword456!',$now)===null,'Previous fixture password rejected after rotation');
check(is_string($login->login('fixture','FixtureRotated789!',$now)),'Rotated fixture password accepted');
$db->commit();
echo "LOGIN_ACCOUNT_SERIALIZATION_FIXTURE_PASS\n";

echo "PRODUCTION_PASSWORD_RESET_TEST_PASS\n";
}

