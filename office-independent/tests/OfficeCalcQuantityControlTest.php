<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcQuantityControl.php';
use Brebo\Office\Calculation\OfficeCalcQuantityControl as Control;

$assert = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$reject = static function(callable $fn) use ($assert): void { try { $fn(); } catch (DomainException) { return; } $assert(false, 'Expected quantity rejection'); };
$row = static fn(string $ref, string $quantity, int $building = 1, ?int $type = 10, string $mark = 'Aa', string $unit = 'st'): array =>
    ['building_id' => $building, 'housing_type_id' => $type, 'mark' => $mark, 'unit' => $unit, 'quantity' => $quantity, 'source_ref' => $ref];
$request = [$row('request:1', '36'), $row('request:2', '1151', 1, null, 'Totaal', 'm2'), $row('request:3', '2262', 1, null, 'Totaal', 'm')];
$measured = [$row('state:1', '20'), $row('state:2', '16', 1, 10, 'Aa', 'stuks'),
    $row('state:3', '1151.0367', 1, null, 'Totaal', 'm²'), $row('state:4', '2262.12', 1, null, 'Totaal', 'm')];
$result = Control::compare($request, $measured);
$byUnit = array_column($result['totals'], null, 'unit');
$assert($result['complete'] && !$result['equal'] && $result['counts']['equal'] === 1 && $result['counts']['different'] === 2, 'Completeness/equality');
$assert($byUnit['st']['difference'] === '0.0000' && $byUnit['m2']['difference'] === '0.0367' && $byUnit['m']['difference'] === '0.1200', 'Exact separate-unit differences');
$isolation = Control::compare([$row('a', '1')], [$row('b', '1', 2), $row('c', '1', 1, 11), $row('d', '1', 1, 10, 'Ab'), $row('e', '1', 1, 10, 'Aa', 'm')]);
$assert(count($isolation['rows']) === 5 && !$isolation['complete'] && !$isolation['equal'], 'Block/type/mark/unit isolation');
$assert($isolation['totals'][0]['difference'] === null, 'Unknown counterpart is not zero');
$zero = Control::compare([$row('a', '0')], [$row('b', '0')]);
$assert($zero['equal'] && $zero['rows'][0]['measured'] === '0.0000', 'Measured zero remains a real quantity');
$reject(static fn() => Control::compare([], [$row('duplicate', '1'), $row('duplicate', '1')]));
$reject(static fn() => Control::quantity(0.1));
$reject(static fn() => Control::quantity('1e3'));
$reject(static fn() => Control::quantity('-1'));
$reject(static fn() => Control::quantity('1.00001'));
$key = Control::key($measured[0]);
$submitted = Control::submissionRows($measured, [$key => '35,5']);
$submittedResult = Control::compare($submitted, $measured);
$assert(count($submitted) === 1 && $submitted[0]['quantity'] === '35.5000', 'Authorized request quantity');
$reject(static fn() => Control::submissionRows($measured, [str_repeat('f', 64) => '50']));
$reject(static fn() => Control::submissionRows($measured, [$key => ['35']]));
$assert(Control::submissionRows($measured, [$key => '']) === [], 'Empty request remains unknown');
$source = $row('office:1@1', '16') + ['element_id' => 1, 'revision' => 1];
$recipe = static fn(string $instance, string $quantity = '16', int $revision = 1): array =>
    ['instance_id' => $instance, 'quantity' => $quantity, 'source' => ['id' => 1, 'building_id' => 1, 'housing_type_id' => 10, 'unit' => 'st', 'revision' => $revision]];
$coverage = Control::recipeCoverage([$source], [$recipe('mount'), $recipe('seal')]);
$assert($coverage['equal'] && $coverage['rows'][0]['measured'] === '16.0000', 'Several work recipes must not double physical quantity');
$coverage = Control::recipeCoverage([$source], [$recipe('mount', '17')]);
$assert($coverage['rows'][0]['difference'] === '1.0000' && !$coverage['equal'], 'Recipe override is a visible physical difference');
$coverage = Control::recipeCoverage([$source], [$recipe('mount'), $recipe('seal', '17')]);
$assert($coverage['rows'][0]['status'] === 'conflicting_recipes' && $coverage['rows'][0]['measured'] === null
    && $coverage['totals'][0]['measured'] === null && !$coverage['complete'], 'Conflicting recipes cannot produce a reassuring sum');
$stale = Control::recipeCoverage([$source], [$recipe('mount', '16', 2)]);
$assert(!$stale['complete'] && $stale['issues'][0]['kind'] === 'stale_source', 'Revision change needs review');
$wrongScope = $recipe('mount'); $wrongScope['source']['housing_type_id'] = 99;
$assert(Control::recipeCoverage([$source], [$wrongScope])['rows'][0]['status'] === 'conflicting_recipes', 'Changed type scope cannot silently match');
$foreign = $recipe('foreign'); $foreign['source']['id'] = 200;
$assert(Control::recipeCoverage([$source], [$foreign])['issues'][0]['kind'] === 'unlinked_source', 'Unlinked source is explicit');
$reject(static fn() => Control::recipeCoverage([$source], [$recipe('duplicate'), $recipe('duplicate')]));
echo "OFFICE_CALC_QUANTITY_CONTROL_PASS\n";
