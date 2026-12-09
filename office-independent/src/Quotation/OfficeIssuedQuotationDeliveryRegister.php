<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use DomainException;
use PDO;

/**
 * Records confirmed transport acceptance, never an attempted send.
 * Caller verifies the transport receipt and owns authorization/transaction.
 */
final class OfficeIssuedQuotationDeliveryRegister
{
    public function __construct(private readonly PDO $db) {}

    public function record(int $dealId,int $quotationId,int $version,string $documentSha256,
        string $recipient,string $transportReference): array
    {
        if (!$this->db->inTransaction() || !filter_var($recipient,FILTER_VALIDATE_EMAIL)
            || trim($transportReference)==='' || !preg_match('/^[a-f0-9]{64}$/D',$documentSha256)) {
            throw new DomainException('Confirmed quotation delivery transaction required');
        }
        require_once __DIR__.'/OfficeIssuedQuotationReader.php';
        $issued=(new OfficeIssuedQuotationReader($this->db))->read($dealId,$quotationId,$version);
        $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT document_sha256,snapshot_sha256,quotation_number
            FROM office_issued_quotation_documents WHERE quotation_id=? AND quotation_version=?'.$lock);
        $q->execute([$quotationId,$version]);
        $document=$q->fetch(PDO::FETCH_ASSOC);
        if (!$document || !hash_equals((string)$document['document_sha256'],$documentSha256)
            || !hash_equals((string)$document['snapshot_sha256'],(string)$issued['snapshot_sha256'])
            || $document['quotation_number']!==$issued['number']) {
            throw new DomainException('Confirmed delivery requires exact issued document');
        }
        $q=$this->db->prepare('SELECT recipient,transport_reference,document_sha256
            FROM office_issued_quotation_deliveries WHERE quotation_id=? AND quotation_version=?'.$lock);
        $q->execute([$quotationId,$version]);
        $existing=$q->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ($existing['recipient']!==$recipient || $existing['transport_reference']!==$transportReference
                || !hash_equals((string)$existing['document_sha256'],$documentSha256)) {
                throw new DomainException('Quotation delivery already recorded differently');
            }
        } else {
            $insert=$this->db->prepare('INSERT INTO office_issued_quotation_deliveries
                (quotation_id,quotation_version,document_sha256,recipient,transport_reference)
                VALUES (?,?,?,?,?)');
            $insert->execute([$quotationId,$version,$documentSha256,$recipient,$transportReference]);
        }
        return ['quotation_id'=>$quotationId,'quotation_version'=>$version,
            'document_sha256'=>$documentSha256,'recipient'=>$recipient,
            'transport_reference'=>$transportReference];
    }
}
