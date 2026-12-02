<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use DomainException;
use PDO;

/**
 * Fail-closed verifier for a stored outbound attachment.
 * This is only usable once the actual gateway persists immutable attachment
 * bytes (or an independently verified content hash) for each delivery.
 */
final class OfficeIssuedQuotationStoredAttachmentVerifier
{
    public function __construct(private readonly PDO $db) {}

    public function verify(int $mailDeliveryId,string $expectedSha256): bool
    {
        if ($mailDeliveryId<1 || !preg_match('/^[a-f0-9]{64}$/D',$expectedSha256)) {
            throw new DomainException('Invalid attachment verification identity');
        }
        // The current Office outbound mail ledger contains only subject/body
        // hashes and transport status. It has no attachment identity or bytes.
        // Never substitute a body hash or an unverified client-supplied digest.
        return false;
    }
}
