<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__.'/../public/office-project.php');
if (!is_string($source)) throw new RuntimeException('Project controller unavailable');
$start = strpos($source, "if (\$_POST['engineering_action'] === 'submit_review')");
$end = strpos($source, "if (\$_POST['engineering_action'] === 'record_answer')", $start === false ? 0 : $start);
if ($start === false || $end === false || $end <= $start) {
    throw new RuntimeException('Engineering review handler missing');
}
$handler = substr($source, $start, $end - $start);
foreach ([
    'OfficeEngineeringMemoRepository',
    'submitForReview(',
    'office_project_buildings',
    'm.project_id = :project_id',
    'm.building_id = :building_id',
    'http_response_code(403)',
    'engineering_review_submitted=1',
] as $required) {
    if (!str_contains($handler, $required)) {
        throw new RuntimeException('Engineering review route missing: '.$required);
    }
}
if (str_contains($handler, chr(92).chr(92).'Brebo')) {
    throw new RuntimeException('Invalid doubled PHP namespace separators');
}
if (!str_contains($source, "'submit_review'")) {
    throw new RuntimeException('Review action not allowlisted');
}
foreach (['engineering_review_submitted=1', 'engineering_answer_saved=1', 'engineering_approved=1', 'engineering_saved=1', 'engineering_closed=1'] as $redirect) {
    if (!str_contains($source, '&tab=rfi&'.$redirect)) {
        throw new RuntimeException('RFI action does not return to RFI tab: '.$redirect);
    }
}
if (!str_contains($source, "['rfi' => 'RFI']") || !str_contains($source, "$activeTab === 'rfi'")) {
    throw new RuntimeException('Dedicated RFI project tab missing');
}
require __DIR__.'/OfficeEngineeringClosureContractTest.php';
echo "Engineering review route contract PASS\n";

$start = strpos($source, "if (\$_POST['engineering_action'] === 'close_rfi')");
$end = strpos($source, "if (\$_POST['engineering_action'] === 'record_answer')", $start === false ? 0 : $start);
if ($start === false || $end === false || $end <= $start) throw new RuntimeException('RFI close handler missing');
$closeHandler = substr($source, $start, $end - $start);
foreach (['office_project_buildings', 'm.project_id = :project_id', 'm.building_id = :building_id', 'closeAfterApprovedAnswers(', 'http_response_code(403)'] as $required) {
    if (!str_contains($closeHandler, $required)) throw new RuntimeException('RFI close handler missing: '.$required);
}

$authorizeStart = strpos($source, "if (\$_POST['engineering_action'] === 'authorize_rfi')");
$authorizeEnd = strpos($source, "if (\$_POST['engineering_action'] === 'close_rfi')", $authorizeStart === false ? 0 : $authorizeStart);
if ($authorizeStart === false || $authorizeEnd === false || $authorizeEnd <= $authorizeStart) throw new RuntimeException('RFI authorization route missing');
$authorizeHandler = substr($source, $authorizeStart, $authorizeEnd - $authorizeStart);
foreach (['office_project_buildings', 'm.project_id = :project_id', 'FILTER_VALIDATE_EMAIL', 'OfficeEngineeringMemoRenderer::render(', "hash('sha256', \$document)", 'authorizeReview(', '$canManage'] as $required) {
    if (!str_contains($authorizeHandler, $required)) throw new RuntimeException('RFI authorization route missing guard: '.$required);
}
