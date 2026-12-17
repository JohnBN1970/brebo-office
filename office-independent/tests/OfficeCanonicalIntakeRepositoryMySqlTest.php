<?php
declare(strict_types=1);

/**
 * Isolated MySQL integration regression. Requires a dedicated disposable schema.
 * Never runs against an Office-test or production database.
 */
require_once dirname(__DIR__) . '/src/Intake/OfficeDisciplineCatalog.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeProcessBlueprint.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeIntakeProcessPlan.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeCanonicalIntakeSchema.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeCanonicalIntakeRepository.php';

require_once dirname(__DIR__) . '/src/Crm/OfficeIntakeLeadLinkSchema.php';
require_once dirname(__DIR__) . '/src/Crm/OfficeVerifiedIntakeLeadLink.php';
require_once dirname(__DIR__) . '/src/Crm/OfficeAuthorizedIntakeLeadLink.php';
require_once dirname(__DIR__) . '/src/Intake/WebsiteCrmOperatorContext.php';

use Brebo\Office\Crm\OfficeIntakeLeadLinkSchema;
use Brebo\Office\Crm\OfficeVerifiedIntakeLeadLink;
use Brebo\Office\Crm\OfficeAuthorizedIntakeLeadLink;
use Brebo\Office\Intake\WebsiteCrmOperatorContext;
use Brebo\Office\Intake\OfficeCanonicalIntakeRepository;
use Brebo\Office\Intake\OfficeCanonicalIntakeSchema;

$dsn = getenv('OFFICE_INTAKE_INTEGRATION_DSN');
$user = getenv('OFFICE_INTAKE_INTEGRATION_USER');
$password = getenv('OFFICE_INTAKE_INTEGRATION_PASSWORD');
if (!is_string($dsn) || !preg_match('/(?:^|;)dbname=(office_intake_ci)(?:;|$)/D', $dsn)
    || !is_string($user) || !is_string($password)) {
    fwrite(STDERR, "ABORT: dedicated office_intake_ci schema required\n");
    exit(2);
}
$db = new PDO($dsn, $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'office_intake_ci') {
    throw new RuntimeException('integration_scope_rejected');
}
$db->exec('CREATE TABLE office_buildings (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_crm_relations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
foreach (OfficeCanonicalIntakeSchema::statements() as $sql) {
    $db->exec($sql);
}
$db->exec('INSERT INTO office_buildings (id) VALUES (42)');
$db->exec('INSERT INTO office_crm_relations (id) VALUES (7)');
$repo = new OfficeCanonicalIntakeRepository($db);
$payload = ['request_id' => 'REQ-2026-001', 'building_id' => '42',
    'disciplines' => ['bouw', 'expertise']];
$id = $repo->register('website', $payload, 7);
if ($id < 1) {
    throw new RuntimeException('registration_failed');
}
$repeat = $repo->register('website', $payload, 7);
if ($repeat !== $id) {
    throw new RuntimeException('idempotency_failed');
}
$assertCount = static function (string $table, int $expected) use ($db): void {
    $actual = (int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    if ($actual !== $expected) {
        throw new RuntimeException('unexpected_' . $table . '_count_' . $actual);
    }
};
$assertCount('office_intake_requests', 1);
$assertCount('office_intake_request_disciplines', 2);
$assertCount('office_intake_events', 1);

foreach ([
    [$payload, null, 'intake_retry_conflict'],
    [['request_id' => 'REQ-2026-001', 'building_id' => '42',
      'disciplines' => ['advies']], 7, 'intake_retry_disciplines_conflict'],
    [['request_id' => 'REQ-2026-001', 'building_id' => '41',
      'disciplines' => ['bouw', 'expertise']], 7, 'intake_retry_conflict'],
] as [$conflictPayload, $relation, $expectedMessage]) {
    try {
        $repo->register('website', $conflictPayload, $relation);
        throw new RuntimeException('conflict_was_accepted');
    } catch (DomainException $expected) {
        if ($expected->getMessage() !== $expectedMessage) {
            throw $expected;
        }
    }
}
$assertCount('office_intake_requests', 1);
$assertCount('office_intake_request_disciplines', 2);
$assertCount('office_intake_events', 1);

try {
    $repo->register('website', ['request_id' => 'REQ-2026-002',
        'building_id' => '999', 'disciplines' => ['bouw']], 7);
    throw new RuntimeException('invalid_foreign_key_accepted');
} catch (PDOException $expected) {
    // Parent building does not exist: transaction must be rolled back.
}
$assertCount('office_intake_requests', 1);
$assertCount('office_intake_events', 1);

$unresolved = $repo->register('email', [
    'request_id' => 'MAIL-2026-001', 'disciplines' => ['advies'],
]);
$statement = $db->prepare('SELECT building_id, building_resolution FROM office_intake_requests WHERE id = ?');
$statement->execute([$unresolved]);
$unresolvedRow = $statement->fetch(PDO::FETCH_ASSOC);
if (!is_array($unresolvedRow) || $unresolvedRow['building_id'] !== null
    || $unresolvedRow['building_resolution'] !== 'required') {
    throw new RuntimeException('unresolved_building_not_preserved');
}
$assertCount('office_intake_requests', 2);
$assertCount('office_intake_request_disciplines', 3);
$assertCount('office_intake_events', 2);

// Attribution is stored only for trusted, explicitly attributed intake.
$campaign = ['campaign_id' => 12, 'campaign_source_code' => 'winter_2026', 'first_touch_channel' => 'email'];
$campaignPayload = ['request_id' => 'CAMPAIGN-2026-001', 'disciplines' => ['bouw']];
$campaignId = $repo->register('website', $campaignPayload, null, $campaign);
$retryId = $repo->register('website', $campaignPayload, null, $campaign);
if ($retryId !== $campaignId) {
    throw new RuntimeException('attribution_retry_created_duplicate');
}
$read = $db->prepare('SELECT campaign_id, campaign_source_code, first_touch_channel FROM office_intake_attribution WHERE request_id = ?');
$read->execute([$campaignId]);
$saved = $read->fetch(PDO::FETCH_ASSOC);
if (!is_array($saved) || (int) $saved['campaign_id'] !== 12
    || $saved['campaign_source_code'] !== 'winter_2026'
    || $saved['first_touch_channel'] !== 'email') {
    throw new RuntimeException('attribution_not_persisted');
}
$assertCount('office_intake_attribution', 1);
try {
    $repo->register('website', $campaignPayload, null, [
        'campaign_id' => 13, 'campaign_source_code' => 'winter_2026', 'first_touch_channel' => 'email',
    ]);
    throw new RuntimeException('attribution_conflict_accepted');
} catch (DomainException $expected) {
    if ($expected->getMessage() !== 'intake_retry_attribution_conflict') {
        throw $expected;
    }
}
$assertCount('office_intake_attribution', 1);
$assertCount('office_intake_events', 3);
$repo->register('website', ['request_id' => 'NO-CAMPAIGN-2026-001', 'disciplines' => ['advies']]);
$assertCount('office_intake_attribution', 1);


// Dedicated CI-only CRM fixture: no Office-test or production tables are touched.
$db->exec("CREATE TABLE office_crm_leads (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    relation_id BIGINT UNSIGNED NULL,
    status VARCHAR(24) NOT NULL
) ENGINE=InnoDB");
foreach (OfficeIntakeLeadLinkSchema::statements() as $sql) {
    $db->exec($sql);
}
$db->exec("INSERT INTO office_crm_leads (id, relation_id, status) VALUES
    (101, 7, 'active'), (102, 7, 'active'), (103, NULL, 'inactive')");
$linker = new OfficeVerifiedIntakeLeadLink($db);
if ($linker->link($id, 101, 'ci-reviewer', true) !== 101
    || $linker->link($id, 101, 'ci-reviewer', true) !== 101) {
    throw new RuntimeException('verified_link_retry_failed');
}
$assertCount('office_intake_lead_links', 1);
foreach ([
    [$id, 102, 'ci-reviewer', true, 'intake_already_linked_to_different_lead'],
    [$id, 103, 'ci-reviewer', true, 'active_lead_not_found'],
    [9999, 101, 'ci-reviewer', true, 'intake_not_found'],
] as [$intakeToLink, $leadToLink, $actor, $verified, $message]) {
    try {
        $linker->link($intakeToLink, $leadToLink, $actor, $verified);
        throw new RuntimeException('unsafe_intake_link_accepted');
    } catch (DomainException $expected) {
        if ($expected->getMessage() !== $message) {
            throw $expected;
        }
    }
}
try {
    $linker->link($id, 101, 'ci-reviewer', false);
    throw new RuntimeException('unverified_intake_link_accepted');
} catch (InvalidArgumentException $expected) {
}
$assertCount('office_intake_lead_links', 1);


/** Verify current CRM edit rights, inactive accounts, and authenticated actor attribution. */
$db->exec("CREATE TABLE office_operator_accounts (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    active TINYINT NOT NULL,
    can_edit_crm TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$db->exec("CREATE TABLE office_module_permissions (
    operator_id VARCHAR(128) NOT NULL, module VARCHAR(32) NOT NULL,
    permission VARCHAR(32) NOT NULL,
    PRIMARY KEY (operator_id,module,permission)
) ENGINE=InnoDB");
$db->exec("INSERT INTO office_operator_accounts (id,active,can_edit_crm) VALUES
    (201,1,1),(202,1,0),(203,0,1)");
$db->exec("INSERT INTO office_module_permissions (operator_id,module,permission) VALUES
    ('201','finance','read'),('202','finance','read'),('203','projects','create')");
$authorized = new OfficeAuthorizedIntakeLeadLink($db);
$operator = new WebsiteCrmOperatorContext('201','ci-session',true);
if ($authorized->link($operator,$campaignId,101,true) !== 101) {
    throw new RuntimeException('authorized_link_failed');
}

$checkActor=$db->prepare('SELECT verified_by FROM office_intake_lead_links WHERE intake_id=?');
$checkActor->execute([$campaignId]);
if ($checkActor->fetchColumn() !== '201') throw new RuntimeException('link_actor_not_from_session');
foreach ([
    [new WebsiteCrmOperatorContext('202','ci-session',true), 'intake_lead_link_permission_denied'],
    [new WebsiteCrmOperatorContext('203','ci-session',true), 'intake_lead_link_permission_denied'],
    [new WebsiteCrmOperatorContext('201','ci-session',false), 'CRM edit permission required.'],
] as [$candidate,$message]) {
    try {
        $authorized->link($candidate,$unresolved,101,true);
        throw new RuntimeException('unauthorized_link_accepted');
    } catch (DomainException $expected) {
        if ($expected->getMessage() !== $message) throw $expected;
    }
}
try {
    $authorized->link($operator,$unresolved,101,false);
    throw new RuntimeException('identity_not_verified_accepted');
} catch (DomainException $expected) {
    if ($expected->getMessage() !== 'intake_lead_link_authorization_required') throw $expected;
}
$assertCount('office_intake_lead_links',2);

// Brand details are part of the existing canonical transaction; no separate intake.
require_once __DIR__ . '/fixtures/OfficeKozijnKlaarIntakeFixture.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeKozijnKlaarIntakeSchema.php';
$kk = officeKozijnKlaarFixture();
$kkRequest = ['request_id'=>'KK-CI-1','disciplines'=>['levering_montage']];
$beforeRequests=(int)$db->query('SELECT COUNT(*) FROM office_intake_requests')->fetchColumn();
$beforeEvents=(int)$db->query('SELECT COUNT(*) FROM office_intake_events')->fetchColumn();
$beforeDisciplines=(int)$db->query('SELECT COUNT(*) FROM office_intake_request_disciplines')->fetchColumn();
try {
    $repo->register('kozijnklaar',$kkRequest,null,null,$kk);
    throw new RuntimeException('missing_brand_schema_accepted');
} catch (PDOException $expected) {
    if ($expected->getCode() !== '42S02') throw $expected;
}
$assertCount('office_intake_requests',$beforeRequests);
$assertCount('office_intake_events',$beforeEvents);
$assertCount('office_intake_request_disciplines',$beforeDisciplines);
foreach (\Brebo\Office\Intake\OfficeKozijnKlaarIntakeSchema::statements() as $sql) $db->exec($sql);
$kkId=$repo->register('kozijnklaar',$kkRequest,null,null,$kk);
if ($repo->register('kozijnklaar',$kkRequest,null,null,$kk)!==$kkId) {
    throw new RuntimeException('kozijnklaar_retry_duplicate');
}
$assertCount('office_intake_requests',$beforeRequests+1);
$assertCount('office_intake_events',$beforeEvents+1);
$assertCount('office_intake_request_disciplines',$beforeDisciplines+1);
$assertCount('office_intake_kozijnklaar_details',1);
$readKK=$db->prepare('SELECT payload_json,payload_sha256 FROM office_intake_kozijnklaar_details WHERE request_id=?');
$readKK->execute([$kkId]); $savedKK=$readKK->fetch(PDO::FETCH_ASSOC);
$expectedKK=\Brebo\Office\Intake\OfficeKozijnKlaarIntakeDetails::storageJson($kk);
if (!is_array($savedKK) || $savedKK['payload_json']!==$expectedKK
    || $savedKK['payload_sha256']!==hash('sha256',$expectedKK)) {
    throw new RuntimeException('kozijnklaar_readback_mismatch');
}
foreach (['dimension','answer'] as $change) {
    $changed=$kk;
    if ($change==='dimension') $changed['designs'][0]['width_mm']=3200;
    else $changed['benefit']['answers']['combined']='yes';
    try {
        $repo->register('kozijnklaar',$kkRequest,null,null,$changed);
        throw new RuntimeException('kozijnklaar_conflicting_retry_accepted');
    } catch (DomainException $expected) {
        if ($expected->getMessage()!=='kozijnklaar_intake_retry_conflict') throw $expected;
    }
}
foreach ([
    ['website',$kkRequest,null,$kk],
    ['kozijnklaar',$kkRequest,null,null],
    ['kozijnklaar',$kkRequest,7,$kk],
] as [$source,$request,$relation,$detail]) {
    try {
        $repo->register($source,$request,$relation,null,$detail);
        throw new RuntimeException('kozijnklaar_unsafe_context_accepted');
    } catch (InvalidArgumentException $expected) {
    }
}
$assertCount('office_intake_requests',$beforeRequests+1);
$assertCount('office_intake_events',$beforeEvents+1);
$assertCount('office_intake_request_disciplines',$beforeDisciplines+1);
$assertCount('office_intake_kozijnklaar_details',1);
$readKK->execute([$kkId]);
if ($readKK->fetch(PDO::FETCH_ASSOC)!==$savedKK) throw new RuntimeException('kozijnklaar_retry_mutated_evidence');
// Damage in the stored record must never be treated as an idempotent success.
$db->prepare("UPDATE office_intake_kozijnklaar_details SET payload_sha256=? WHERE request_id=?")
    ->execute([str_repeat('0',64),$kkId]);
try {
    $repo->register('kozijnklaar',$kkRequest,null,null,$kk);
    throw new RuntimeException('kozijnklaar_corrupted_digest_accepted');
} catch (DomainException $expected) {
    if ($expected->getMessage()!=='kozijnklaar_intake_retry_conflict') throw $expected;
}
$db->prepare("UPDATE office_intake_kozijnklaar_details SET payload_sha256=? WHERE request_id=?")
    ->execute([$savedKK['payload_sha256'],$kkId]);
if ($repo->register('kozijnklaar',$kkRequest,null,null,$kk)!==$kkId) throw new RuntimeException('kozijnklaar_retry_recovery_failed');
echo "OfficeKozijnKlaarIntake transaction OK (rollback, retry, conflict, exact readback)\n";
echo "OfficeCanonicalIntakeRepositoryMySqlTest OK\n";
