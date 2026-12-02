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
        return ['accepted_sale_cents'=>(int)$amount,'currency'=>$currency,'status'=>'accepted','crm_opportunity_id'=>(string)$dealId,'quotation_id'=>$quotationId,'quotation_version'=>$expectedVersion,'calculation_id'=>(int)$row['calculation_id'],'calculation_version'=>(int)$row['calculation_version'],'accepted_revision'=>$acceptanceReference];
    }
}
