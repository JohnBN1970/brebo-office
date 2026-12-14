<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use PDO;

require_once __DIR__.'/OfficeCalcLaunchAccess.php';

/** Compatibility entry point for the existing native project-scope form. */
final class OfficeCalcProjectScopeRepository
{
    public function __construct(private readonly PDO $db) {}

    /** $calculationId is office_calc_calculations.id, never calculations.id. */
    public function canLaunch(int $operatorId, int $projectId, int $calculationId): bool
    {
        return (new OfficeCalcLaunchAccess($this->db))->canLaunch($operatorId, $projectId, $calculationId);
    }
}
