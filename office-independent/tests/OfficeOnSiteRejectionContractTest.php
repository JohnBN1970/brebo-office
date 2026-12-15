<?php
declare(strict_types=1);
$service=file_get_contents(dirname(__DIR__).'/src/Inzet/OfficeOnSiteApprovalService.php');
$page=file_get_contents(dirname(__DIR__).'/public/office-onsite-presence-review.php');
$repository=file_get_contents(dirname(__DIR__).'/src/Inzet/OnSitePresenceReviewRepository.php');
$installer=file_get_contents(dirname(__DIR__).'/deployment/hostinger/install-onsite-rejection-reasons-schema.php');
foreach (['function reject(', 'OnSite event pair is not a verified interval',
 'office_onsite_rejection_reasons', "'rejected',0", '$this->db->rollBack()',
 'OFFICE_TEST_ONSITE_REJECTION_SCHEMA_VERIFIED'] as $part) {
 if (!str_contains($service,$part)) throw new RuntimeException('Missing rejection guard: '.$part);
}
foreach (['review_action', 'rejection_reason', '->reject(', 'Registratie afgekeurd; geen uren geboekt.'] as $part) {
 if (!str_contains($page,$part)) throw new RuntimeException('Missing rejection UI: '.$part);
}
foreach (['PHP_SAPI', "'/office-test'", "'_office_test'", '--preflight', '--apply'] as $part) {
 if (!str_contains($installer,$part)) throw new RuntimeException('Missing test-only installer guard: '.$part);
}
foreach (['bulk_approve', 'count($pairs)>25', 'count($eligible)!==count($selected)', 'Bulkactie onderbroken', 'forManagerWeek('] as $part) {
 if (!str_contains($page,$part)) throw new RuntimeException('Missing bulk or week UI: '.$part);
}
foreach (['function forManagerWeek(', 'presence_week_history_incomplete', "REPLACE(SUBSTR(e.occurred_at_utc,1,19),'T',' ')<?"] as $part) {
 if (!str_contains($repository,$part)) throw new RuntimeException('Missing complete week guard: '.$part);
}
echo "ONSITE_REJECTION_CONTRACT_OK\n";


require_once dirname(__DIR__).'/src/Inzet/OfficeOnSiteReviewPresentation.php';
$presentation=\Brebo\Office\Inzet\OfficeOnSiteReviewPresentation::class;
$start='2026-12-12T23:57:00Z';$end='2026-12-14T05:32:00Z';
$seconds=(new DateTimeImmutable($end))->getTimestamp()-(new DateTimeImmutable($start))->getTimestamp();
if($presentation::duration($seconds)!=='29:35'||!$presentation::exception($seconds)
    ||$presentation::week($start,$end)!=='2026-W51')throw new RuntimeException('Overlong cross-week session must remain visible for review');
if($presentation::exception(8*3600)||$presentation::duration(3*3600+9*60)!=='3:09')
    throw new RuntimeException('Normal evidence duration format changed');
$project=file_get_contents(dirname(__DIR__).'/public/office-project.php');
foreach(['project-hours-action','project-hours-exception','office_onsite_hours_decisions','/inzet/onsite/uren-beoordelen?id='] as $part)
    if(!str_contains($project,$part))throw new RuntimeException('Missing project review contract: '.$part);
foreach(['Afkeuren (geen uren boeken)','Goedkeuren niet toegestaan.','OfficeOnSiteReviewPresentation::local($finish)'] as $part)
    if(!str_contains($page,$part))throw new RuntimeException('Missing exceptional session handling: '.$part);
echo "ONSITE_PROJECT_HOURS_REVIEW_CONTRACT_OK\n";
