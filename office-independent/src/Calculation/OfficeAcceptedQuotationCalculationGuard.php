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
        $calculationVersion=$acceptance['calculation_version']??null;
        if (!is_int($calculationVersion)||$calculationVersion<1) {
            throw new \DomainException('Exact calculation version required');
        }
        $lock=$this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        $q=$this->db->prepare("SELECT opportunity_id,calculation_id,calculation_version,version,status FROM office_quotations WHERE id=?".$lock);
        $q->execute([$quotationId]);
        $row=$q->fetch(\PDO::FETCH_ASSOC);
        if (!$row || $row['status']!=='accepted'
            || (string)$row['opportunity_id']!==(string)$acceptance['crm_opportunity_id']
            || (string)$row['calculation_id']!==(string)$acceptance['calculation_id']
            || (string)$row['calculation_version']!==(string)$calculationVersion
            || (int)$row['version']!==$quotationVersion) {
            throw new \DomainException('Accepted quotation does not match calculation version');
        }
        $version=$this->db->prepare('SELECT v.id FROM office_order_quotation_numbers n
            JOIN office_order_number_series s ON s.id=n.series_id
            JOIN calculations c ON c.office_calculation_id=s.calculation_id
            JOIN calculation_versions v ON v.calculation_id=c.id AND v.version_no=n.calculation_version
            WHERE n.quotation_id=? AND n.quotation_version=? AND s.calculation_id=? AND n.calculation_version=?'.$lock);
        $version->execute([$quotationId,$quotationVersion,$acceptance['calculation_id'],$calculationVersion]);
        if (count($version->fetchAll(\PDO::FETCH_COLUMN))!==1) {
            throw new \DomainException('Canonical calculation version not found');
        }
    }
}
