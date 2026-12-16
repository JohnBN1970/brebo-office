<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use DomainException;
use PDO;

/**
 * Read-only contract basis for a transferred project.
 * The accepted amount is authoritative; draft and Deal forecast amounts are not.
 * More/less work is intentionally excluded until a verified change-order ledger exists.
 */
final class OfficeProjectContractPriceReader
{
    public function __construct(private PDO $db) {}

    public function read(int $projectId): ?array
    {
        if ($projectId < 1) throw new DomainException('Ongeldig project.');
        $q=$this->db->prepare("SELECT a.opportunity_id,a.quotation_id,a.contract_amount_ex_vat_cents,
                a.accepted_at,a.evidence_reference,d.project_id,b.quotation_version,
                issued.document_sha256 AS issued_sha256,delivered.document_sha256 AS delivered_sha256,
                v.snapshot_json,v.snapshot_sha256
            FROM office_calc_crm_drafts d
            JOIN office_quotation_budget_bindings b ON b.draft_id=d.id
                AND b.opportunity_id=d.opportunity_id
            JOIN office_commercial_acceptances a ON a.opportunity_id=b.opportunity_id
                AND a.quotation_id=b.quotation_id AND a.acceptance_kind='quotation'
                AND a.evidence_reference=CONCAT('quotation-',b.quotation_id,'-v',b.quotation_version,'-',b.cost_sha256)
                AND a.idempotency_key=SHA2(a.evidence_reference,256)
            JOIN office_quotation_versions v ON v.quotation_id=b.quotation_id AND v.version=b.quotation_version
            JOIN office_documents proof ON proof.id=a.evidence_document_id AND proof.lifecycle_status='active'
            JOIN office_document_originals original ON original.id=proof.original_id AND original.byte_size>0
            JOIN office_issued_quotation_documents issued ON issued.quotation_id=b.quotation_id
                AND issued.quotation_version=b.quotation_version
            JOIN office_issued_quotation_deliveries delivered ON delivered.quotation_id=issued.quotation_id
                AND delivered.quotation_version=issued.quotation_version
                AND delivered.document_sha256=issued.document_sha256
            WHERE d.project_id=?
            ORDER BY a.accepted_at DESC");
        $q->execute([$projectId]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return null;
        $unique=[];
        foreach ($rows as $row) {
            $key=(string)$row['opportunity_id'].':'.(string)$row['quotation_id'].':'.(string)$row['evidence_reference'];
            $unique[$key]=$row;
        }
        if (count($unique)!==1) throw new DomainException('Meerdere contractbases voor project; handmatige controle vereist.');
        $row=reset($unique);
        $snapshotJson=(string)$row['snapshot_json'];
        if (!hash_equals((string)$row['snapshot_sha256'],hash('sha256',$snapshotJson))
            || !hash_equals((string)$row['issued_sha256'],(string)$row['delivered_sha256'])) {
            throw new DomainException('Contractdocument of offertesnapshot komt niet overeen.');
        }
        $snapshot=json_decode($snapshotJson,true);
        if (!is_array($snapshot) || !array_key_exists('amount_ex_vat_cents',$snapshot)
            || (string)$snapshot['amount_ex_vat_cents']!==(string)$row['contract_amount_ex_vat_cents']) {
            throw new DomainException('Contractprijs wijkt af van geaccepteerde offerteversie.');
        }
        $amount=(string)$row['contract_amount_ex_vat_cents'];
        if (!preg_match('/^(?:0|[1-9][0-9]{0,13})$/D',$amount)) throw new DomainException('Ongeldige contractprijs.');
        return [
            'project_id'=>$projectId,
            'deal_id'=>(int)$row['opportunity_id'],
            'quotation_id'=>(int)$row['quotation_id'],
            'quotation_version'=>(int)$row['quotation_version'],
            'contract_amount_ex_vat_cents'=>$amount,
            'accepted_at'=>(string)$row['accepted_at'],
            'acceptance_reference'=>(string)$row['evidence_reference'],
            'current_project_value_ex_vat_cents'=>null,
            'change_orders_verified'=>false
        ];
    }
}
