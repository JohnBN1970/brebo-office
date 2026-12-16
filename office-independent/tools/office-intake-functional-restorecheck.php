<?php
declare(strict_types=1);
/** Isolated restore-only end-to-end intake -> attribution -> CRM lead link smoke test. */
require_once dirname(__DIR__) . '/src/Intake/OfficeDisciplineCatalog.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeProcessBlueprint.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeIntakeProcessPlan.php';
require_once dirname(__DIR__) . '/src/Intake/OfficeCanonicalIntakeRepository.php';
require_once dirname(__DIR__) . '/src/Intake/WebsiteCrmOperatorContext.php';
require_once dirname(__DIR__) . '/src/Crm/OfficeVerifiedIntakeLeadLink.php';
require_once dirname(__DIR__) . '/src/Crm/OfficeAuthorizedIntakeLeadLink.php';

use Brebo\Office\Intake\OfficeCanonicalIntakeRepository;
use Brebo\Office\Intake\WebsiteCrmOperatorContext;
use Brebo\Office\Crm\OfficeAuthorizedIntakeLeadLink;

const DB_NAME = 'brebo_office_restorecheck_20261207';
function check(bool $pass, string $message): void {
    if (!$pass) throw new RuntimeException($message);
}
$db = null;
$intakeId = null;
$leadId = null;
try {
    check(PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--isolated-restore', 'EXPLICIT_RESTORE_FLAG_REQUIRED');
    $dsn = getenv('OFFICE_RESTORE_CHECK_DSN');
    check(is_string($dsn) && preg_match('/(?:^|;)dbname=brebo_office_restorecheck_20261207(?:;|$)/D', $dsn) === 1, 'RESTORE_DSN_REJECTED');
    $db = new PDO($dsn, getenv('OFFICE_RESTORE_CHECK_USER') ?: '', getenv('OFFICE_RESTORE_CHECK_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    check($db->query('SELECT DATABASE()')->fetchColumn() === DB_NAME, 'DATABASE_SCOPE_REJECTED');
    $operatorId = $db->query('SELECT id FROM office_operator_accounts WHERE active=1 AND can_edit_crm=1 ORDER BY id LIMIT 1')->fetchColumn();
    $sourceId = $db->query('SELECT id FROM office_crm_lead_sources ORDER BY id LIMIT 1')->fetchColumn();
    check($operatorId !== false && $sourceId !== false, 'REQUIRED_CRM_FIXTURES_MISSING');
    $sourceId = (int)$sourceId;
    $operator = new WebsiteCrmOperatorContext((string)$operatorId, 'isolated-restore-smoke', true);
    $unauthorized = new WebsiteCrmOperatorContext((string)$operatorId, 'isolated-restore-smoke', false);
    $unique = 'RESTORE-' . bin2hex(random_bytes(8));
    $create = $db->prepare("INSERT INTO office_crm_leads (source_id,title,status) VALUES (?,?,'active')");
    $create->execute([$sourceId, $unique]);
    $leadId = (int)$db->lastInsertId();
    $repo = new OfficeCanonicalIntakeRepository($db);
    $payload = ['request_id' => $unique, 'disciplines' => ['advies']];
    $attribution = ['campaign_id' => 12, 'campaign_source_code' => 'restorecheck', 'first_touch_channel' => 'email'];
    $intakeId = $repo->register('restorecheck', $payload, null, $attribution);
    check($repo->register('restorecheck', $payload, null, $attribution) === $intakeId, 'INTAKE_RETRY_FAILED');
    $attr = $db->prepare('SELECT campaign_id,campaign_source_code,first_touch_channel FROM office_intake_attribution WHERE request_id=?');
    $attr->execute([$intakeId]);
    $saved = $attr->fetch(PDO::FETCH_ASSOC);
    check(is_array($saved) && (int)$saved['campaign_id'] === 12 && $saved['campaign_source_code'] === 'restorecheck' && $saved['first_touch_channel'] === 'email', 'ATTRIBUTION_FAILED');
    $link = new OfficeAuthorizedIntakeLeadLink($db);
    check($link->link($operator,$intakeId,$leadId,true) === $leadId, 'LINK_FAILED');
    check($link->link($operator,$intakeId,$leadId,true) === $leadId, 'LINK_RETRY_FAILED');
    $checkActor = $db->prepare('SELECT verified_by FROM office_intake_lead_links WHERE intake_id=?');
    $checkActor->execute([$intakeId]);
    check($checkActor->fetchColumn() === (string)$operatorId, 'ACTOR_AUDIT_FAILED');
    foreach ([[$unauthorized,true,'CRM edit permission required.'],[$operator,false,'intake_lead_link_authorization_required']] as [$candidate,$verified,$error]) {
        try {
            $link->link($candidate,$intakeId,$leadId,$verified);
            throw new RuntimeException('UNAUTHORIZED_LINK_ACCEPTED');
        } catch (DomainException $expected) {
            check($expected->getMessage() === $error, 'UNEXPECTED_AUTHORIZATION_ERROR');
        }
    }
    try {
        $repo->register('restorecheck', $payload, null, ['campaign_id'=>13,'campaign_source_code'=>'restorecheck','first_touch_channel'=>'email']);
        throw new RuntimeException('ATTRIBUTION_CONFLICT_ACCEPTED');
    } catch (DomainException $expected) {
        check($expected->getMessage() === 'intake_retry_attribution_conflict', 'UNEXPECTED_ATTRIBUTION_ERROR');
    }
    echo "INTAKE_REGISTRATION=PASS\nATTRIBUTION=PASS\nRETRY_IDEMPOTENCY=PASS\nAUTHORIZED_LEAD_LINK=PASS\nACTOR_AUDIT=PASS\nUNAUTHORIZED_LINK_DENIAL=PASS\nATTRIBUTION_CONFLICT=PASS\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FUNCTIONAL_CHAIN=FAIL: ' . $e->getMessage() . "\n");
    $failed = true;
} finally {
    if ($db instanceof PDO && $db->query('SELECT DATABASE()')->fetchColumn() === DB_NAME) {
        try {
            if ($intakeId !== null) {
                foreach (['office_intake_lead_links'=>'intake_id','office_intake_attribution'=>'request_id','office_intake_request_disciplines'=>'request_id','office_intake_events'=>'request_id','office_intake_requests'=>'id'] as $table=>$field) {
                    $stmt=$db->prepare("DELETE FROM $table WHERE $field=?");
                    $stmt->execute([$intakeId]);
                }
            }
            if ($leadId !== null) {
                $stmt=$db->prepare('DELETE FROM office_crm_leads WHERE id=? AND title LIKE ?');
                $stmt->execute([$leadId,'RESTORE-%']);
            }
            echo "TEST_DATA_CLEANUP=PASS\n";
        } catch (Throwable $cleanupError) {
            fwrite(STDERR, 'TEST_DATA_CLEANUP=FAIL: ' . $cleanupError->getMessage() . "\n");
            $failed = true;
        }
    }
}
if (!empty($failed)) exit(1);
echo "FUNCTIONAL_CHAIN=PASS\n";
