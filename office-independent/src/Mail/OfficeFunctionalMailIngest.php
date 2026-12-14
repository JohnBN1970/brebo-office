<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use PDO;
use RuntimeException;
use Brebo\Office\Documents\OfficePrivateFileStorage;

/** Idempotent persistence of messages from an explicitly configured functional mailbox. */
final class OfficeFunctionalMailIngest {
  private ?OfficeMailCrmReceiptRecognition $receiptRecognition=null;

  private function receipt():OfficeMailCrmReceiptRecognition {
    require_once __DIR__.'/OfficeMailCrmReceiptRecognition.php';
    return $this->receiptRecognition??=new OfficeMailCrmReceiptRecognition($this->db);
  }

  private function recognizeReceipt(int $mailbox,int $message):void {
    // Import remains authoritative and succeeds independently of CRM recognition.
    if(PHP_SAPI==='cli'&&getenv('OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED')==='enabled'&&!$this->db->inTransaction())
      $this->receipt()->record($mailbox,$message);
  }

  public function reconcileCrmReceipts(int $mailbox,int $limit=100):void {
    if(PHP_SAPI==='cli'&&getenv('OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED')==='enabled')
      $this->receipt()->reconcile($mailbox,$limit);
  }

  public function crmReceiptMetrics():array {
    return $this->receipt()->metrics();
  }

  public function __construct(
    private readonly PDO $db,
    private readonly OfficeNativeMailboxRepository $mailboxes
  ) {}

  /** @param array<string,mixed> $message */
  public function store(int $mailboxId, array $message): int {
    $this->mailboxes->assertFunctionalIngestAllowed($mailboxId);
    $source = trim((string) ($message['source_id'] ?? ''));
    $sender = trim((string) ($message['sender'] ?? ''));
    $subject = trim((string) ($message['subject'] ?? ''));
    $recipient = trim((string) ($message['recipient'] ?? ''));
    $body = $message['body_text'] ?? null;
    $received = (string) ($message['received_at'] ?? '');
    if ($source === '' || strlen($source) > 512 || strlen($sender) > 320
      || strlen($subject) > 512 || strlen($recipient) > 1000
      || ($body !== null && (!is_string($body) || strlen($body) > 2097152))
      || !preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/D', $received)) {
      throw new RuntimeException('Ongeldig functioneel e-mailbericht.');
    }
    $hash = hash('sha256', $source);
    $sql = "INSERT INTO office_mail_messages
      (mailbox_id, source_id, source_hash, sender, recipient, subject, received_at, body_text)
      VALUES (:mailbox, :source, :hash, :sender, :recipient, :subject, :received, :body)
      ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([
      ':mailbox' => $mailboxId, ':source' => $source, ':hash' => $hash,
      ':sender' => $sender, ':recipient' => $recipient, ':subject' => $subject,
      ':received' => $received, ':body' => $body,
    ]);
    $messageId = (int) $this->db->lastInsertId();
    if (getenv('OFFICE_MAIL_BOARD_SCHEMA_VERIFIED') === 'enabled') {
      require_once __DIR__ . '/OfficeMailRoutingSuggestions.php';
      $suggestion = OfficeMailRoutingSuggestions::suggest($subject, is_string($body) ? $body : '');
      $folderSuggestion = $message['suggested_module'] ?? null;
      if ($folderSuggestion !== null) {
        if (!in_array($folderSuggestion, ['crm', 'finance'], true)) {
          throw new RuntimeException('Ongeldige maproutering.');
        }
        $suggestion = ['module' => $folderSuggestion, 'reason' => 'Voorstel op basis van gecontroleerde Zoho-map'];
      }
      // Never overwrite a manual move or a previously recorded suggestion.
      $route = $this->db->prepare("INSERT IGNORE INTO office_mail_board_routes
        (message_id,module_key,suggested_module,suggestion_reason,updated_at)
        VALUES (:message,:module,:suggested,:reason,UTC_TIMESTAMP())");
      $route->execute([
        ':message' => $messageId,
        ':module' => $suggestion['module'],
        ':suggested' => $suggestion['module'],
        ':reason' => $suggestion['reason'],
      ]);
    }
    $this->recognizeReceipt($mailboxId,$messageId);
    return $messageId;
  }

  /**
   * Complete the existing message and its attachment metadata atomically.
   * The original file store is immutable and content addressed; an unsuccessful
   * transaction may leave an unreferenced private original, never a public file.
   * Do not delete shared originals on rollback.
   *
   * @param list<array{filename:string,content_type:string,bytes:string}> $attachments
   */
  public function storeWithAttachments(int $mailboxId, array $message, array $attachments, ?OfficePrivateFileStorage $storage): int {
    if ($attachments === []) return $this->store($mailboxId, $message);
    $this->mailboxes->assertFunctionalIngestAllowed($mailboxId);
    if ($storage === null || !array_is_list($attachments) || count($attachments)>100) {
      throw new RuntimeException('mail_attachment_storage_unavailable_or_limit');
    }
    $total = 0;
    foreach ($attachments as $a) {
      if (!is_array($a) || !is_string($a['filename']??null) || $a['filename']==='' || strlen($a['filename'])>512
          || !mb_check_encoding($a['filename'],'UTF-8') || preg_match('~[/\\\\\x00-\x1f\x7f]~u',$a['filename'])
          || !is_string($a['content_type']??null) || strlen($a['content_type'])>190
          || !preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~D',$a['content_type'])
          || !is_string($a['bytes']??null)) throw new RuntimeException('invalid_mail_attachment');
      $total += strlen($a['bytes']);
      if ($total>26214400) throw new RuntimeException('mail_attachment_bytes_limit');
    }
    $this->db->beginTransaction();
    try {
      // The insert/upsert in store() locks the same canonical message row
      // until commit, also serializing concurrent attachment replays.
      $id = $this->store($mailboxId,$message);
      if ($id<=0) throw new RuntimeException('mail_message_identity_missing');
      $find = $this->db->prepare("SELECT id,byte_size,private_storage_key FROM office_mail_attachments
        WHERE message_id=:message AND sha256=:hash AND CAST(filename AS BINARY)=CAST(:filename AS BINARY)
        AND CAST(content_type AS BINARY)=CAST(:mime AS BINARY) LIMIT 1");
      $insert = $this->db->prepare("INSERT INTO office_mail_attachments
        (message_id,filename,content_type,byte_size,private_storage_key,sha256)
        VALUES (:message,:filename,:mime,:size,:key,:hash)");
      foreach ($attachments as $a) {
        $temporary = tempnam(sys_get_temp_dir(),'office-mail-');
        if ($temporary===false) throw new RuntimeException('mail_attachment_temporary_file_failed');
        try {
          if (!chmod($temporary,0600) || file_put_contents($temporary,$a['bytes'],LOCK_EX)!==strlen($a['bytes'])) {
            throw new RuntimeException('mail_attachment_write_failed');
          }
          $original = $storage->put($temporary);
        } finally { @unlink($temporary); }
        if ($original['size']!==strlen($a['bytes']) || !hash_equals(hash('sha256',$a['bytes']),$original['sha256'])) {
          throw new RuntimeException('mail_attachment_integrity_failed');
        }
        $identity = [':message'=>$id,':filename'=>$a['filename'],':mime'=>$a['content_type'],':hash'=>$original['sha256']];
        $find->execute($identity);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
          if ((int)$existing['byte_size']!==$original['size'] || $existing['private_storage_key']!==$original['storage_key']) {
            throw new RuntimeException('mail_attachment_metadata_conflict');
          }
          continue;
        }
        $insert->execute($identity+[':size'=>$original['size'],':key'=>$original['storage_key']]);
      }
      $this->db->commit();
      $this->recognizeReceipt($mailboxId,$id);
      return $id;
    } catch (\Throwable $e) {
      if ($this->db->inTransaction()) $this->db->rollBack();
      throw $e;
    }
  }

}
