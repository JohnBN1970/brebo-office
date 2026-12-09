<?php
declare(strict_types=1);
namespace Brebo\MailGateway\Infrastructure;

use RuntimeException;

/** RFC 2045 multipart/mixed envelope with one immutable PDF attachment. */
final class QuotationPdfMimeMessage
{
    public static function build(string $from,string $to,string $subject,string $text,string $filename,string $pdf): string
    {
        if (!filter_var($from,FILTER_VALIDATE_EMAIL) || !filter_var($to,FILTER_VALIDATE_EMAIL)
            || preg_match('/[\r\n\x00-\x1F\x7F]/',$from.$to.$subject.$filename)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,100}\.pdf$/D',$filename)
            || !str_starts_with($pdf,'%PDF-') || strlen($pdf)>15000000) {
            throw new RuntimeException('Invalid immutable quotation PDF mail payload');
        }
        $boundary='brebo-'.bin2hex(random_bytes(16));
        $headers="From: {$from}\r\nTo: {$to}\r\nSubject: ".mb_encode_mimeheader($subject,'UTF-8','B',"\r\n")."\r\n";
        $headers.="MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n";
        $headers.="--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $headers.=chunk_split(base64_encode($text),76,"\r\n");
        $headers.="--{$boundary}\r\nContent-Type: application/pdf; name=\"{$filename}\"\r\n";
        $headers.="Content-Disposition: attachment; filename=\"{$filename}\"\r\n";
        $headers.="Content-Transfer-Encoding: base64\r\n\r\n";
        $headers.=chunk_split(base64_encode($pdf),76,"\r\n");
        return $headers."--{$boundary}--\r\n";
    }
}
