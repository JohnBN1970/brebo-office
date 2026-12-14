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
$report=['from'=>'office@example.test','to'=>'client@example.test','subject'=>'Rapport','text'=>'CI',
    'report_pdf'=>['bytes'=>$pdf,'filename'=>'R2026-000001.pdf','sha256'=>hash('sha256',$pdf)]];
putenv('OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED=disabled');
$blocked=false;try{$adapter->send($report);}catch(RuntimeException $e){$blocked=true;}
if(!$blocked||count($transport->messages())!==1)throw new RuntimeException('Report flag bypassed');
putenv('OFFICE_BASE_PATH=/office-test');
foreach(['OFFICE_TEST_REPORT_APPROVAL_ENABLED','OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED','OFFICE_TEST_BUILDING_REPORT_APPROVAL_SCHEMA_VERIFIED',
    'OFFICE_TEST_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED','OFFICE_TEST_BUILDING_REPORT_MAIL_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
$adapter->send($report);
if(count($transport->messages())!==2||$transport->messages()[1]['report_pdf']['bytes']!==$pdf)throw new RuntimeException('Report adapter altered PDF');
echo "OFFICE_MAIL_PDF_ADAPTER=PASS\n";
echo "OFFICE_MAIL_REPORT_PDF_ADAPTER=PASS\n";
