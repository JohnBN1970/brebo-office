<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use DateTimeImmutable;

/** Read-only project schedule health derived from saved planning tasks. */
final class OfficeProjectPlanningMetrics {
  public static function summarize(array $items, ?string $today = null): array {
    $today = $today ?? (new DateTimeImmutable('today'))->format('Y-m-d');
    $result = ['total'=>0,'done'=>0,'active'=>0,'waiting'=>0,'critical'=>0,
      'overdue'=>0,'due_soon'=>0,'at_risk'=>0,'milestones'=>0,'milestones_done'=>0,'milestones_due_soon'=>0,'completion_percent'=>0,'planned_percent'=>0,'schedule_variance_pp'=>0,'attention'=>[]];
    $plannedUnits = 0;
    $todayDate = new DateTimeImmutable($today);
    foreach ($items as $item) {
      $start = (string)($item['planned_start'] ?? '');
      $end = (string)($item['planned_end'] ?? '');
      if (!self::dateOk($start) || !self::dateOk($end) || $end < $start) continue;
      $result['total']++;
      // A one-day task is an operational milestone; no schema migration required.
      $milestone = $start === $end;
      if ($milestone) {
        $result['milestones']++;
        if ((string)($item['status'] ?? '') === 'done') $result['milestones_done']++;
        if ((string)($item['status'] ?? '') !== 'done' && $end >= $today
            && $end <= $todayDate->modify('+7 days')->format('Y-m-d')) $result['milestones_due_soon']++;
      }
      $startDate = new DateTimeImmutable($start);
      $endDate = new DateTimeImmutable($end);
      $days = max(1, (int)$startDate->diff($endDate)->days + 1);
      $elapsed = $todayDate < $startDate ? 0 : ($todayDate >= $endDate ? $days : (int)$startDate->diff($todayDate)->days + 1);
      $plannedUnits += 100 * $elapsed / $days;
      $status = (string)($item['status'] ?? 'planned');
      if ($status === 'done') $result['done']++;
      if ($status === 'in_progress') $result['active']++;
      if ($status === 'waiting') $result['waiting']++;
      if ($status === 'critical') $result['critical']++;
      if ($status !== 'done' && $end < $today) $result['overdue']++;
      if ($status === 'planned' && $start < $today && $end >= $today) $result['at_risk']++;
      if ($status !== 'done' && $end >= $today && $end <= (new DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d')) $result['due_soon']++;
      if ($status === 'critical' || ($status !== 'done' && $end < $today) || ($status === 'planned' && $start < $today && $end >= $today)) {
        $result['attention'][] = ['title'=>(string)($item['title'] ?? ''),'end'=>$end,
          'reason'=>$status === 'critical' ? 'Kritiek' : ($end < $today ? 'Over tijd' : 'Nog niet gestart')];
      }
    }
    $result['completion_percent'] = $result['total'] > 0
      ? (int)round(100*$result['done']/$result['total']) : 0;
    $result['planned_percent'] = $result['total'] > 0 ? (int)round($plannedUnits / $result['total']) : 0;
    $result['schedule_variance_pp'] = $result['completion_percent'] - $result['planned_percent'];
    return $result;
  }
  private static function dateOk(string $value): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
  }
}
