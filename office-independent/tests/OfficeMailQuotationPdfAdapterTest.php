<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Mail/OfficeMailPostfixTransportAdapter.php';
require_once dirname(__DIR__,2).'/packages/brebo-mail-gateway/src/Contract/SmtpTransportInterface.php';
require_once dirname(__DIR__,2).'/packages/brebo-mail-gateway/src/Infrastructure/InMemorySmtpTransport.php';
require_once dirname(__DIR__).'/src/Mail/OfficeMailOutgoingPolicy.php';
use Brebo\Office\Mail\OfficeMailPostfixTransportAdapter;
use Brebo\MailGateway\Infrastructure\InMemorySmtpTransport;
putenv('OFFICE_MAIL_OUTBOUND_ENABLED=enabled');
$transport=new InMemorySmtpTransport();
$adapter=new OfficeMailPostfixTransportAdapter($transport);
$pdf="%PDF-1.4\nquotation\n%%EOF";
try {
  $adapter->send(['from'=>'office@example.nl','to'=>'client@example.nl','subject'=>'Quotation',
    'text'=>'See attachment','quotation_pdf'=>['bytes'=>$pdf,'filename'=>'O-123.pdf','sha256'=>str_repeat('0',64)]]);
  throw new RuntimeException('Invalid PDF digest accepted');
} catch (RuntimeException $e) {
  if ($e->getMessage()==='Invalid PDF digest accepted') throw $e;
}
$reference=$adapter->send(['from'=>'office@example.nl','to'=>'client@example.nl','subject'=>'Quotation',
    'text'=>'See attachment','quotation_pdf'=>['bytes'=>$pdf,'filename'=>'O-123.pdf','sha256'=>hash('sha256',$pdf)]]);
$messages=$transport->messages();
if (!str_starts_with($reference,'smtp-test:') || count($messages)!==1
    || ($messages[0]['quotation_pdf']['bytes']??null)!==$pdf) {
    throw new RuntimeException('Valid PDF not passed to transport');
}
echo "OFFICE_MAIL_PDF_ADAPTER=PASS\n";
