<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

final class OfficeDealQuotationTransfer
{
    public function __construct(private readonly \PDO $db) {}

    // Caller owns authorization, evidence verification and transaction.
    // The existing transfer verifier must attest the persisted acceptance and source lines.
    public function transfer(int $dealId,int $quotationId,int $quotationVersion,string $acceptanceReference,array $lines,callable $createProject,callable $verifyCrmAcceptance): array
    {
        if (!$this->db->inTransaction()
            || getenv('OFFICE_CRM_DEAL_MULTI_CALC_SCHEMA_VERIFIED')!=='enabled'
            || getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled') {
            throw new \DomainException('Verified quotation transfer transaction required');
        }
        $lock=$this->db->prepare('SELECT id,title,stage,status FROM office_crm_opportunities WHERE id=? FOR UPDATE');
        $lock->execute([$dealId]);
        $deal=$lock->fetch(\PDO::FETCH_ASSOC);
        if (!$deal || $deal['stage']!=='won' || !in_array($deal['status'],['won','closed'],true)) throw new \DomainException('Deal not awarded');
        require_once __DIR__.'/OfficeDealQuotationAcceptanceContext.php';
        require_once dirname(__DIR__).'/Calculation/OfficeCalcCrmTransferService.php';
        $context=(new OfficeDealQuotationAcceptanceContext($this->db))->resolve($dealId,$quotationId,$quotationVersion,$acceptanceReference);
        require_once __DIR__.'/OfficeIssuedQuotationCosts.php';
        $storedLines=OfficeIssuedQuotationCosts::read($this->db,$dealId,$quotationId,$quotationVersion);
        if ($lines!==$storedLines) throw new \DomainException('Werkbegroting wijkt af van de vastgestelde kostengrondslag.');
        return (new \Brebo\Office\Calculation\OfficeCalcCrmTransferService($this->db))->transferInTransaction($context,$storedLines,static function(\PDO $db,array $acceptance) use ($createProject,$deal): int {
            return $createProject($db,$deal);
        },$verifyCrmAcceptance);
    }
}
