<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use DomainException;
use PDO;

/**
 * Atomic, idempotent direct-order transfer. No calculation or budget is fabricated.
 * Requires installed mapping schema and an authorized caller.
 */
final class OfficeCrmDirectProjectTransfer
{
    public const MANUAL_CONFIRMATION = 'manual_direct_order_confirmation:v1';

    public function __construct(private readonly PDO $db) {}

    public function transfer(int $opportunityId, callable $createProject, ?callable $recordAcceptance=null): int
    {
        if ($opportunityId < 1 || $this->db->inTransaction()) {
            throw new DomainException('Invalid direct transfer transaction');
        }
        $driver=(string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver,['mysql','sqlite'],true)) {
            throw new DomainException('Unsupported transfer database driver');
        }
        $lock=$driver==='mysql' ? ' FOR UPDATE' : '';
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id,relation_id,title,stage,status FROM office_crm_opportunities WHERE id=?'.$lock);
            $q->execute([$opportunityId]);
            $opportunity=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($opportunity) || $opportunity['stage']!=='won'
                || !in_array($opportunity['status'],['won','closed'],true)) {
                throw new DomainException('Opportunity is not accepted');
            }
            $existing=$this->db->prepare('SELECT project_id FROM office_crm_direct_project_transfers WHERE opportunity_id=?'.$lock);
            $existing->execute([$opportunityId]);
            $projectId=$existing->fetchColumn();
            $calc=$this->db->prepare('SELECT office_project_id FROM office_calc_crm_acceptance_transfers WHERE crm_opportunity_id=? LIMIT 1'.$lock);
            $calc->execute([(string)$opportunityId]);
            if ($calc->fetchColumn()!==false) {
                throw new DomainException('Calculation project transfer already exists');
            }
            if ($projectId!==false) {
                // An idempotent retry may only confirm a project that still exists.
                // Never return an orphaned mapping as a successful transfer.
                $verifyExisting=$this->db->prepare('SELECT id FROM office_projects WHERE id=?');
                $verifyExisting->execute([(int)$projectId]);
                if ((int)$verifyExisting->fetchColumn() !== (int)$projectId || (int)$projectId < 1) {
                    throw new DomainException('Direct transfer mapping references a missing project');
                }
                $this->db->commit();
                return (int)$projectId;
            }
            $draft=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE opportunity_id=? LIMIT 1'.$lock);
            $draft->execute([$opportunityId]);
            $offer=$this->db->prepare("SELECT id FROM office_quotations WHERE opportunity_id=? AND status IN ('sent','accepted') LIMIT 1".$lock);
            $offer->execute([$opportunityId]);
            if ($draft->fetchColumn()!==false || $offer->fetchColumn()!==false) {
                throw new DomainException('Gebruik de overdracht van de geaccepteerde offerte.');
            }
            if ($recordAcceptance!==null) {
                $recordAcceptance($opportunity);
            }
            $acceptance=$this->db->prepare(
                "SELECT a.evidence_document_id,a.evidence_reference,o.sha256,a.contract_amount_ex_vat_cents
                 FROM office_commercial_acceptances a
                 LEFT JOIN office_documents d ON d.id=a.evidence_document_id AND d.lifecycle_status='active'
                 LEFT JOIN office_document_originals o ON o.id=d.original_id AND o.byte_size>0
                 WHERE a.opportunity_id=? AND a.acceptance_kind='direct_order' AND a.quotation_id IS NULL
                   AND a.accepted_by_operator_id>0 AND a.accepted_at IS NOT NULL
                   AND a.contract_amount_ex_vat_cents>=0
                   AND ((a.evidence_document_id IS NULL AND a.evidence_reference=?)
                     OR (d.id IS NOT NULL AND o.id IS NOT NULL
                   AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id
                     AND c.context_type='organization' AND c.context_id=? AND c.relation_role IN ('contractual','correspondence'))
                   AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id
                     AND (c.context_type<>'organization' OR c.context_id<>?))))".$lock
            );
            $relation=(string)$opportunity['relation_id'];
            $acceptance->execute([$opportunityId,self::MANUAL_CONFIRMATION,$relation,$relation]);
            $proof=$acceptance->fetch(PDO::FETCH_ASSOC);
            $manuallyConfirmed=$proof && $proof['evidence_document_id']===null
                && $proof['evidence_reference']===self::MANUAL_CONFIRMATION;
            if (!$proof || (!$manuallyConfirmed && !preg_match('/^[a-f0-9]{64}$/D',(string)$proof['sha256']))) {
                throw new DomainException('Geregistreerd opdrachtbewijs ontbreekt.');
            }
            // Adapter must persist a native Office project using this same PDO transaction.
            $projectId=$createProject($this->db,$opportunity);
            if (!is_int($projectId) || $projectId<1 || !$this->db->inTransaction()) {
                throw new DomainException('Native project creation failed');
            }
            $verify=$this->db->prepare('SELECT id FROM office_projects WHERE id=?');
            $verify->execute([$projectId]);
            if ((int)$verify->fetchColumn()!==$projectId) {
                throw new DomainException('Native project was not persisted');
            }
            if (getenv('OFFICE_CRM_DEAL_MULTI_BUILDINGS_SCHEMA_VERIFIED')==='enabled') {
                require_once dirname(__DIR__).'/Buildings/OfficeDealProjectBuildingTransfer.php';
                (new \Brebo\Office\Buildings\OfficeDealProjectBuildingTransfer($this->db))->transfer($opportunityId,$projectId);
            }
            if (
                getenv('OFFICE_TEST_REPORT_STUDIO_ENABLED') === 'enabled'
                && getenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED') === 'enabled'
            ) {
                require_once dirname(__DIR__)
                    .'/Documents/OfficeReportProjectTransfer.php';

                (new \Brebo\Office\Documents\OfficeReportProjectTransfer(
                    $this->db
                ))->transfer($opportunityId,$projectId);
            }
            $save=$this->db->prepare('INSERT INTO office_crm_direct_project_transfers (opportunity_id,project_id,relation_id) VALUES (?,?,?)');
            $save->execute([$opportunityId,$projectId,(int)$opportunity['relation_id']]);
            require_once __DIR__.'/OfficeOrderNumbers.php';
            OfficeOrderNumbers::reserve($this->db,'direct_project_id',$projectId);
            if (getenv('OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED') === 'enabled') {
                require_once dirname(__DIR__).'/Project/OfficeProjectContractRepository.php';
                $contracts = new \Brebo\Office\Project\OfficeProjectContractRepository($this->db);
                $reference = OfficeOrderNumbers::directAward($this->db, $projectId);
                if ($reference === null) {
                    throw new DomainException('Gunningsnummer ontbreekt.');
                }
                $contracts->createAccepted($projectId, $reference, (int)$proof['contract_amount_ex_vat_cents']);
            }
            $this->db->commit();
            return $projectId;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
