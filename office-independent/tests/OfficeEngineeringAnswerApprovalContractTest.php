<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__.'/../src/Engineering/OfficeEngineeringMemoRepository.php');
if ($source === false) throw new RuntimeException('Engineering repository ontbreekt');
foreach ([
    'function approveQuestionAnswer(',
    "m.building_id = :building_id",
    "m.status = 'answered'",
    "q.status",
    "answered_pending_review",
    "answer_recorded",
    "hash_equals(\$author, trim(\$authenticatedReviewerId))",
    "answer_approved",
    "FOR UPDATE",
    "beginTransaction()",
    "rollBack()",
] as $contract) {
    if (!str_contains($source, $contract)) {
        throw new RuntimeException('Ontbrekende antwoordgoedkeuringscontrole: '.$contract);
    }
}
echo "Engineering answer approval contract PASS\n";
