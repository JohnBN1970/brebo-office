<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use RuntimeException;

/**
 * Builds an immutable, reviewable Office-mail dispatch instruction.
 * Caller must resolve authorization, persist revision, and use the existing
 * OfficeMailOutboundDispatchService. Never sends directly.
 */
final class OfficeEngineeringMemoMail
{
    /**
     * Read-only Office-mail preflight. This never dispatches, queues or
     * registers a delivery receipt. Mailbox identity is resolved from the
     * authenticated operator by the native Office-mail ACL.
     */
    public static function preflight(
        \PDO $db,
        string $authenticatedOperatorId,
        int $mailboxId,
        array $memo,
        string $renderedDocument,
        string $subject
    ): array {
        $prepared = self::prepare($memo, $renderedDocument, $subject);
        require_once __DIR__.'/../Mail/OfficeMailOutgoingPolicy.php';
        require_once __DIR__.'/../Mail/OfficeMailSendPreflight.php';
        $result = \Brebo\Office\Mail\OfficeMailSendPreflight::check(
            $db, $authenticatedOperatorId, $mailboxId,
            (string)$prepared['recipient'], (string)$prepared['subject'],
            (string)$prepared['body']
        );
        return [
            'sender_mailbox_id' => $result['sender_mailbox_id'],
            'from' => $result['from'],
            'to' => $result['to'],
            'subject' => $result['subject'],
            'document_hash' => $prepared['document_hash'],
            'idempotency_key' => $prepared['idempotency_key'],
            'delivery_status' => 'not_sent',
        ];
    }

    public static function prepare(array $memo, string $renderedDocument, string $subject): array
    {
        $persistedAuthorization = !empty($memo['reviewer_operator_id'])
            && preg_match('/^[a-f0-9]{64}$/D', (string)($memo['document_sha256'] ?? '')) === 1;
        $legacyAuthorization = ($memo['send_authorized'] ?? false) === true;
        if (($memo['status'] ?? '') !== 'authorized'
            || (!$persistedAuthorization && !$legacyAuthorization)
            || empty($memo['recipient']) || empty($memo['reviewer_operator_id'] ?? $memo['reviewer_id'] ?? null)
            || trim($renderedDocument) === ''
            || trim($subject) === '') {
            throw new RuntimeException('Engineeringmemo niet verzendgereed');
        }
        $hash = hash('sha256', $renderedDocument);
        if (!hash_equals((string) ($memo['document_sha256'] ?? $memo['issued_document_hash'] ?? ''), $hash)) {
            throw new RuntimeException('Engineeringmemo is gewijzigd na autorisatie');
        }
        $memoId = (int) ($memo['id'] ?? 0);
        $revision = (int) ($memo['revision'] ?? 0);
        if ($revision < 1) {
            throw new RuntimeException('Ongeldige memorevisie');
        }
        // Validate the same outbound message contract used by native Office mail.
        require_once __DIR__.'/../Mail/OfficeMailOutgoingPolicy.php';
        $draft = \Brebo\Office\Mail\OfficeMailOutgoingPolicy::validateDraft(
            (string)$memo['recipient'], $subject, $renderedDocument
        );
        return [
            'recipient' => $draft['recipient'],
            'subject' => $draft['subject'],
            'body' => $draft['body'],
            'document_hash' => $hash,
            'idempotency_key' => 'engineering:'.hash('sha256', implode('|', [
                (string) $memoId,
                (string) ($memo['deal_id'] ?? ''),
                (string) ($memo['project_id'] ?? ''),
                (string) ($memo['building_id'] ?? ''),
                (string) $revision,
                $hash,
            ])),
            'status' => 'requires_office_mail_dispatch',
            'transport' => 'OfficeMailOutboundDispatchService',
        ];
    }
}
