<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use Brebo\Office\Project\OfficeNativeProjectAccess;

final class OfficeAiKnowledgeAccess
{
    public function __construct(private readonly PDO $db) {}

    public function __invoke(string $actor, string $type, string $scope, string $action): bool
    {
        if (getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED') !== 'enabled'
            || getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED') !== 'enabled'
            || !preg_match('/^[1-9][0-9]*$/D', $actor)
            || (string)(int)$actor !== $actor
            || !in_array($action, ['read','create','review','withdraw','approve_own'], true)) {
            return false;
        }
        // Company-wide access requires an authoritative administration resolver.
        // Deal access requires a verified dossier-specific access policy.
        if ($type !== 'project' || !preg_match('/^[1-9][0-9]*$/D', $scope)
            || (string)(int)$scope !== $scope) {
            return false;
        }
        $projects = new OfficeNativeProjectAccess($this->db);
        if (!$projects->canRead((int)$actor, (int)$scope)
            || (in_array($action, ['create','withdraw','approve_own'], true)
                && !$projects->canManage((int)$actor, (int)$scope))) {
            return false;
        }
        // Separate account grant. The browser role preview is never authoritative.
        if ($action === 'approve_own' && !$this($actor,$type,$scope,'create')) return false;
        $q = $this->db->prepare("SELECT 1 FROM office_module_permissions p
            JOIN office_operator_accounts a ON a.id=p.operator_id
            WHERE p.operator_id=? AND p.module='ai_knowledge' AND p.permission=?
            AND a.active=1 AND EXISTS (
                SELECT 1 FROM office_module_permissions r
                WHERE r.operator_id=p.operator_id AND r.module='ai_knowledge'
                AND r.permission='read'
            ) LIMIT 1");
        $q->execute([(int)$actor,$action]);
        return $q->fetchColumn() !== false;
    }
}
