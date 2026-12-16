<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Infrastructure/QuotationPdfMimeMessage.php';
use Brebo\MailGateway\Infrastructure\QuotationPdfMimeMessage;
$pdf="%PDF-1.4\nquotation test\n%%EOF";
$raw=QuotationPdfMimeMessage::build('office@example.nl','client@example.nl','Offerte','Zie bijlage','O-123.pdf',$pdf);
if (!str_contains($raw,'multipart/mixed') || !str_contains($raw,'application/pdf')
    || !str_contains($raw,base64_encode($pdf))) {
    throw new RuntimeException('Quotation PDF MIME payload missing');
}
try {QuotationPdfMimeMessage::build('office@example.nl','client@example.nl','Offerte','Text','../evil.pdf',$pdf);
    throw new RuntimeException('Unsafe filename accepted');
} catch (RuntimeException $ok) {
    if ($ok->getMessage()==='Unsafe filename accepted') throw $ok;
}
try {QuotationPdfMimeMessage::build('office@example.nl','client@example.nl','Offerte','Text','O-123.pdf','not a pdf');
    throw new RuntimeException('Invalid PDF accepted');
} catch (RuntimeException $ok) {
    if ($ok->getMessage()==='Invalid PDF accepted') throw $ok;
}
// Same MIME writer and actual Postfix transport code, only a fake runner.
require_once dirname(__DIR__).'/src/Contract/SmtpTransportInterface.php';
require_once dirname(__DIR__).'/src/Contract/StdinCommandRunnerInterface.php';
require_once dirname(__DIR__).'/src/Infrastructure/PostfixSendmailTransport.php';
$runner=new class implements \Brebo\MailGateway\Contract\StdinCommandRunnerInterface {
    public array $messages=[];
    public function runWithInput(string $command,array $arguments,string $input):array{
        $this->messages[]=['command'=>$command,'arguments'=>$arguments,'raw'=>$input];
        return ['exit_code'=>0,'stdout'=>'','stderr'=>''];
    }
};
$transport=new \Brebo\MailGateway\Infrastructure\PostfixSendmailTransport($runner,true,'ci-only');
$report=['from'=>'office@example.test','to'=>'client@example.test','subject'=>'Onderhoudsrapport',
    'text'=>'CI tekst','report_pdf'=>['bytes'=>$pdf,'filename'=>'R2026-000001.pdf','sha256'=>hash('sha256',$pdf)]];
$reference=$transport->send($report);
if(!str_starts_with($reference,'postfix:')||count($runner->messages)!==1||!str_contains($runner->messages[0]['raw'],'R2026-000001.pdf')
    ||!str_contains($runner->messages[0]['raw'],base64_encode($pdf)))throw new RuntimeException('Report MIME bytes missing');
$invalid=$report;$invalid['report_pdf']['sha256']=str_repeat('0',64);
foreach([$invalid,$report+['quotation_pdf'=>$report['report_pdf']]] as $bad){
    $rejected=false;try{$transport->send($bad);}catch(RuntimeException $e){$rejected=true;}
    if(!$rejected||count($runner->messages)!==1)throw new RuntimeException('Invalid/multiple attachment invoked transport');
}
echo "QUOTATION_PDF_MIME=PASS\n";
echo "REPORT_PDF_MIME_FAKE_TRANSPORT=PASS\n";
