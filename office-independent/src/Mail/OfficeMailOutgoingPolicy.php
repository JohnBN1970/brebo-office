<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use InvalidArgumentException;

/**
 * Fail-closed preparation for native Office outgoing mail.
 * This class never sends, queues, or stores messages.
 */
final class OfficeMailOutgoingPolicy {
  public static function enabled(): bool {
    return getenv('OFFICE_MAIL_OUTBOUND_ENABLED') === 'enabled';
  }

  public static function validateDraft(string $recipient, string $subject, string $body): array {
    $recipient=trim($recipient);
    $subject=trim($subject);
    if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)
      || strlen($recipient)>254
      || preg_match('/[\r\n\x00-\x1F\x7F]/',$recipient)) {
      throw new InvalidArgumentException('Ongeldig ontvangstadres.');
    }
    if ($subject==='' || strlen($subject)>512
      || preg_match('/[\r\n\x00-\x1F\x7F]/',$subject)) {
      throw new InvalidArgumentException('Ongeldig onderwerp.');
    }
    if (trim($body)==='' || strlen($body)>2097152) {
      throw new InvalidArgumentException('Ongeldige berichttekst.');
    }
    return ['recipient'=>$recipient,'subject'=>$subject,'body'=>$body];
  }

  /**
   * Read-only schema check against the existing Office PDO connection.
   * No separate database, credentials, or migrations are used.
   */
  public static function schemaStatus(\PDO $db): array {
    $required=[
      'office_mail_mailboxes'=>['id','address','mailbox_type','owner_operator_id','active'],
      'office_mail_mailbox_access'=>['mailbox_id','operator_id','can_send'],
    ];
    $stmt=$db->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('office_mail_mailboxes','office_mail_mailbox_access')");
    $found=[];
    foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      $found[(string)$row['TABLE_NAME']][(string)$row['COLUMN_NAME']]=true;
    }
    $missing=[];
    foreach ($required as $table=>$columns) {
      foreach ($columns as $column) {
        if (!isset($found[$table][$column])) $missing[]=$table.'.'.$column;
      }
    }
    return ['ready'=>$missing===[],'missing'=>$missing];
  }

  /**
   * Resolve a sender from the authenticated operator, never from browser input.
   * Functional mailboxes require an explicit send grant; read access is insufficient.
   * Personal mailboxes can only be used by their owner.
   */
  public static function authorizedSender(\PDO $db, string $operatorId, int $mailboxId): array {
    if ($operatorId==='' || strlen($operatorId)>128 || $mailboxId<=0) {
      throw new InvalidArgumentException('Ongeldige afzenderselectie.');
    }
    $schema=self::schemaStatus($db);
    if (!$schema['ready']) throw new \RuntimeException('Office mail verzendrechten-schema niet gereed.');
    $stmt=$db->prepare("SELECT b.id,b.address,b.label,b.mailbox_type
      FROM office_mail_mailboxes b
      WHERE b.id=:mailbox AND b.active=1
      AND ((b.mailbox_type='personal' AND b.owner_operator_id=:owner)
        OR (b.mailbox_type='functional' AND EXISTS
          (SELECT 1 FROM office_mail_mailbox_access a
           WHERE a.mailbox_id=b.id AND a.operator_id=:operator AND a.can_send=1)))
      LIMIT 1");
    $stmt->execute([':mailbox'=>$mailboxId,':owner'=>$operatorId,':operator'=>$operatorId]);
    $row=$stmt->fetch(\PDO::FETCH_ASSOC);
    if (!$row || !filter_var((string)$row['address'],FILTER_VALIDATE_EMAIL)) {
      throw new \RuntimeException('Geen verzendrechten voor deze mailbox.');
    }
    return $row;
  }

  /** Same send grants as authorizedSender; still rechecked at dispatch. */
  public static function sendableMailboxes(\PDO $db,string $operatorId):array {
    if($operatorId===''||strlen($operatorId)>128||!self::schemaStatus($db)['ready'])return [];
    $q=$db->prepare("SELECT b.id,b.address,b.label FROM office_mail_mailboxes b
      WHERE b.active=1 AND ((b.mailbox_type='personal' AND b.owner_operator_id=?)
        OR (b.mailbox_type='functional' AND EXISTS (SELECT 1 FROM office_mail_mailbox_access a
          WHERE a.mailbox_id=b.id AND a.operator_id=? AND a.can_send=1)))
      ORDER BY b.label,b.id");
    $q->execute([$operatorId,$operatorId]);$rows=[];
    foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)
      if(filter_var($row['address'],FILTER_VALIDATE_EMAIL))$rows[]=$row;
    return $rows;
  }

  /** Sending is blocked until mailbox-specific can_send ACL and delivery logging are connected. */
  public static function assertReadyToSend(): void {
    throw new \RuntimeException('Office e-mail verzenden is nog niet vrijgegeven.');
  }
}
