<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Closure;
use RuntimeException;

final class OfficeReportContextGate
{
    /** The callback must resolve permissions from trusted Office services. */
    public function __construct(private readonly Closure $authorize) {}

    public function requireAccess(string $actor, string $type, string $id, string $action): void
    {
        if (trim($actor) === '' || (!in_array($type, ['deal', 'project'], true) && !($type==='building' && getenv('OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED')==='enabled'))
            || !preg_match('/^[1-9][0-9]*$/D', $id)
            || !in_array($action, ['read', 'edit', 'export'], true)
            || ($this->authorize)($actor, $type, $id, $action) !== true) {
            throw new RuntimeException('report_context_access_denied');
        }
    }
}
