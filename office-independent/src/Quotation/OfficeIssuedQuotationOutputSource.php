<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use DomainException;
use PDO;

/**
 * Canonical input for the existing Outputgenerator.
 * Never re-read mutable quotation sections after the O-number was issued.
 * Rendering, document persistence and distribution remain separate services.
 */
final class OfficeIssuedQuotationOutputSource
{
    public function __construct(private readonly PDO $db) {}

    public function read(int $dealId, int $quotationId, int $version): array
    {
        require_once __DIR__.'/OfficeIssuedQuotationReader.php';
        $issued=(new OfficeIssuedQuotationReader($this->db))->read($dealId,$quotationId,$version);
        $snapshot=$issued['snapshot'];
        if (!is_array($snapshot)) {
            throw new DomainException('Issued quotation snapshot unavailable');
        }
        return [
            'document_family'=>'quotation',
            'document_number'=>$issued['number'],
            'source_type'=>'issued_quotation',
            'deal_id'=>$dealId,
            'quotation_id'=>$issued['quotation_id'],
            'quotation_version'=>$issued['quotation_version'],
            'calculation_version'=>$issued['calculation_version'],
            'snapshot_sha256'=>$issued['snapshot_sha256'],
            'snapshot'=>$snapshot,
        ];
    }

    /**
     * Adapter for an existing renderer; caller owns authorization, approved
     * layout, output-file storage, actual dispatch and audit persistence.
     */
    public function render(int $dealId,int $quotationId,int $version,callable $renderer): mixed
    {
        $source=$this->read($dealId,$quotationId,$version);
        return $renderer($source);
    }
}
