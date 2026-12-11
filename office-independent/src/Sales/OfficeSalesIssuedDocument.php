<?php
declare(strict_types=1);
namespace Brebo\Office\Sales;
use PDO;

/** The Office PDF is distinct from the provider's emailed document. Never backdate a reconstruction. */
final class OfficeSalesIssuedDocument {
  public static function schema(bool $sqlite=false): string {
    $id=$sqlite?'INTEGER':'BIGINT UNSIGNED';
    $blob=$sqlite?'BLOB':'LONGBLOB';
    return "CREATE TABLE IF NOT EXISTS office_finance_sales_issued_document (
      invoice_id $id NOT NULL PRIMARY KEY,
      invoice_number VARCHAR(128) NOT NULL,
      delivery_id $id NOT NULL UNIQUE,
      pdf_bytes $blob NOT NULL,
      sha256 CHAR(64) NOT NULL,
      archived_at VARCHAR(32) NOT NULL
    )".($sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  }
  public static function available(PDO $db): bool {
    $sql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
      ?"SELECT 1 FROM sqlite_master WHERE type='table' AND name='office_finance_sales_issued_document'"
      :"SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_finance_sales_issued_document'";
    return $db->query($sql)->fetchColumn()!==false;
  }
  public static function archive(PDO $db,array $invoice,int $deliveryId): void {
    if(!$db->inTransaction()||$invoice['status']!=='sent'||empty($invoice['invoice_number'])||$deliveryId<1)throw new \DomainException('Geen bevestigde factuuruitgifte.');
    require_once __DIR__.'/OfficeSalesPdf.php';
    $pdf=OfficeSalesPdf::render($invoice);
    if(!str_starts_with($pdf,'%PDF-')||strlen($pdf)>16*1024*1024)throw new \RuntimeException('Definitieve PDF ongeldig.');
    $q=$db->prepare('INSERT INTO office_finance_sales_issued_document (invoice_id,invoice_number,delivery_id,pdf_bytes,sha256,archived_at) VALUES (?,?,?,?,?,?)');
    $q->bindValue(1,(int)$invoice['id'],PDO::PARAM_INT);$q->bindValue(2,$invoice['invoice_number']);$q->bindValue(3,$deliveryId,PDO::PARAM_INT);$q->bindValue(4,$pdf,PDO::PARAM_LOB);$q->bindValue(5,hash('sha256',$pdf));$q->bindValue(6,gmdate('c'));$q->execute();
  }
  public static function read(PDO $db,array $invoice): ?string {
    if(!self::available($db))return null;
    $q=$db->prepare('SELECT invoice_number,pdf_bytes,sha256 FROM office_finance_sales_issued_document WHERE invoice_id=?');$q->execute([$invoice['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    $pdf=$row['pdf_bytes'];if(is_resource($pdf))$pdf=stream_get_contents($pdf);
    if(!is_string($pdf)||!str_starts_with($pdf,'%PDF-')||$row['invoice_number']!==$invoice['invoice_number']||!hash_equals($row['sha256'],hash('sha256',$pdf)))throw new \RuntimeException('Integriteitscontrole factuur-PDF mislukt.');
    return $pdf;
  }
  public static function metadata(PDO $db,int $id): ?array {
    if(!self::available($db))return null;
    $q=$db->prepare('SELECT invoice_number,sha256,archived_at FROM office_finance_sales_issued_document WHERE invoice_id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
  }
}
