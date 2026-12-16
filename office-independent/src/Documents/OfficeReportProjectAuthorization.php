<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Brebo\Office\Project\OfficeNativeProjectAccess;

final class OfficeReportProjectAuthorization
{
    public function __construct(private readonly OfficeNativeProjectAccess $access) {}

    public function __invoke(string $actor, string $type, string $id, string $action): bool
    {
        if ($type !== 'project' || !in_array($action, ['read', 'edit', 'export'], true)) {
            return false;
        }
        $operator = filter_var($actor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $project = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($operator === false || $project === false) {
            return false;
        }
        return $this->access->canRead($operator, $project)
            && ($action === 'read' || $this->access->canManage($operator, $project));
    }
}
