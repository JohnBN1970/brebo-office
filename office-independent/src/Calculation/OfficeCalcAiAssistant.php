<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use Closure;
use DomainException;

/**
 * Read-only proposal boundary. Callbacks must be supplied by the authenticated
 * Office server, never by request parameters.
 */
final class OfficeCalcAiAssistant
{
    public function __construct(
        private readonly OfficeCalcCrmDraftAccess $access,
        private readonly Closure $canManageOpportunity,
        private readonly Closure $readSnapshot,
        private readonly Closure $propose
    ) {}

    public function suggest(int $actor, int $draft, string $mode, string $question): array
    {
        if (getenv('OFFICE_BASE_PATH') !== '/office-test'
            || getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED') !== 'enabled'
            || !in_array($mode, ['recipe','quantity','labor_norm','review'], true)
            || trim($question) === '' || strlen($question) > 2000) {
            throw new DomainException('AI calculation request denied');
        }
        $this->access->assertCanManage($actor, $draft, $this->canManageOpportunity);
        $snapshot = ($this->readSnapshot)($actor, $draft);
        if (!is_array($snapshot) || !is_int($snapshot['revision'] ?? null)
            || $snapshot['revision'] < 1 || !is_array($snapshot['lines'] ?? null)) {
            throw new DomainException('Calculation snapshot unavailable');
        }
        $task = json_encode([
            'instruction' => 'Geef uitsluitend een conceptadvies. Benoem ontbrekende gegevens, aannames en onzekerheden. Verzin geen normen of prijzen. Wijzig niets.',
            'mode' => $mode,
            'question' => $question,
            'calculation' => $snapshot,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($task) > 12000) {
            throw new DomainException('Select a smaller calculation scope');
        }
        $result = ($this->propose)($actor, $draft, $task);
        if (!is_array($result) || !is_string($result['text'] ?? null)
            || ($result['humanReviewRequired'] ?? null) !== true
            || ($result['suggestedTools'] ?? null) !== []) {
            throw new DomainException('Invalid calculation AI proposal');
        }
        $this->access->assertCanManage($actor, $draft, $this->canManageOpportunity);
        require_once __DIR__.'/OfficeCalcAiProposal.php';

        $proposals = $result['calculationProposals'] ?? [];

        if (!is_array($proposals) || !array_is_list($proposals)
            || count($proposals) > 20) {
            throw new DomainException('Invalid structured proposals');
        }

        $validated = [];
        $seen = [];

        foreach ($proposals as $proposal) {
            if (!is_array($proposal)) {
                throw new DomainException('Invalid structured proposal');
            }

            $checked = OfficeCalcAiProposal::validate($proposal);
            $key = $checked['line_id'].':'.$checked['field'];

            if (isset($seen[$key])) {
                throw new DomainException('Duplicate structured proposal');
            }

            $seen[$key] = true;
            $validated[] = $checked;
        }

        $current = ($this->readSnapshot)($actor, $draft);
        if ($current !== $snapshot) {
            throw new DomainException('Calculation changed during AI request');
        }
        return ['draft_id'=>$draft, 'revision'=>$snapshot['revision'],
            'mode'=>$mode, 'text'=>$result['text'],
            'calculationProposals'=>$validated,
            'humanReviewRequired'=>true];
    }
}
