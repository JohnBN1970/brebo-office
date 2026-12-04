<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use InvalidArgumentException;

/** Validate predecessor links before persisting a project schedule. */
final class OfficeProjectPlanDependencies {
  /**
   * @param array<int,array{id:int,predecessor_id?:int|null,planned_start:string,planned_end:string}> $tasks
   * @return array<int,string> task id => blocking reason
   */
  public static function validate(array $tasks): array {
    $byId = [];
    foreach ($tasks as $task) {
      $id = (int)($task['id'] ?? 0);
      if ($id < 1 || isset($byId[$id])) throw new InvalidArgumentException('Dubbel of ongeldig taaknummer.');
      $byId[$id] = $task;
    }
    $issues = [];
    foreach ($byId as $id => $task) {
      $predecessor = (int)($task['predecessor_id'] ?? 0);
      if ($predecessor === 0) continue;
      if ($predecessor === $id) { $issues[$id] = 'Taak kan niet van zichzelf afhangen.'; continue; }
      if (!isset($byId[$predecessor])) { $issues[$id] = 'Voorganger ontbreekt in projectplanning.'; continue; }
      if ((string)$task['planned_start'] <= (string)$byId[$predecessor]['planned_end']) {
        $issues[$id] = 'Taak begint voordat de voorganger is afgerond.';
      }
      $seen = [$id=>true];
      $next = $predecessor;
      while ($next > 0 && isset($byId[$next])) {
        if (isset($seen[$next])) { $issues[$id] = 'Circulaire taakafhankelijkheid.'; break; }
        $seen[$next] = true;
        $next = (int)($byId[$next]['predecessor_id'] ?? 0);
      }
    }
    return $issues;
  }
}
