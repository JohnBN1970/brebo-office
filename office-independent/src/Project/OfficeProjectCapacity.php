<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use Brebo\Office\WorkingBudget\LockedBaselineLines;
use InvalidArgumentException;
use RuntimeException;
require_once __DIR__.'/../WorkingBudget/LockedBaselineLines.php';

final class OfficeProjectCapacity
{
    public function __construct(private readonly LockedBaselineLines $baseline) {}

    public function forProject(int $projectId, int $people, float $hoursPerDay): array
    {
        $budget = $this->baseline->forProject($projectId);
        if ($budget === null) throw new RuntimeException('LOCKED_BASELINE_REQUIRED');
        return self::project($budget, $people, $hoursPerDay);
    }

    /** Labor quantities are hours; caller supplies proposed, not confirmed, staffing. */
    public static function project(array $budget, int $people, float $hoursPerDay): array
    {
        if (empty($budget['locked_at']) || $people < 1 || !is_finite($hoursPerDay) || $hoursPerDay <= 0 || $hoursPerDay > 24) {
            throw new InvalidArgumentException('INVALID_CAPACITY_INPUT');
        }
        $groups = [];
        $unassigned = 0.0;
        $total = 0.0;
        $capacity = $people * $hoursPerDay;
        foreach ($budget['lines'] as $line) {
            if ($line['cost_type'] !== 'labor') continue;
            $raw = $line['quantity_decimal'] ?? $line['quantity'];
            if (!is_numeric($raw) || !is_finite((float)$raw) || (float)$raw < 0) throw new InvalidArgumentException('INVALID_LABOR_QUANTITY');
            $hours = (float)$raw;
            $total += $hours;
            $ref = trim((string)($line['activity_ref'] ?? ''));
            if ($ref === '') { $unassigned += $hours; continue; }
            $groups[$ref] = ($groups[$ref] ?? 0.0) + $hours;
        }
        $activities = [];
        foreach ($groups as $ref => $hours) {
            $activities[] = ['activity_ref'=>(string)$ref,'budget_hours'=>$hours,'required_workdays'=>(int)ceil($hours/$capacity)];
        }
        return ['baseline_id'=>$budget['baseline_id'],'budget_hours'=>$total,'unassigned_hours'=>$unassigned,'proposed_daily_capacity'=>$capacity,'minimum_workdays'=>(int)ceil($total/$capacity),'activities'=>$activities];
    }
}
