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
     * Only a previously registered immutable PDF may enter the mail route.
     * This does not send mail: the caller must pass this payload to the
     * existing dispatch service and register its confirmed receipt.
     */
    public function registeredPdfForDispatch(int $dealId,int $quotationId,int $version,string $pdfBytes): array
    {
        $source=$this->read($dealId,$quotationId,$version);
        if (!str_starts_with($pdfBytes,'%PDF-')) {
            throw new DomainException('Issued quotation attachment must be a PDF');
        }
        $sha=hash('sha256',$pdfBytes);
        $q=$this->db->prepare('SELECT quotation_number,snapshot_sha256,document_sha256
            FROM office_issued_quotation_documents WHERE quotation_id=? AND quotation_version=?');
        $q->execute([$quotationId,$version]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1
            || !hash_equals((string)$rows[0]['quotation_number'],(string)$source['document_number'])
            || !hash_equals((string)$rows[0]['snapshot_sha256'],(string)$source['snapshot_sha256'])
            || !hash_equals((string)$rows[0]['document_sha256'],$sha)) {
            throw new DomainException('PDF does not match the registered issued quotation');
        }
        return ['bytes'=>$pdfBytes,'filename'=>$source['document_number'].'.pdf','sha256'=>$sha];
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
