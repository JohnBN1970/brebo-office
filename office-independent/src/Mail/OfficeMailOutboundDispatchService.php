<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Controlled delivery orchestrator. Does not instantiate or configure Postfix.
 * Transport callback is injected server-side and must never come from request data.
 */
final class OfficeMailOutboundDispatchService {
  public function __construct(
    private readonly PDO $db,
    private readonly OfficeMailOutboundDeliveryRepository $ledger
  ) {}

  /**
   * @param callable(array):string $transportSend
   * @return array{delivery_id:int,status:string,reference:string}
   */
  public function dispatch(
    string $operatorId,
    int $mailboxId,
    string $recipient,
    string $subject,
    string $body,
    string $idempotencyKey,
    callable $transportSend,
    ?array $quotationPdf = null
  ): array {
    $preflight = OfficeMailSendPreflight::check(
      $this->db, $operatorId, $mailboxId, $recipient, $subject, $body
    );
    // The outgoing flag is checked again immediately before transport invocation.
    $draft = OfficeMailOutgoingPolicy::validateDraft($recipient, $subject, $body);
    // Fail before reserving a delivery when the feature has been disabled.
    // A reserved record must represent a real transport attempt or an uncertain outcome.
    if (!OfficeMailOutgoingPolicy::enabled()) {
      throw new RuntimeException('Uitgaande Office e-mail staat uit.');
    }
    if ($quotationPdf !== null) {
      // Every issued-quotation attachment must match the immutable registered
      // document before reserving a mail delivery or invoking the transport.
      foreach (['deal_id','quotation_id','quotation_version','bytes'] as $field) {
        if (!array_key_exists($field,$quotationPdf)) {
          throw new RuntimeException('Issued quotation identity required for PDF dispatch');
        }
      }
      foreach (['deal_id','quotation_id','quotation_version'] as $field) {
        if (!is_int($quotationPdf[$field]) || $quotationPdf[$field]<1) {
          throw new RuntimeException('Invalid issued quotation identity');
        }
      }
      if (!is_string($quotationPdf['bytes'])) {
        throw new RuntimeException('Invalid issued quotation PDF bytes');
      }
      require_once dirname(__DIR__).'/Quotation/OfficeIssuedQuotationOutputSource.php';
      $verified=(new \Brebo\Office\Quotation\OfficeIssuedQuotationOutputSource($this->db))
        ->registeredPdfForDispatch($quotationPdf['deal_id'],$quotationPdf['quotation_id'],
          $quotationPdf['quotation_version'],$quotationPdf['bytes']);
      if (isset($quotationPdf['sha256']) && !hash_equals($verified['sha256'],(string)$quotationPdf['sha256'])) {
        throw new RuntimeException('Issued quotation PDF digest mismatch');
      }
      if (isset($quotationPdf['filename']) && !hash_equals($verified['filename'],(string)$quotationPdf['filename'])) {
        throw new RuntimeException('Issued quotation PDF filename mismatch');
      }
      $quotationIdentity=[$quotationPdf['deal_id'],$quotationPdf['quotation_id'],$quotationPdf['quotation_version']];
      $quotationPdf=$verified;
    }
    if ($quotationPdf !== null && $this->db->inTransaction()) {
      throw new RuntimeException('Quotation PDF evidence requires its own transaction');
    }
    $deliveryId = $this->ledger->reserve($idempotencyKey, $mailboxId, $operatorId, $draft);
    try {
      if (!OfficeMailOutgoingPolicy::enabled()) {
        throw new RuntimeException('Uitgaande Office e-mail staat uit.');
      }
      if ($quotationPdf !== null) {
        if (!isset($quotationPdf['bytes'],$quotationPdf['filename'],$quotationPdf['sha256'])
            || !is_string($quotationPdf['bytes']) || !is_string($quotationPdf['filename'])
            || !is_string($quotationPdf['sha256'])
            || !preg_match('/^[a-f0-9]{64}$/D',$quotationPdf['sha256'])
            || !hash_equals(hash('sha256',$quotationPdf['bytes']),$quotationPdf['sha256'])) {
          throw new RuntimeException('Invalid issued quotation PDF attachment');
        }
      }
      $payload = [
        'from'=>$preflight['from'],
        'to'=>$preflight['to'],
        'subject'=>$preflight['subject'],
        'text'=>$preflight['text'],
      ];
      if ($quotationPdf !== null) $payload['quotation_pdf']=$quotationPdf;
      $reference = $transportSend($payload);
      if (!is_string($reference) || $reference === '') {
        throw new RuntimeException('Transport gaf geen verzendbevestiging.');
      }
      $this->ledger->markAccepted($deliveryId, $reference);
      if ($quotationPdf !== null) {
        // Never claim a verified PDF delivery without durable attachment evidence.
        // The mail transport may already have accepted the message at this point.
        require_once __DIR__.'/OfficeMailQuotationAttachmentEvidence.php';
        $this->db->beginTransaction();
        try {
          (new OfficeMailQuotationAttachmentEvidence($this->db))->record(
            $deliveryId,$quotationPdf['bytes'],$quotationPdf['sha256']
          );
          require_once dirname(__DIR__).'/Quotation/OfficeIssuedQuotationMailReceiptBridge.php';
          (new \Brebo\Office\Quotation\OfficeIssuedQuotationMailReceiptBridge($this->db))->register(
            $quotationIdentity[0],$quotationIdentity[1],$quotationIdentity[2],$deliveryId,$quotationPdf['sha256']
          );
          $this->db->commit();
        } catch (Throwable $e) {
          if ($this->db->inTransaction()) $this->db->rollBack();
          throw $e;
        }
      }
      return ['delivery_id'=>$deliveryId, 'status'=>'accepted', 'reference'=>$reference];
    } catch (Throwable $e) {
      // Once transport has accepted a message, never overwrite that receipt
      // with unknown if subsequent attachment-evidence persistence fails.
      if (!isset($reference) || !is_string($reference) || $reference==='') {
        try {
          $this->ledger->markUnknown($deliveryId);
        } catch (Throwable $ledgerError) {
          error_log('office_mail_outbound_unknown_status_failed: '.$ledgerError::class);
        }
      }
      throw $e;
    }
  }
}
