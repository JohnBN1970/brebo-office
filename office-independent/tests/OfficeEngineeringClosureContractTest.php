<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__.'/../src/Engineering/OfficeEngineeringMemoRepository.php');
if (!is_string($source)) throw new RuntimeException('RFI repository missing');
$start = strpos($source, 'public function closeAfterApprovedAnswers(');
$end = strpos($source, '/** @return array<string,mixed>|null */', $start === false ? 0 : $start);
if ($start === false || $end === false || $end <= $start) {
    throw new RuntimeException('RFI closure method missing');
}
$closure = substr($source, $start, $end - $start);
foreach ([
    'beginTransaction()', 'FOR UPDATE', "status = 'answered'",
    "status = 'answer_approved'", "'total'] < 1",
    "'total'] !== (int)", "status = 'closed'",
    "'rfi_closed'", 'rollBack()', 'commit()'
] as $required) {
    if (!str_contains($closure, $required)) {
        throw new RuntimeException('RFI closure missing safety gate: '.$required);
    }
}
echo "RFI closure contract PASS\n";
