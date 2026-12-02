<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

final class OfficeDealQuotationAcceptanceContext
{
    public function __construct(private \PDO $db) {}
    public function resolve(int $dealId,int $quotationId,int $expectedVersion,string $acceptanceReference): array
    {
        if (!$this->db->inTransaction() || min($dealId,$quotationId,$expectedVersion)<1 || trim($acceptanceReference)==='') {
            throw new \DomainException('Verified acceptance transaction required');
        }
        $lock=$this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
        $q=$this->db->prepare("SELECT id,opportunity_id,calculation_id,calculation_version,version,status,currency,amount_ex_vat_cents FROM office_quotations WHERE id=? AND opportunity_id=?".$lock);
        $q->execute([$quotationId,$dealId]);
        $row=$q->fetch(\PDO::FETCH_ASSOC);
        if (!$row || $row['status']!=='accepted' || (int)$row['version']!==$expectedVersion || (int)$row['calculation_id']<1 || (int)$row['calculation_version']<1) {
            throw new \DomainException('Exact accepted quotation unavailable');
        }
        // Require the immutable registered quotation version before any project transfer.
        require_once __DIR__.'/OfficeIssuedQuotationReader.php';
        $issued=(new OfficeIssuedQuotationReader($this->db))->read($dealId,$quotationId,$expectedVersion);
        if ((int)$issued['calculation_version'] !== (int)$row['calculation_version']) {
            throw new \DomainException('Issued quotation calculation version mismatch');
        }
        $amount=(string)($row['amount_ex_vat_cents']??'');
        $currency=(string)($row['currency']??'');
        if (!preg_match('/^(0|[1-9][0-9]{0,13})$/D',$amount) || !preg_match('/^[A-Z]{3}$/D',$currency)) {
            throw new \DomainException('Accepted commercial amount unavailable');
        }
        // Fail closed if commercial values differ from the issued, immutable snapshot.
        $snapshot=$issued['snapshot'];
        $issuedAmount=$snapshot['amount_ex_vat_cents']??null;
        $issuedCurrency=$snapshot['currency']??null;
        if ((!is_int($issuedAmount) && !is_string($issuedAmount))
            || !preg_match('/^(0|[1-9][0-9]{0,13})$/D',(string)$issuedAmount)
            || !is_string($issuedCurrency)
            || !hash_equals($currency,$issuedCurrency)
            || (string)$issuedAmount!==$amount) {
            throw new \DomainException('Accepted commercial values do not match issued quotation');
        }
        // Verify the persisted customer acceptance against the exact issued PDF
        // and its confirmed transport delivery. A caller-provided reference alone
        // is not acceptance evidence.
        $evidence=$this->db->prepare("SELECT a.evidence_reference,a.contract_amount_ex_vat_cents,
                a.idempotency_key,b.cost_sha256,o.sha256 AS evidence_sha256,
                d.document_sha256,l.document_sha256 AS delivered_sha256
            FROM office_commercial_acceptances a
            JOIN office_issued_quotation_documents d
              ON d.quotation_id=a.quotation_id AND d.quotation_version=?
            JOIN office_issued_quotation_deliveries l
              ON l.quotation_id=d.quotation_id AND l.quotation_version=d.quotation_version
            JOIN office_quotation_budget_bindings b ON b.quotation_id=d.quotation_id
              AND b.quotation_version=d.quotation_version AND b.opportunity_id=a.opportunity_id
              AND b.calculation_version=?
            JOIN office_documents proof ON proof.id=a.evidence_document_id AND proof.lifecycle_status='active'
            JOIN office_document_originals o ON o.id=proof.original_id AND o.byte_size>0
            WHERE a.opportunity_id=? AND a.quotation_id=?
              AND a.acceptance_kind='quotation'".$lock);
        $evidence->execute([$expectedVersion,(int)$row['calculation_version'],$dealId,$quotationId]);
        $proofs=$evidence->fetchAll(\PDO::FETCH_ASSOC);
        if (count($proofs)!==1 || !is_string($proofs[0]['evidence_reference'])
            || !preg_match('/^[a-f0-9]{64}$/D',(string)$proofs[0]['evidence_sha256'])
            || !preg_match('/^[a-f0-9]{64}$/D',(string)$proofs[0]['cost_sha256'])
            || !hash_equals(hash('sha256','quotation-'.$quotationId.'-v'.$expectedVersion.'-'.$proofs[0]['cost_sha256']),(string)$proofs[0]['idempotency_key'])
            || !hash_equals($acceptanceReference,$proofs[0]['evidence_reference'])
            || (string)$proofs[0]['contract_amount_ex_vat_cents']!==$amount
            || !hash_equals((string)$proofs[0]['document_sha256'],(string)$proofs[0]['delivered_sha256'])) {
            throw new \DomainException('Exact issued quotation acceptance evidence unavailable');
        }
        return ['accepted_sale_cents'=>(int)$amount,'currency'=>$currency,'status'=>'accepted','crm_opportunity_id'=>(string)$dealId,'quotation_id'=>$quotationId,'quotation_version'=>$expectedVersion,'calculation_id'=>(int)$row['calculation_id'],'calculation_version'=>(int)$row['calculation_version'],'accepted_revision'=>$acceptanceReference];
    }
}
