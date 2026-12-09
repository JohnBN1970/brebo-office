<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
require_once __DIR__.'/OfficeCrmDirectProjectTransfer.php';
require_once __DIR__.'/OfficeCrmNativeProjectAdapter.php';

/**
 * Explicit application service. The HTTP controller must validate the current
 * Office session, request CSRF and the user-intended accepted opportunity.
 * This does not start work or create a calculation / locked budget.
 */
final class OfficeCrmDirectProjectAcceptance
{
    public function __construct(private readonly PDO $db) {}

    public function transferForOperator(int $operatorId,int $opportunityId,?int $documentId=null,?string $price=null): int
    {
        // Check on every invocation, including idempotent repeat requests.
        // The adapter rechecks inside the creation transaction.
        if ($operatorId < 1 || $opportunityId < 1) {
            throw new \DomainException('Invalid transfer identity');
        }
        $actor=$this->db->prepare(
            "SELECT 1 FROM office_operator_accounts a
             JOIN office_module_permissions g ON g.operator_id=a.id
             WHERE a.id=? AND a.active=1 AND g.module='projects'
               AND g.permission='create' LIMIT 1"
        );
        $actor->execute([$operatorId]);
        if ($actor->fetchColumn()===false) {
            throw new \DomainException('Native project creation permission required');
        }
        $projectId = (new OfficeCrmDirectProjectTransfer($this->db))->transfer(
            $opportunityId,
            new OfficeCrmNativeProjectAdapter($operatorId),
            $documentId===null ? null : function(array $deal) use ($operatorId,$documentId,$price): void {
                if ($documentId<1 || !preg_match('/^([0-9]{1,12})(?:[,.]([0-9]{1,2}))?$/D',$price??'',$parts)) {
                    throw new \DomainException('Controleer het bewijsdocument en de opdrachtwaarde.');
                }
                $cents=(int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
                $write=$this->db->prepare("INSERT INTO office_commercial_acceptances
                    (opportunity_id,acceptance_kind,evidence_document_id,accepted_by_operator_id,
                     accepted_at,contract_amount_ex_vat_cents,idempotency_key)
                    SELECT ?,'direct_order',?,a.id,CURRENT_TIMESTAMP,?,? FROM office_operator_accounts a
                    JOIN office_module_permissions g ON g.operator_id=a.id
                    WHERE a.id=? AND a.active=1 AND a.can_edit_crm=1 AND g.module='projects' AND g.permission='create'");
                $write->execute([$deal['id'],$documentId,$cents,hash('sha256','direct-order:'.$deal['id']),$operatorId]);
                if ($write->rowCount()!==1) throw new \DomainException('Opdrachtacceptatie vereist CRM-schrijfrecht.');
            }
        );
        // A second creator may be authorized to create projects but not to
        // view an existing project created by another operator. Do not leak
        // its ID through the idempotent direct-transfer response.
        $membership=$this->db->prepare(
            "SELECT 1 FROM office_project_memberships m
             JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
             WHERE m.project_id=? AND m.operator_id=?
               AND m.permission IN ('read','manage') LIMIT 1"
        );
        $membership->execute([$projectId,$operatorId]);
        if ($membership->fetchColumn()===false) {
            throw new \DomainException('Project membership required to open transferred project');
        }
        return $projectId;
    }
}
