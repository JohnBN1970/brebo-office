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
echo "Engineering review route contract PASS\n";
