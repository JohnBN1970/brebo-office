<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use DomainException;
use PDO;

/**
 * Persist the output document's immutable identity before any distribution.
 * Caller owns authorization, rendering, file storage and the transaction.
 * A receipt proves generation, not delivery to the customer.
 */
final class OfficeIssuedQuotationDocumentRegister
{
    public function __construct(private readonly PDO $db) {}

    public function record(int $dealId,int $quotationId,int $version,string $documentReference,string $documentSha256): array
    {
        if (!$this->db->inTransaction() || trim($documentReference)===''
            || !preg_match('/^[a-f0-9]{64}$/D',$documentSha256)) {
            throw new DomainException('Verified issued document transaction required');
        }
        require_once __DIR__.'/OfficeIssuedQuotationReader.php';
        $issued=(new OfficeIssuedQuotationReader($this->db))->read($dealId,$quotationId,$version);
        $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT document_reference,document_sha256,snapshot_sha256,quotation_number
            FROM office_issued_quotation_documents WHERE quotation_id=? AND quotation_version=?'.$lock);
        $q->execute([$quotationId,$version]);
        $existing=$q->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ($existing['document_reference']!==$documentReference
                || !hash_equals((string)$existing['document_sha256'],$documentSha256)
                || !hash_equals((string)$existing['snapshot_sha256'],(string)$issued['snapshot_sha256'])
                || $existing['quotation_number']!==$issued['number']) {
                throw new DomainException('Issued document identity already registered differently');
            }
        } else {
            $insert=$this->db->prepare('INSERT INTO office_issued_quotation_documents
                (quotation_id,quotation_version,quotation_number,snapshot_sha256,document_reference,document_sha256)
                VALUES (?,?,?,?,?,?)');
            $insert->execute([$quotationId,$version,$issued['number'],$issued['snapshot_sha256'],$documentReference,$documentSha256]);
        }
        return ['quotation_id'=>$quotationId,'quotation_version'=>$version,
            'number'=>$issued['number'],'snapshot_sha256'=>$issued['snapshot_sha256'],
            'document_reference'=>$documentReference,'document_sha256'=>$documentSha256];
    }
}
