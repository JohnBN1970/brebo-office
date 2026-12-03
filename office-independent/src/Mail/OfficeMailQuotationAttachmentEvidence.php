<?php
declare(strict_types=1);
namespace Brebo\Office\Mail;

use DomainException;
use PDO;

/**
 * Persist evidence of the exact PDF payload handed to an accepted transport.
 * This is transport-acceptance evidence, NOT proof of recipient delivery.
 * Caller must provide server-side immutable bytes and own the transaction.
 */
final class OfficeMailQuotationAttachmentEvidence
{
    public function __construct(private readonly PDO $db) {}

    public function record(int $mailDeliveryId,string $pdfBytes,string $expectedSha256): array
    {
        if (!$this->db->inTransaction() || $mailDeliveryId<1
            || !preg_match('/^[a-f0-9]{64}$/D',$expectedSha256)
            || !str_starts_with($pdfBytes,'%PDF-')
            || !hash_equals(hash('sha256',$pdfBytes),$expectedSha256)) {
            throw new DomainException('Verified quotation PDF evidence transaction required');
        }
        $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT status,transport_reference FROM office_mail_outbound_deliveries WHERE id=?'.$lock);
        $q->execute([$mailDeliveryId]);
        $mail=$q->fetch(PDO::FETCH_ASSOC);
        if (!$mail || $mail['status']!=='accepted' || trim((string)$mail['transport_reference'])==='') {
            throw new DomainException('Accepted mail transport required for PDF evidence');
        }
        $q=$this->db->prepare('SELECT document_sha256,transport_reference FROM office_mail_quotation_attachment_evidence WHERE mail_delivery_id=?'.$lock);
        $q->execute([$mailDeliveryId]);
        $existing=$q->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if (!hash_equals((string)$existing['document_sha256'],$expectedSha256)
                || !hash_equals((string)$existing['transport_reference'],(string)$mail['transport_reference'])) {
                throw new DomainException('Conflicting quotation attachment evidence');
            }
        } else {
            $q=$this->db->prepare('INSERT INTO office_mail_quotation_attachment_evidence (mail_delivery_id,document_sha256,transport_reference) VALUES (?,?,?)');
            $q->execute([$mailDeliveryId,$expectedSha256,$mail['transport_reference']]);
        }
        return ['mail_delivery_id'=>$mailDeliveryId,'document_sha256'=>$expectedSha256,
            'transport_reference'=>$mail['transport_reference']];
    }

    public function matches(int $mailDeliveryId,string $sha256): bool
    {
        if ($mailDeliveryId<1 || !preg_match('/^[a-f0-9]{64}$/D',$sha256)) return false;
        $q=$this->db->prepare("SELECT e.document_sha256,e.transport_reference,m.transport_reference AS mail_reference
            FROM office_mail_quotation_attachment_evidence e
            JOIN office_mail_outbound_deliveries m ON m.id=e.mail_delivery_id
            AND m.status='accepted'
            WHERE e.mail_delivery_id=?");
        $q->execute([$mailDeliveryId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return $row!==false && is_string($row['mail_reference']) && $row['mail_reference']!==''
            && hash_equals($row['mail_reference'],(string)$row['transport_reference'])
            && hash_equals((string)$row['document_sha256'],$sha256);
    }
}
