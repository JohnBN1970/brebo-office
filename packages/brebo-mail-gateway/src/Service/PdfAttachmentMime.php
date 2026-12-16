<?php
declare(strict_types=1);
namespace Brebo\MailGateway\Service;

use RuntimeException;

/** Builds a single-PDF MIME message from server-verified bytes, not a file path. */
final class PdfAttachmentMime
{
    public static function build(string $from,string $to,string $subject,string $body,string $pdfBytes,string $filename='offerte.pdf'): string
    {
        if (!str_starts_with($pdfBytes,'%PDF-') || strlen($pdfBytes)>15*1024*1024
            || $pdfBytes==='' || !preg_match('/^[a-zA-Z0-9._-]{1,120}\\.pdf$/D',$filename)
            || preg_match('/[\\r\\n\\x00-\\x1f\\x7f]/',$from.$to.$subject.$filename)
            || !filter_var($from,FILTER_VALIDATE_EMAIL) || !filter_var($to,FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid verified PDF mail attachment');
        }
        $boundary='brebo-'.bin2hex(random_bytes(16));
        $headers="From: {$from}\r\nTo: {$to}\r\nSubject: {$subject}\r\n"
            ."MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n";
        $text=str_replace(["\r\n","\r"],"\n",$body);
        $text=str_replace("\n","\r\n",$text);
        return $headers
            ."--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\n"
            .chunk_split(base64_encode($text),76,"\r\n")
            ."--{$boundary}\r\nContent-Type: application/pdf; name=\"{$filename}\"\r\n"
            ."Content-Disposition: attachment; filename=\"{$filename}\"\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\n"
            .chunk_split(base64_encode($pdfBytes),76,"\r\n")
            ."--{$boundary}--\r\n";
    }
}
