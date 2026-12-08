<?php
declare(strict_types=1);

/**
 * Fail-closed contract for the Office-test engineering answer approval UI.
 * This is a source contract; a real authenticated HTTP/MariaDB test is separate.
 */
$project = file_get_contents(__DIR__.'/../public/office-project.php');
$view = file_get_contents(__DIR__.'/../src/Engineering/OfficeEngineeringAnswerApprovalView.php');
$controller = file_get_contents(__DIR__.'/../src/Engineering/OfficeEngineeringAnswerApprovalController.php');
if ($project === false || $view === false || $controller === false) {
    throw new RuntimeException('Engineering goedkeuringsbestanden ontbreken');
}
foreach ([
    "OFFICE_TEST_ENGINEERING_ENABLED",
    "OfficeMount::isTest()",
    "engineering_action",
    "approve_answer",
    "office_project_csrf",
    "hash_equals(\$cookie, \$csrf)",
    "OfficeEngineeringAnswerApprovalController::approve(",
    "(int) \$operator->operatorId",
] as $needle) {
    if (!str_contains($project, $needle)) {
        throw new RuntimeException('Office-route mist contract: '.$needle);
    }
}
foreach ([
    'answered_pending_review',
    'engineering_memo_id',
    'engineering_question_id',
    'engineering_building_id',
    'name="csrf"',
    'Technisch antwoord goedkeuren',
] as $needle) {
    if (!str_contains($view, $needle)) {
        throw new RuntimeException('Goedkeuringsscherm mist contract: '.$needle);
    }
}
foreach ([
    'canManage(',
    'office_project_buildings',
    'memos',
    'approveQuestionAnswer(',
] as $needle) {
    if (!str_contains($controller, $needle)) {
        throw new RuntimeException('Goedkeuringscontroller mist contract: '.$needle);
    }
}
echo "Engineering approval route contract PASS\n";
