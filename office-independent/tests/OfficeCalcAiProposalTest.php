<?php
declare(strict_types=1);

require_once __DIR__
    . '/../src/Calculation/OfficeCalcAiProposal.php';

use Brebo\Office\Calculation\OfficeCalcAiProposal;

$input = [
    'line_id' => 'test-line-01',
    'field' => 'quantity',
    'proposed_value' => '144.0000',
    'reason' => '24 kozijnen maal 6 meter',
    'source' => 'Testberekening'
];

$result = OfficeCalcAiProposal::validate($input);

if ($result['status'] !== 'pending'
    || $result['human_review_required'] !== true
    || $result['proposed_value'] !== '144.0000'
) {
    throw new RuntimeException('Valid proposal failed');
}

$invalid = [
    ['field' => 'delete'],
    ['field' => 'unknown'],
    ['proposed_value' => '-1'],
    ['proposed_value' => '0'],
    ['proposed_value' => 'abc'],
    ['proposed_value' => '1.12345'],
    ['reason' => ''],
    ['source' => ''],
    ['line_id' => '../invalid']
];

foreach ($invalid as $change) {
    try {
        OfficeCalcAiProposal::validate(
            array_replace($input, $change)
        );
        throw new RuntimeException(
            'Invalid proposal accepted'
        );
    } catch (DomainException $expected) {
        // Expected rejection.
    }
}

echo "AI_PROPOSAL_TEST_PASS: 10 scenarios\n";
