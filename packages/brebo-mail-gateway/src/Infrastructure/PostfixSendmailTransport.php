<?php

declare(strict_types=1);

namespace Brebo\MailGateway\Infrastructure;

use Brebo\MailGateway\Contract\SmtpTransportInterface;
use Brebo\MailGateway\Contract\StdinCommandRunnerInterface;
use RuntimeException;

final class PostfixSendmailTransport implements SmtpTransportInterface {

  public function __construct(
    private readonly StdinCommandRunnerInterface $runner,
    private readonly bool $enabled,
    private readonly string $sendmailCommand = 'sendmail',
  ) {}

  public function send(array $message): string {
    if (!$this->enabled) {
      throw new RuntimeException('Live SMTP transport is niet geactiveerd.');
    }

    $from = mb_strtolower(trim((string) ($message['from'] ?? '')));
    $to = mb_strtolower(trim((string) ($message['to'] ?? '')));
    $subject = str_replace(["", "
"], '', (string) ($message['subject'] ?? ''));
    $text = (string) ($message['text'] ?? '');

    if (filter_var($from, FILTER_VALIDATE_EMAIL) === FALSE || filter_var($to, FILTER_VALIDATE_EMAIL) === FALSE ||
        preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $from . $to)) {
      throw new RuntimeException('Ongeldig SMTP adres.');
    }

    if(count(array_intersect(['quotation_pdf','report_pdf','forward_pdf'],array_keys($message))) > 1)
      throw new RuntimeException('Multiple PDF attachments not permitted');
    $attachmentKey=array_key_first(array_intersect_key($message,array_flip(['quotation_pdf','report_pdf','forward_pdf']))) ?? 'quotation_pdf';
    if (array_key_exists($attachmentKey,$message)) {
      require_once __DIR__.'/QuotationPdfMimeMessage.php';
      $attachment=$message[$attachmentKey];
      if (!is_array($attachment) || !isset($attachment['bytes'],$attachment['filename'],$attachment['sha256'])
          || !is_string($attachment['bytes']) || !is_string($attachment['filename'])
          || !is_string($attachment['sha256'])
          || !hash_equals(hash('sha256',$attachment['bytes']),$attachment['sha256'])) {
        throw new RuntimeException('Quotation PDF attachment integrity failure');
      }
      $raw=QuotationPdfMimeMessage::build($from,$to,$subject,$text,$attachment['filename'],$attachment['bytes']);
    } else {
      $raw = "From: {$from}\r\nTo: {$to}\r\nSubject: {$subject}\r\n\r\n{$text}\r\n";
    }
    $result = $this->runner->runWithInput($this->sendmailCommand, ['-f', $from, '--', $to], $raw);
    if ($result['exit_code'] !== 0) {
      throw new RuntimeException('Postfix sendmail transport failed: ' . trim($result['stderr']));
    }

    return 'postfix:' . substr(hash('sha256', $raw . microtime(TRUE)), 0, 24);
  }

  public function health(): array {
    return [
      'available' => $this->enabled,
      'message' => $this->enabled ? 'Postfix sendmail transport geactiveerd.' : 'Postfix sendmail transport uitgeschakeld.',
    ];
  }
}
