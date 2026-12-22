<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use Brebo\MailGateway\Contract\SmtpTransportInterface;
use RuntimeException;

/**
 * Connect Office outbound dispatch to the existing gateway transport.
 * Transport construction/configuration remains with the server bootstrap.
 * This adapter never modifies the local gateway implementation.
 */
final class OfficeMailPostfixTransportAdapter {
  public function __construct(private readonly SmtpTransportInterface $transport) {}

  /** @param array<string,mixed> $message */
  public function send(array $message): string {
    if (!OfficeMailOutgoingPolicy::enabled()) {
      throw new RuntimeException('Office uitgaande e-mail is uitgeschakeld.');
    }
    $health = $this->transport->health();
    if (($health['available'] ?? false) !== true) {
      throw new RuntimeException('Postfix transport is niet beschikbaar.');
    }
    foreach (['from','to','subject','text'] as $field) {
      if (!isset($message[$field]) || !is_string($message[$field])) {
        throw new RuntimeException('Ongeldig uitgaand bericht.');
      }
    }
    $draft = OfficeMailOutgoingPolicy::validateDraft(
      $message['to'], $message['subject'], $message['text']
    );
    if (!filter_var($message['from'], FILTER_VALIDATE_EMAIL) ||
        preg_match('/[\r\n\x00-\x1F\x7F]/', $message['from'])) {
      throw new RuntimeException('Ongeldig afzendadres.');
    }
    $payload = [
      'from'=>$message['from'],
      'to'=>$draft['recipient'],
      'subject'=>$draft['subject'],
      'text'=>$draft['body'],
    ];
    if(count(array_intersect(['quotation_pdf','report_pdf','forward_pdf'],array_keys($message))) > 1)
      throw new RuntimeException('Multiple PDF attachments not permitted');
    if(array_key_exists('report_pdf',$message)){
      require_once __DIR__.'/OfficeMailIssuedBuildingReportSource.php';
      if(!OfficeMailIssuedBuildingReportSource::enabled())throw new RuntimeException('Report PDF dispatch disabled');
    }
    $attachmentKey=array_key_first(array_intersect_key($message,array_flip(['quotation_pdf','report_pdf','forward_pdf']))) ?? 'quotation_pdf';
    if (array_key_exists($attachmentKey,$message)) {
      $pdf=$message[$attachmentKey];
      if (!is_array($pdf) || !isset($pdf['bytes'],$pdf['filename'],$pdf['sha256'])
          || !is_string($pdf['bytes']) || !is_string($pdf['filename'])
          || !is_string($pdf['sha256'])
          || !preg_match('/^[a-f0-9]{64}$/D',$pdf['sha256'])
          || !hash_equals(hash('sha256',$pdf['bytes']),$pdf['sha256'])) {
        throw new RuntimeException('Quotation PDF integrity verification failed');
      }
      $payload[$attachmentKey]=$pdf;
    }
    $reference = $this->transport->send($payload);
    if ($reference === '') throw new RuntimeException('Transportbevestiging ontbreekt.');
    return $reference;
  }
}
