<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use Brebo\Office\Crm\OfficeCrmNativeProjectAdapter;
use DomainException;
use PDO;

require_once __DIR__.'/OfficeQuotationTermSchedule.php';

final class OfficeIssuedQuotationProjectAcceptance
{
    public function __construct(private PDO $db) {}

    public function reviewAwardedRevision(int $actor,int $deal,int $quotation,int $version,int $revision): void
    {
        if (min($actor,$deal,$quotation,$version,$revision)<1) throw new DomainException('Ongeldige revisiecontrole.');
        require_once dirname(__DIR__).'/Calculation/OfficeCalcDealRevisionGuard.php';
        require_once __DIR__.'/OfficeIssuedQuotationReader.php';
        $query=$this->db->prepare('SELECT b.draft_id FROM office_quotation_budget_bindings b
            JOIN office_order_quotation_numbers n ON n.quotation_id=b.quotation_id AND n.quotation_version=b.quotation_version
            JOIN office_order_number_series s ON s.id=n.series_id
            JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id AND d.calculation_id=s.calculation_id
            WHERE b.opportunity_id=? AND b.quotation_id=? AND b.quotation_version=?');
        $query->execute([$deal,$quotation,$version]);
        $draft=(int)$query->fetchColumn();
        $rights=static function(PDO $db,int $reviewer,int $opportunity) use ($query,$draft,$deal,$quotation,$version): bool {
            if ($opportunity!==$deal) return false;
            $query->execute([$deal,$quotation,$version]);
            if ((int)$query->fetchColumn()!==$draft) return false;
            (new OfficeIssuedQuotationReader($db))->read($deal,$quotation,$version);
            $q=$db->prepare("SELECT 1 FROM office_calc_crm_drafts d JOIN office_operator_accounts a
                ON a.id=? AND a.active=1 AND a.can_edit_crm=1
                JOIN office_module_permissions g ON g.operator_id=a.id AND g.module='projects' AND g.permission='create'
                WHERE d.id=? AND (d.created_by=a.id OR EXISTS
                (SELECT 1 FROM office_calc_crm_draft_collaborators c WHERE c.draft_id=d.id AND c.operator_id=a.id))");
            $q->execute([$reviewer,$draft]);
            return $q->fetchColumn()!==false;
        };
        (new \Brebo\Office\Calculation\OfficeCalcDealRevisionGuard($this->db))->review($draft,$actor,$revision,$rights,true);
    }

    /** Award is explicitly recorded in CRM before accepting the source for transfer. */
    public function accept(int $actor,int $deal,int $quotation,int $version,int $document): array
    {
        if (min($actor,$deal,$quotation,$version,$document)<1 || $this->db->inTransaction()) throw new DomainException('Ongeldige acceptatie.');
        require_once __DIR__.'/OfficeDealQuotationTransfer.php';
        require_once __DIR__.'/OfficeIssuedQuotationCosts.php';
        require_once __DIR__.'/OfficeIssuedQuotationReader.php';
        require_once dirname(__DIR__).'/Crm/OfficeCrmNativeProjectAdapter.php';
        // Verify the independently deployed Finance schema before changing Deal,
        // quotation, project or work-budget records. A flag alone is insufficient.
        if (getenv('OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED') === 'enabled') {
            try {
                $this->db->query('SELECT id,office_project_id,contract_number,client_name,contract_amount,currency,status,signed_at,created_at FROM office_project_contracts LIMIT 0');
            } catch (\PDOException $error) {
                throw new DomainException('Financieel contractschema ontbreekt of wijkt af; projectoverdracht geblokkeerd.',0,$error);
            }
        }
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare("SELECT relation_id FROM office_crm_opportunities WHERE id=? AND stage='won' AND status IN ('closed','won') FOR UPDATE");
            $q->execute([$deal]);
            $relation=$q->fetchColumn();
            if (!$relation) throw new DomainException('Gegunde Deal vereist.');
            $direct=$this->db->prepare('SELECT project_id FROM office_crm_direct_project_transfers WHERE opportunity_id=? FOR UPDATE');
            $direct->execute([$deal]);
            if ($direct->fetchColumn()!==false) throw new DomainException('Bestaande directe overdracht.');
            $issued=(new OfficeIssuedQuotationReader($this->db))->read($deal,$quotation,$version);
            // Reject before recording customer acceptance unless the exact issued PDF
            // has a matching confirmed Office-mail delivery for this immutable version.
            // Transport attachment verification is enforced when the delivery is registered.
            $sent=$this->db->prepare('SELECT i.document_sha256,i.snapshot_sha256,i.quotation_number,
                    d.document_sha256 AS delivered_sha256
                FROM office_issued_quotation_documents i
                JOIN office_issued_quotation_deliveries d
                  ON d.quotation_id=i.quotation_id AND d.quotation_version=i.quotation_version
                WHERE i.quotation_id=? AND i.quotation_version=? FOR UPDATE');
            $sent->execute([$quotation,$version]);
            $sentRows=$sent->fetchAll(PDO::FETCH_ASSOC);
            if (count($sentRows)!==1
                || !preg_match('/^[a-f0-9]{64}$/D',(string)$sentRows[0]['document_sha256'])
                || !hash_equals((string)$sentRows[0]['snapshot_sha256'],(string)$issued['snapshot_sha256'])
                || !hash_equals((string)$sentRows[0]['quotation_number'],(string)$issued['number'])
                || !hash_equals((string)$sentRows[0]['document_sha256'],(string)$sentRows[0]['delivered_sha256'])) {
                throw new DomainException('Exact verzonden offerte-PDF of documenthash ontbreekt.');
            }
            $snapshot=$issued['snapshot'];
            $schedule = $snapshot['term_schedule'] ?? [];
            OfficeQuotationTermSchedule::validate($schedule);
            if ($schedule && (getenv('OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED') !== 'enabled' || ($snapshot['currency'] ?? '') !== 'EUR')) {
                throw new DomainException('Termijnschema vereist een geverifieerd financieel projectcontract in EUR.');
            }
            $amount=$snapshot['amount_ex_vat_cents']??null;
            if ((!is_int($amount) && !is_string($amount)) || !preg_match('/^(0|[1-9][0-9]{0,13})$/D',(string)$amount)) throw new DomainException('Vastgesteld offertebedrag ontbreekt.');
            $q=$this->db->prepare("SELECT b.cost_sha256,d.id AS draft_id
                FROM office_quotations q JOIN office_quotation_budget_bindings b ON b.quotation_id=q.id AND b.quotation_version=? AND b.opportunity_id=q.opportunity_id
                JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=q.opportunity_id AND d.calculation_id=(SELECT s.calculation_id FROM office_order_quotation_numbers n JOIN office_order_number_series s ON s.id=n.series_id WHERE n.quotation_id=? AND n.quotation_version=?)
                JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1
                JOIN office_module_permissions g ON g.operator_id=a.id AND g.module='projects' AND g.permission='create'
                WHERE q.id=? AND q.opportunity_id=? AND q.relation_id=?
                AND (d.created_by=a.id OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=a.id)) FOR UPDATE");
            $q->execute([$version,$quotation,$version,$actor,$quotation,$deal,$relation]);
            $offer=$q->fetch(PDO::FETCH_ASSOC);
            if (!$offer) throw new DomainException('Exacte offerte of bevoegdheid ontbreekt.');
            $q=$this->db->prepare("SELECT p.id FROM office_documents p JOIN office_document_originals o ON o.id=p.original_id AND o.byte_size>0
                WHERE p.id=? AND p.lifecycle_status='active'
                AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=p.id AND c.context_type='organization' AND c.context_id=? AND c.relation_role IN ('contractual','correspondence'))
                AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=p.id AND (c.context_type<>'organization' OR c.context_id<>?))
                AND NOT EXISTS (SELECT 1 FROM office_issued_quotation_documents i WHERE i.document_sha256=o.sha256) FOR UPDATE");
            $q->execute([$document,(string)$relation,(string)$relation]);
            if (!$q->fetchColumn()) throw new DomainException('Klantbewijs uit het relatiedossier vereist.');
            $ref='quotation-'.$quotation.'-v'.$version.'-'.$offer['cost_sha256'];
            $q=$this->db->prepare("INSERT INTO office_commercial_acceptances(opportunity_id,quotation_id,acceptance_kind,evidence_document_id,evidence_reference,accepted_by_operator_id,accepted_at,contract_amount_ex_vat_cents,idempotency_key)
                VALUES(?,?,'quotation',?,?,?,CURRENT_TIMESTAMP,?,?)");
            $q->execute([$deal,$quotation,$document,$ref,$actor,(string)$amount,hash('sha256',$ref)]);
            $q=$this->db->prepare("UPDATE office_quotations SET status='accepted' WHERE id=? AND version=? AND status IN ('approved','sent')");
            $q->execute([$quotation,$version]);
            // The quotation header is mutable and may already point at a newer version.
            // Historical acceptance is recorded against the immutable version/evidence;
            // never rewrite the current header when accepting an older issued version.
            $lines=OfficeIssuedQuotationCosts::read($this->db,$deal,$quotation,$version);
            $result=(new OfficeDealQuotationTransfer($this->db))->transfer($deal,$quotation,$version,$ref,$lines,
                new OfficeCrmNativeProjectAdapter($actor,true),
                static function(PDO $db,array $context,array $actual) use ($deal,$quotation,$version,$ref): bool {
                    return hash_equals($ref,$context['accepted_revision']) && $actual===OfficeIssuedQuotationCosts::read($db,$deal,$quotation,$version);
                });
            $q=$this->db->prepare('UPDATE office_calc_crm_drafts SET project_id=? WHERE id=? AND project_id IS NULL');
            $q->execute([$result['project_id'],$offer['draft_id']]);
            if ($q->rowCount()!==1) throw new DomainException('Calculatie is al overgedragen.');
            // Finance contracts are an independently installed module. Only create
            // the draft contract when its schema is explicitly verified; otherwise
            // preserve the existing quotation-to-project acceptance workflow.
            if (getenv('OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED') === 'enabled') {
                // The accepted quotation is the contract source; never overwrite existing
                // Finance contracts or alter the locked cost budget.
                require_once dirname(__DIR__).'/Project/OfficeProjectContractRepository.php';
                $contractRepo=new \Brebo\Office\Project\OfficeProjectContractRepository($this->db);
                $existingContracts=$contractRepo->forProject((int)$result['project_id']);
                if ($existingContracts!==[]) {
                    throw new DomainException('Project heeft al een financieel contract; handmatige reconciliatie vereist.');
                }
                $cents=(string)$amount;
                $decimalAmount=sprintf('%s.%02d',substr(str_pad($cents,3,'0',STR_PAD_LEFT),0,-2),(int)substr(str_pad($cents,3,'0',STR_PAD_LEFT),-2));
                if (!preg_match('/^(0|[1-9][0-9]{0,12})\\.[0-9]{2}$/D',$decimalAmount)) {
                    throw new DomainException('Contractbedrag buiten financieel bereik.');
                }
                $contractId = $contractRepo->create((int)$result['project_id'],
                    null,null,$decimalAmount);
                if ($schedule) {
                    require_once dirname(__DIR__).'/Project/OfficeProjectTermRepository.php';
                    $terms = new \Brebo\Office\Project\OfficeProjectTermRepository($this->db);
                    $amounts = OfficeQuotationTermSchedule::amounts($schedule, (int)$amount);
                    foreach ($schedule as $index => $term) {
                        $terms->create($contractId, $index + 1, $term['description'], $amounts[$index], OfficeQuotationTermSchedule::percentage($term['basis_points']));
                    }
                }
            }
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
