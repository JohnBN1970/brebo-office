<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Closure;

final class OfficeReportAuthorization
{
    public function __construct(
        private readonly Closure $projectAccess,
        private readonly Closure $dealAccess
    ) {}

    public function __invoke(
        string $actor,
        string $type,
        string $id,
        string $action
    ): bool {
        if (!ctype_digit($actor) || (int)$actor < 1
            || !ctype_digit($id) || (int)$id < 1
            || !in_array($action, ['read','edit','export'], true)) {
            return false;
        }

        return match ($type) {
            'project' => ($this->projectAccess)(
                $actor,$type,$id,$action
            ) === true,
            'deal' => ($this->dealAccess)(
                $actor,$type,$id,$action
            ) === true,
            default => false
        };
    }
}
