<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use DomainException;
use PDO;

/**
 * Bridges an already-accepted Office mail transport receipt to the issued
 * quotation ledger. No SMTP call, send attempt or implicit resend occurs here.
 */
final class OfficeIssuedQuotationMailReceiptBridge
{
    public function __construct(private readonly PDO $db) {}

    /**
     * $verifyAttachment must independently attest that the stored outbound
     * message attached the exact document bytes identified by $documentSha256.
     * A transport reference alone does not prove which attachment was sent.
     */
    public function register(int $dealId,int $quotationId,int $version,int $mailDeliveryId,
        string $documentSha256,?callable $verifyAttachment=null): array
    {
        if (!$this->db->inTransaction() || $mailDeliveryId<1
            || !preg_match('/^[a-f0-9]{64}$/D',$documentSha256)) {
            throw new DomainException('Verified mail receipt transaction required');
        }
        $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT recipient,status,transport_reference
            FROM office_mail_outbound_deliveries WHERE id=?'.$lock);
        $q->execute([$mailDeliveryId]);
        $mail=$q->fetch(PDO::FETCH_ASSOC);
        if (!$mail || $mail['status']!=='accepted' || trim((string)$mail['transport_reference'])==='') {
            throw new DomainException('Accepted Office mail transport receipt required');
        }
        if ($verifyAttachment===null) {
            require_once __DIR__.'/OfficeIssuedQuotationStoredAttachmentVerifier.php';
            $verifyAttachment=static function(PDO $db,int $deliveryId,string $sha): bool {
                return (new OfficeIssuedQuotationStoredAttachmentVerifier($db))->verify($deliveryId,$sha);
            };
        }
        if ($verifyAttachment($this->db,$mailDeliveryId,$documentSha256)!==true) {
            throw new DomainException('Issued quotation attachment not verified in sent mail');
        }
        require_once __DIR__.'/OfficeIssuedQuotationDeliveryRegister.php';
        return (new OfficeIssuedQuotationDeliveryRegister($this->db))->record(
            $dealId,$quotationId,$version,$documentSha256,
            (string)$mail['recipient'],(string)$mail['transport_reference']
        );
    }
}
