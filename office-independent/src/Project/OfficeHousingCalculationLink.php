<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use PDO;
require_once __DIR__.'/OfficeHousingCalculationScopeWriter.php';

/** Existing project form adapter; only the canonical Office calculation ID is linked. */
final class OfficeHousingCalculationLink
{
    public function __construct(private readonly PDO $db) {}
    public function link(int $projectId, int $housingTypeId, int $officeCalculationId, int $actorId, string $expectedRevision): void
    {
        (new OfficeHousingCalculationScopeWriter($this->db))->linkCalculation($projectId, $housingTypeId, $officeCalculationId, $actorId, $expectedRevision);
    }
}
