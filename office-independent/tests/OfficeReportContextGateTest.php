<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/Documents/OfficeReportContextGate.php';
use Brebo\Office\Documents\OfficeReportContextGate;

$gate = new OfficeReportContextGate(static fn($actor, $type, $id, $action): bool =>
    $actor === 'authorized' && (($type === 'deal' && $id === '12') || ($type === 'project' && $id === '34')) && in_array($action, ['read', 'edit'], true));
$gate->requireAccess('authorized', 'deal', '12', 'edit');
$gate->requireAccess('authorized', 'project', '34', 'read');
foreach ([
    ['other', 'deal', '12', 'read'],
    ['authorized', 'deal', '34', 'read'],
    ['authorized', 'project', '12', 'read'],
    ['authorized', 'deal', '12', 'export'],
    ['', 'deal', '12', 'read'],
    ['authorized', 'building', '12', 'read'],
    ['authorized', 'deal', '0', 'read'],
    ['authorized', 'deal', '12', 'delete'],
] as $request) {
    try {
        $gate->requireAccess(...$request);
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'report_context_access_denied') {
            continue;
        }
        throw $e;
    }
    throw new LogicException('Unauthorized report access was accepted');
}
echo "REPORT_CONTEXT_GATE=PASS\n";
