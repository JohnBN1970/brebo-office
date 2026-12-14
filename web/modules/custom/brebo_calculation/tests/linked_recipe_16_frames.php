<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Service/LinkedRecipeCalculator.php';

use Drupal\brebo_calculation\Service\LinkedRecipeCalculator;

function checkClose(float $actual, float $expected, string $name): void {
  if (abs($actual - $expected) > 0.000001) {
    throw new RuntimeException("$name: expected $expected, got $actual");
  }
}

$calculator = new LinkedRecipeCalculator();
$components = [
  ['key' => 'perimeter_total', 'source' => 'perimeter_each', 'factor' => 16],
  ['key' => 'frame', 'source' => 'perimeter_total', 'waste_pct' => 10, 'unit_cost' => 4],
  ['key' => 'compriband', 'source' => 'perimeter_total', 'waste_pct' => 10, 'unit_cost' => 2],
  ['key' => 'pur', 'source' => 'perimeter_total', 'factor' => 0.12, 'pack_size' => 0.75, 'unit_cost' => 8],
  ['key' => 'screws', 'source' => 'perimeter_total', 'factor' => 4, 'pack_size' => 100, 'unit_cost' => 15],
  ['key' => 'labor', 'source' => 'perimeter_total', 'type' => 'labor', 'factor' => 0.15, 'unit_cost' => 55],
];
$result = $calculator->calculate(['perimeter_each' => 5.4], $components);
checkClose((float) $result['perimeter_total']['required_quantity'], 86.4, 'perimeter');
checkClose((float) $result['frame']['required_quantity'], 95.04, 'frame with waste');
checkClose((float) $result['compriband']['required_quantity'], 95.04, 'compriband with waste');
checkClose((float) $result['pur']['purchase_quantity'], 14, 'pur cartridges');
checkClose((float) $result['screws']['purchase_quantity'], 4, 'screw boxes');
checkClose((float) $result['labor']['required_quantity'], 12.96, 'optional labor hours');
checkClose((float) $result['labor']['total_cost'], 712.8, 'labor cost');

$withoutLabor = array_values(array_filter($components, static fn (array $line): bool => $line['key'] !== 'labor'));
$materialOnly = $calculator->calculate(['perimeter_each' => 5.4], $withoutLabor);
if (isset($materialOnly['labor'])) {
  throw new RuntimeException('Labor must remain optional.');
}
$changed = $calculator->calculate(['perimeter_each' => 6], $components);
checkClose((float) $changed['frame']['required_quantity'], 105.6, 'geometry change propagates');
checkClose((float) $changed['labor']['required_quantity'], 14.4, 'labor recalculates');

try {
  $calculator->calculate(['perimeter_each' => 5.4], [['key' => 'bad', 'source' => 'unknown']]);
  throw new RuntimeException('Unknown dependency should be rejected.');
}
catch (InvalidArgumentException $expected) {
  // Expected.
}

echo "PASS: 16 frames, waste, packaging, optional labor, recalculation and dependency validation\n";
