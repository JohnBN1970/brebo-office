<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use PDO;
use RuntimeException;
require_once __DIR__.'/OfficeCrmScope.php';

/**
 * Resolves CRM document contexts from canonical deal data.
 * Request parameters never grant access: the authenticated operator and
 * the deal's persisted relation_id determine the returned context pair.
 */
final class OfficeCrmDocumentContextAccess
{
    public function __construct(private readonly PDO $db) {}

    /** @return list<array{context_type:string,context_id:string}> */
    public function contextsForOpportunity(int $operatorId, int $opportunityId, string $action): array
    {
        if ($operatorId < 1 || $opportunityId < 1 || !in_array($action, ['read', 'upload', 'link'], true)) {
            throw new RuntimeException('crm_document_context_denied');
        }

        $scopeEnabled = getenv('OFFICE_BASE_PATH') !== '/office';
        $scope = new OfficeCrmScope($this->db);

        if ($scopeEnabled && !$scope->canReadDeal($operatorId,$opportunityId)) {
            throw new RuntimeException('crm_document_context_denied');
        }

        $write = $action !== 'read';

        if ($scopeEnabled && $write &&
            !$scope->canEditDeal($operatorId,$opportunityId)) {
            throw new RuntimeException('crm_document_context_denied');
        }
        $sql = 'SELECT o.id, o.relation_id
            FROM office_crm_opportunities o
            JOIN office_crm_relations r ON r.id=o.relation_id
            JOIN office_operator_accounts a ON a.id=?
            WHERE o.id=? AND a.active=1';
        if ($write) {
            $sql .= " AND a.can_edit_crm=1 AND o.status='open' AND o.stage NOT IN ('won','lost')";
        }
        $query = $this->db->prepare($sql);
        $query->execute([$operatorId, $opportunityId]);
        $deal = $query->fetch(PDO::FETCH_ASSOC);
        if (!$deal || (int)$deal['relation_id'] < 1) {
            throw new RuntimeException('crm_document_context_denied');
        }

        $contexts = [
            ['context_type' => 'opportunity', 'context_id' => (string)(int)$deal['id']],
        ];

        $relationId = (int)$deal['relation_id'];

        $sharedAllowed = !$scopeEnabled || ($write
            ? $scope->canEditRelation($operatorId, $relationId)
            : $scope->canReadRelationSharedContent($operatorId, $relationId));

        if ($sharedAllowed) {
            $contexts[] = [
                'context_type' => 'organization',
                'context_id' => (string)$relationId,
            ];
        }

        return $contexts;
    }
}
