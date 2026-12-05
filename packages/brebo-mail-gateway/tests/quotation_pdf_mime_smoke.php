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
echo "QUOTATION_PDF_MIME=PASS\n";
