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
        $q=$this->db->prepare("SELECT id,opportunity_id,calculation_id,calculation_version,version,status FROM office_quotations WHERE id=? AND opportunity_id=? FOR UPDATE");
        $q->execute([$quotationId,$dealId]);
        $row=$q->fetch(\PDO::FETCH_ASSOC);
        if (!$row || $row['status']!=='accepted' || (int)$row['version']!==$expectedVersion || (int)$row['calculation_id']<1 || (int)$row['calculation_version']<1) {
            throw new \DomainException('Exact accepted quotation unavailable');
        }
        return ['status'=>'accepted','crm_opportunity_id'=>(string)$dealId,'quotation_id'=>$quotationId,'quotation_version'=>$expectedVersion,'calculation_id'=>(int)$row['calculation_id'],'calculation_version'=>(int)$row['calculation_version'],'accepted_revision'=>$acceptanceReference];
    }
}
