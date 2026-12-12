<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/WorkingBudget/AddressQuantityProjection.php';

use Brebo\Office\WorkingBudget\AddressQuantityProjection;

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function rejects(callable $callback, string $message): void {
    try { $callback(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
}

$objects = [];
$quantities = [];
for ($id = 1; $id <= 8; $id++) {
    $objects[$id] = ['dwelling_id' => $id, 'dwelling_revision' => str_repeat('a', 64)];
    $quantities[$id] = $id === 6 ? '2.0000' : '1.0000';
}
$application = [
    'snapshot' => ['schema' => 1, 'mode' => 'selection', 'objects' => $objects],
    'line_required' => ['window' => $quantities],
];
$projected = AddressQuantityProjection::fromDwellingApplication($application);
check(count($projected) === 8, 'Eight distinct dwellings required');
check($projected[5]['dwelling_id'] === 6 && $projected[5]['lines']['window'] === '2.0000',
    'Dwelling six must retain its exception');
foreach ($projected as $row) {
    if ($row['dwelling_id'] !== 6) check($row['lines']['window'] === '1.0000',
        'Other seven dwellings must remain unchanged');
}
check($application['line_required']['window'][6] === '2.0000', 'Input must remain unchanged');

$missing = $application;
unset($missing['line_required']['window'][3]);
rejects(static fn() => AddressQuantityProjection::fromDwellingApplication($missing),
    'Incomplete allocation must fail closed');

$unknown = $application;
$unknown['line_required']['window'][99] = '1.0000';
rejects(static fn() => AddressQuantityProjection::fromDwellingApplication($unknown),
    'Unknown dwelling must fail closed');

$stale = $application;
$stale['snapshot']['objects'][6]['dwelling_revision'] = 'stale';
rejects(static fn() => AddressQuantityProjection::fromDwellingApplication($stale),
    'Invalid dwelling revision must fail closed');

echo "Address quantity projection: 8 dwellings, exception, source immutability and guards OK\n";
