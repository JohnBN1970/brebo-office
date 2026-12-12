<?php

declare(strict_types=1);

namespace Brebo\Office\Mail;

use InvalidArgumentException;

final class OfficeMaildirNormalizer {
  public const MAX_BYTES = 26214400;
  public const MAX_ATTACHMENTS = 100;
  private const MAX_PARTS = 200;
  private const MAX_DEPTH = 20;

  /** @return array<string,mixed> */
  public function normalize(string $raw, string $envelopeRecipient): array {
    $envelopeRecipient = mb_strtolower(trim($envelopeRecipient));
    if (filter_var($envelopeRecipient, FILTER_VALIDATE_EMAIL) === FALSE) {
      throw new InvalidArgumentException('Ongeldige envelope recipient.');
    }
    if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
      throw new InvalidArgumentException('Leeg mailbericht.');
    }

    [$headerBlock, $body] = array_pad(preg_split("/\r?\n\r?\n/", $raw, 2) ?: [], 2, '');
    $headers = $this->headers($headerBlock);
    $from = $this->firstAddress((string) ($headers['from'] ?? ''));
    if ($from === '') {
      throw new InvalidArgumentException('From header bevat geen geldig adres.');
    }

    $subject = $this->decodeHeader((string) ($headers['subject'] ?? ''));
    $attachments = [];
    $parts = $decodedBytes = 0;
    $text = $this->decodeEntity($body, $headers, $attachments, $parts, $decodedBytes, 0);

    $messageId = trim((string) ($headers['message-id'] ?? ''), " <>\t\r\n");
    $receivedAt = trim((string) ($headers['date'] ?? ''));
    if ($receivedAt !== '' && strtotime($receivedAt) === FALSE) {
      $receivedAt = '';
    }

    return [
      'source_id' => $messageId !== '' ? 'smtp:' . $messageId : '',
      'from' => $from,
      'to' => $envelopeRecipient,
      'subject' => $subject,
      'text' => $text,
      'received_at' => $receivedAt,
      'raw' => $raw,
      'attachments' => $attachments,
    ];
  }

  /** @return array<string,string> */
  private function headers(string $block): array {
    if (strlen($block) > 65536) throw new InvalidArgumentException('mime_header_limit');
    $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $block) ?? $block;
    $headers = [];
    foreach (preg_split("/\r?\n/", $unfolded) ?: [] as $line) {
      if (!str_contains($line, ':')) {
        continue;
      }
      [$name, $value] = explode(':', $line, 2);
      $name = mb_strtolower(trim($name));
      if ($name !== '' && !isset($headers[$name])) {
        $headers[$name] = trim($value);
      }
    }
    return $headers;
  }

  /**
   * Read body text and original attachment bytes in the same bounded MIME traversal.
   * Sender headers are content only, never evidence of mailbox authorization.
   */
  private function decodeEntity(string $body, array $headers, array &$attachments, int &$parts, int &$decodedBytes, int $depth): string {
    if (++$parts > self::MAX_PARTS || $depth > self::MAX_DEPTH) throw new InvalidArgumentException('mime_part_limit');
    $contentType = (string)($headers['content-type'] ?? 'text/plain; charset=UTF-8');
    $mediaType = strtolower(trim(strtok($contentType, ';') ?: 'text/plain'));
    $disposition = (string)($headers['content-disposition'] ?? '');
    $kind = strtolower(trim(strtok($disposition, ';') ?: ''));
    $filename = $this->filename($disposition, 'filename');
    if ($filename === '') $filename = $this->filename($contentType, 'name');
    $encoding = strtolower(trim((string)($headers['content-transfer-encoding'] ?? '')));
    if (str_starts_with($mediaType, 'multipart/')) {
      if ($kind === 'attachment' || $filename !== '' || !in_array($encoding, ['', '7bit', '8bit', 'binary'], true)) {
        throw new InvalidArgumentException('unsupported_multipart_attachment');
      }
      $boundary = $this->parameter($contentType, 'boundary');
      $plain = $html = [];
      foreach ($this->multipartParts($body, $boundary) as $part) {
        [$head, $partBody] = array_pad(preg_split("/\r?\n\r?\n/", $part, 2) ?: [], 2, '');
        $partHeaders = $this->headers($head);
        $text = $this->decodeEntity($partBody, $partHeaders, $attachments, $parts, $decodedBytes, $depth+1);
        if ($text === '') continue;
        $type = strtolower(trim(strtok((string)($partHeaders['content-type'] ?? 'text/plain'), ';') ?: 'text/plain'));
        if ($type === 'text/plain') $plain[] = $text;
        else $html[] = $text;
      }
      return trim(implode("\n\n", $plain !== [] ? $plain : $html));
    }
    $decoded = match ($encoding) {
      'base64' => base64_decode(preg_replace('/\s+/', '', $body) ?? '', true),
      'quoted-printable' => quoted_printable_decode($body),
      '', '7bit', '8bit', 'binary' => $body,
      default => false,
    };
    if ($decoded === false) throw new InvalidArgumentException('invalid_mime_transfer_encoding');
    $decodedBytes += strlen($decoded);
    if ($decodedBytes > self::MAX_BYTES) throw new InvalidArgumentException('mime_decoded_limit');
    $isAttachment = $kind === 'attachment' || $filename !== '' || !in_array($mediaType, ['text/plain','text/html'], true);
    if ($isAttachment) {
      if (count($attachments) >= self::MAX_ATTACHMENTS) throw new InvalidArgumentException('attachment_count_limit');
      if (!preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~D', $mediaType) || strlen($mediaType) > 190) {
        $mediaType = 'application/octet-stream';
      }
      if (!mb_check_encoding($filename, 'UTF-8')) $filename = mb_convert_encoding($filename, 'UTF-8', 'ISO-8859-1');
      $filename = trim(str_replace(['/', '\\'], '_', preg_replace('/[\x00-\x1f\x7f]/u', '_', $filename) ?? ''));
      $filename = mb_strcut($filename, 0, 512, 'UTF-8');
      if ($filename === '' || $filename === '.' || $filename === '..') $filename = 'bijlage-'.(count($attachments)+1);
      $attachments[] = ['filename'=>$filename,'content_type'=>$mediaType,'bytes'=>$decoded];
      return '';
    }
    $charset = $this->parameter($contentType, 'charset');
    if ($charset !== '' && strtoupper($charset) !== 'UTF-8') {
      try { $decoded = mb_convert_encoding($decoded, 'UTF-8', $charset); }
      catch (\ValueError) { return ''; }
    } elseif (!mb_check_encoding($decoded, 'UTF-8')) {
      $decoded = mb_convert_encoding($decoded, 'UTF-8', 'ISO-8859-1');
    }
    if ($mediaType === 'text/html') {
      $decoded = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $decoded) ?? $decoded;
      return trim(html_entity_decode(strip_tags($decoded), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    return trim($decoded);
  }

  /** Match complete MIME boundary lines; never split binary data on a substring. */
  private function multipartParts(string $body, string $boundary): array {
    if ($boundary === '' || strlen($boundary) > 70 || preg_match('/[\x00-\x1f\x7f]/', $boundary)) {
      throw new InvalidArgumentException('invalid_mime_boundary');
    }
    $count = preg_match_all('~^--'.preg_quote($boundary, '~').'(--)?[ \t]*(?:\r?\n|$)~m', $body, $matches, PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
    if ($count === false || $count < 2 || $count > self::MAX_PARTS+1) throw new InvalidArgumentException('invalid_mime_multipart');
    $parts = [];
    $start = null;
    foreach ($matches as $match) {
      $offset = $match[0][1];
      if ($start !== null) {
        $part = substr($body, $start, $offset-$start);
        // The CRLF immediately before a delimiter belongs to the delimiter.
        if (str_ends_with($part, "\r\n")) $part = substr($part,0,-2);
        elseif (str_ends_with($part, "\n")) $part = substr($part,0,-1);
        $parts[] = $part;
      }
      if (($match[1][0] ?? '') === '--') {
        if ($start === null) throw new InvalidArgumentException('invalid_mime_multipart');
        return $parts;
      }
      $start = $offset+strlen($match[0][0]);
    }
    throw new InvalidArgumentException('mime_closing_boundary_missing');
  }

  private function filename(string $header, string $name): string {
    $extended = $this->parameter($header, $name.'*');
    if ($extended !== '' && preg_match("/^([^']+)'[^']*'(.*)$/sD", $extended, $match)
        && !preg_match('/%(?![0-9a-f]{2})/i', $match[2])) {
      $value = rawurldecode($match[2]);
      $charset = strtoupper($match[1]);
      if (in_array($charset, ['UTF-8','ISO-8859-1'], true)) {
        $value = mb_convert_encoding($value, 'UTF-8', $charset);
        if ($value !== '') return $value;
      }
    }
    return $this->decodeHeader($this->parameter($header, $name));
  }

  private function parameter(string $header, string $name): string {
    if (preg_match('/(?:^|;)\s*' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|([^;\s]*))/i', $header, $matches) !== 1) {
      return '';
    }
    return trim((string) ($matches[1] !== '' ? $matches[1] : ($matches[2] ?? '')));
  }

  private function decodeHeader(string $value): string {
    if ($value === '') {
      return '';
    }
    if (function_exists('iconv_mime_decode')) {
      $decoded = iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
      if ($decoded !== FALSE) {
        return trim($decoded);
      }
    }
    return trim($value);
  }

  private function firstAddress(string $value): string {
    preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $match);
    return isset($match[0]) ? mb_strtolower($match[0]) : '';
  }
}
