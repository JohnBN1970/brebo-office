<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use Brebo\Office\Project\OfficeNativeProjectAccess;
use PDO;

/** Private content/AI grants do not follow from a CRM write grant or membership.
 * Existing CRM-result/intake projections retain their existing reader policy.
 */
final class OfficeMarketingAccess
{
    public function __construct(private readonly PDO $db) {}

    public function allows(string $actor, string $action, ?int $projectId = null): bool
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $actor)
            || !in_array($action, ['read', 'edit', 'review', 'ai'], true)) return false;
        try {
            $query = $this->db->prepare("SELECT 1 FROM office_module_permissions p
                JOIN office_operator_accounts a ON a.id=p.operator_id
                WHERE a.id=? AND a.active=1 AND p.module='marketing' AND p.permission=?
                AND EXISTS (SELECT 1 FROM office_module_permissions r WHERE r.operator_id=a.id
                    AND r.module='marketing' AND r.permission='read') LIMIT 1");
            $query->execute([$actor, $action]);
            if ($query->fetchColumn() === false) return false;
            return $projectId === null || $this->canReadProject($actor, $projectId);
        } catch (\PDOException) {
            return false;
        }
    }

    public function canReadProject(string $actor, int $projectId): bool
    {
        if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
            || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled') return false;
        require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
        try { return (new OfficeNativeProjectAccess($this->db))->canRead($actor, $projectId); }
        catch (\PDOException) { return false; }
    }

    /** Only the canonical project ledger and current memberships supply options. */
    public function projects(string $actor): array
    {
        if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
            || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled') return [];
        try {
            $query = $this->db->prepare("SELECT DISTINCT p.id,p.code,p.title FROM office_projects p
                JOIN office_project_memberships m ON m.project_id=p.id
                JOIN office_operator_accounts a ON a.id=m.operator_id
                WHERE a.id=? AND a.active=1 AND m.permission IN ('read','manage')
                ORDER BY p.title,p.id LIMIT 200");
            $query->execute([$actor]);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) { return []; }
    }
}
