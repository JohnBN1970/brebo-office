<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Approval/OfficeApprovalPolicy.php';
require_once __DIR__.'/../src/Approval/OfficeApprovalExceptionRequest.php';

use Brebo\Office\Approval\OfficeApprovalPolicy as Policy;
use Brebo\Office\Approval\OfficeApprovalExceptionRequest as Request;

function expectRequestRejection(callable $action): void
{
    try {
        $action();
    } catch (DomainException $e) {
        return;
    }
    throw new RuntimeException('Expected rejection');
}

$at = new DateTimeImmutable('2026-01-01T10:00:00+01:00');
$request = new Request('project_start', 4, 3, 10, '  Fictieve aanvraag  ', $at);
$event = $request->auditData();
if ($event !== [
    'event' => 'approval_exception_requested',
    'process' => 'project_start',
    'project_id' => 4,
    'revision' => 3,
    'requester_id' => 10,
    'reason' => 'Fictieve aanvraag',
    'requested_at' => '2026-01-01T09:00:00.000000Z',
]) {
    throw new RuntimeException('Incorrect request metadata');
}
foreach (Policy::PROCESSES as $process) {
    if ($process !== 'project_start') {
        expectRequestRejection(fn() => new Request($process, 4, 3, 10, 'Reason', $at));
    }
}
expectRequestRejection(fn() => new Request('unknown', 4, 3, 10, 'Reason', $at));
expectRequestRejection(fn() => new Request('project_start', 0, 3, 10, 'Reason', $at));
expectRequestRejection(fn() => new Request('project_start', 4, 0, 10, 'Reason', $at));
expectRequestRejection(fn() => new Request('project_start', 4, 3, 0, 'Reason', $at));
foreach (['', '  ', str_repeat('x', 2001), "a\0b", "\xFF"] as $reason) {
    expectRequestRejection(fn() => new Request('project_start', 4, 3, 10, $reason, $at));
}
// A request cannot satisfy the normal independent approval requirement.
if (Policy::resolve('project_start', null) !== Policy::FOUR_EYES) {
    throw new RuntimeException('Unsafe default');
}
expectRequestRejection(fn() => Policy::assertReviewers(Policy::FOUR_EYES, '10', null));
expectRequestRejection(fn() => Policy::assertReviewers(Policy::FOUR_EYES, '10', '10'));
Policy::assertReviewers(Policy::FOUR_EYES, '10', '11');
echo "PASS\n";
