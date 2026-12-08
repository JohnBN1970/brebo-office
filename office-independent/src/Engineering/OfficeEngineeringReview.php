<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use InvalidArgumentException;
use RuntimeException;

/**
 * Pure engineering review and memo contract. Persistence, permissions, document
 * rendering and actual mail transport belong to existing Office services.
 */
final class OfficeEngineeringReview
{
    public const DISCIPLINES = [
        'bouwkundig', 'kozijnen', 'glas', 'brandveiligheid',
        'constructie', 'installaties', 'bouwfysica', 'uitvoering',
    ];

    public static function draft(array $context, array $findings): array
    {
        if (filter_var($context['building_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('Engineering vereist een expliciet gebouw');
        }
        if (empty($context['project_id']) && empty($context['deal_id'])) {
            throw new InvalidArgumentException('Project of Deal vereist');
        }
        $questions = [];
        foreach ($findings as $finding) {
            if (!is_array($finding)) {
                throw new InvalidArgumentException('Ongeldige bevinding');
            }
            $discipline = (string) ($finding['discipline'] ?? '');
            if (!in_array($discipline, self::DISCIPLINES, true)) {
                throw new InvalidArgumentException('Onbekende engineeringdiscipline');
            }
            $question = trim((string) ($finding['question'] ?? ''));
            $source = trim((string) ($finding['source_ref'] ?? ''));
            if ($question === '' || $source === '') {
                throw new InvalidArgumentException('Vraag en herleidbare bron vereist');
            }
            $questions[] = [
                'discipline' => $discipline,
                'question' => $question,
                'source_ref' => $source,
                'building_part_id' => $finding['building_part_id'] ?? null,
                'status' => 'open',
                'answer' => null,
            ];
        }
        if ($questions === []) {
            throw new InvalidArgumentException('Memo vereist minimaal een vraag');
        }
        return [
            'deal_id' => $context['deal_id'] ?? null,
            'project_id' => $context['project_id'] ?? null,
            'building_id' => $context['building_id'] ?? null,
            'revision' => 1,
            'status' => 'draft',
            'questions' => $questions,
            'technical_approval' => false,
            'send_authorized' => false,
            'recipient' => null,
            'issued_document_hash' => null,
            'delivery_evidence' => null,
        ];
    }

    public static function submitForReview(array $memo): array
    {
        self::requireStatus($memo, 'draft');
        $memo['status'] = 'review';
        return $memo;
    }

    public static function authorizeSending(array $memo, int $reviewerId, string $recipient, string $documentHash, ?string $authorOperatorId = null): array
    {
        self::requireStatus($memo, 'review');
        if ($reviewerId < 1 || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || !preg_match('/^[a-f0-9]{64}$/D', $documentHash)) {
            throw new InvalidArgumentException('Beoordelaar, ontvanger en SHA256-documenthash vereist');
        }
        // Caller must also enforce the authenticated review permission.
        if ($authorOperatorId !== null && trim($authorOperatorId) !== ''
            && hash_equals($authorOperatorId, (string) $reviewerId)) {
            throw new RuntimeException('Vierogencontrole: opsteller mag eigen memo niet autoriseren');
        }
        $memo['status'] = 'authorized';
        $memo['send_authorized'] = true;
        $memo['reviewer_id'] = $reviewerId;
        $memo['recipient'] = $recipient;
        $memo['issued_document_hash'] = $documentHash;
        return $memo;
    }

    public static function recordDelivery(array $memo, string $documentHash, string $evidenceId): array
    {
        self::requireStatus($memo, 'authorized');
        if (!hash_equals((string) ($memo['issued_document_hash'] ?? ''), $documentHash)
            || trim($evidenceId) === '') {
            throw new RuntimeException('Verzending vereist exact geautoriseerd document en verzendbewijs');
        }
        $memo['status'] = 'sent';
        $memo['delivery_evidence'] = $evidenceId;
        return $memo;
    }

    public static function recordAnswer(array $memo, int $questionIndex, string $answer, string $sourceRef): array
    {
        if (!in_array($memo['status'] ?? '', ['sent', 'answered'], true)
            || !isset($memo['questions'][$questionIndex])
            || trim($answer) === '' || trim($sourceRef) === '') {
            throw new RuntimeException('Antwoord vereist verzonden vraag en bron');
        }
        $memo['questions'][$questionIndex]['answer'] = ['text' => $answer, 'source_ref' => $sourceRef];
        $memo['questions'][$questionIndex]['status'] = 'answered_pending_review';
        $memo['status'] = 'answered';
        return $memo;
    }

    private static function requireStatus(array $memo, string $status): void
    {
        if (($memo['status'] ?? null) !== $status) {
            throw new RuntimeException('Ongeldige engineeringmemo-statusovergang');
        }
    }
}
