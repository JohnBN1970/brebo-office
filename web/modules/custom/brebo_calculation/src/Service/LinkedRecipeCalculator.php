<?php

declare(strict_types=1);

namespace Drupal\brebo_calculation\Service;

/**
 * Pure calculation helper for linked recipe components.
 *
 * Inputs are ordered by dependency. Each component may reference the output
 * of earlier components by its key. No persistence or UI assumptions.
 */
final class LinkedRecipeCalculator {

  /**
   * @param array<string,float|int> $inputs
   * @param list<array<string,mixed>> $components
   * @return array<string,array<string,float|string>>
   */
  public function calculate(array $inputs, array $components): array {
    $values = [];
    foreach ($inputs as $key => $value) {
      if (!is_finite((float) $value) || (float) $value < 0) {
        throw new \InvalidArgumentException('Invalid input: ' . $key);
      }
      $values[$key] = (float) $value;
    }
    $results = [];
    foreach ($components as $component) {
      $key = (string) ($component['key'] ?? '');
      $source = (string) ($component['source'] ?? '');
      if ($key === '' || array_key_exists($key, $values) || !array_key_exists($source, $values)) {
        throw new \InvalidArgumentException('Duplicate key or unresolved recipe dependency: ' . $key);
      }
      $factor = (float) ($component['factor'] ?? 1);
      $waste = (float) ($component['waste_pct'] ?? 0);
      $packSize = (float) ($component['pack_size'] ?? 0);
      $rate = (float) ($component['unit_cost'] ?? 0);
      foreach ([$factor, $waste, $packSize, $rate] as $number) {
        if (!is_finite($number) || $number < 0) {
          throw new \InvalidArgumentException('Negative or invalid recipe component value: ' . $key);
        }
      }
      $base = $values[$source] * $factor;
      $required = $base * (1 + $waste / 100);
      $purchase = $packSize > 0 ? ceil($required / $packSize) : $required;
      $cost = $purchase * $rate;
      if (!is_finite($cost)) {
        throw new \InvalidArgumentException('Recipe calculation overflow: ' . $key);
      }
      // Linked downstream components use required consumption, not rounded packs.
      $values[$key] = $required;
      $results[$key] = [
        'type' => (string) ($component['type'] ?? 'material'),
        'base_quantity' => $base,
        'required_quantity' => $required,
        'purchase_quantity' => $purchase,
        'purchase_unit_size' => $packSize,
        'unit_cost' => $rate,
        'total_cost' => $cost,
      ];
    }
    return $results;
  }

}
