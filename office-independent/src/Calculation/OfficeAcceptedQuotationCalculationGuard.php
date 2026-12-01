<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

final class OfficeAcceptedQuotationCalculationGuard
{
    public function __construct(private readonly \PDO $db) {}

    public function assertMatches(array $acceptance): void
    {
        if (!$this->db->inTransaction()) throw new \DomainException('Quotation verification requires transaction');
        $quotationId=$acceptance['quotation_id']??null;
        $quotationVersion=$acceptance['quotation_version']??null;
        if (!is_int($quotationId)||$quotationId<1||!is_int($quotationVersion)||$quotationVersion<1) {
            throw new \DomainException('Exact accepted quotation identity required');
        }
        $q=$this->db->prepare("SELECT opportunity_id,calculation_id,calculation_version,version,status FROM office_quotations WHERE id=? FOR UPDATE");
        $q->execute([$quotationId]);
        $row=$q->fetch(\PDO::FETCH_ASSOC);
        if (!$row || $row['status']!=='accepted'
            || (string)$row['opportunity_id']!==(string)$acceptance['crm_opportunity_id']
            || (string)$row['calculation_id']!==(string)$acceptance['calculation_id']
            || (string)$row['calculation_version']!==(string)$acceptance['accepted_revision']
            || (int)$row['version']!==$quotationVersion) {
            throw new \DomainException('Accepted quotation does not match calculation version');
        }
    }
}
