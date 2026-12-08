<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use RuntimeException;

/** Deterministic memo text renderer; no mail, database or approval side effects. */
final class OfficeEngineeringMemoRenderer
{
    public static function render(array $memo): string
    {
        if (empty($memo['questions']) || !is_array($memo['questions'])) {
            throw new RuntimeException('Engineeringmemo bevat geen vragen');
        }
        $lines = [
            'RFI - TECHNISCH INFORMATIEVERZOEK',
            'Deal: '.(string) ($memo['deal_id'] ?? '-'),
            'Project: '.(string) ($memo['project_id'] ?? '-'),
            'Gebouw: '.(string) ($memo['building_id'] ?? '-'),
            'Revisie: '.(string) ($memo['revision'] ?? 1),
            '',
            'TECHNISCHE VRAGEN',
        ];
        foreach ($memo['questions'] as $index => $question) {
            if (!is_array($question) || empty($question['source_ref'])
                || empty($question['question']) || empty($question['discipline'])) {
                throw new RuntimeException('Vraag mist discipline, inhoud of bron');
            }
            $lines[] = sprintf('%d. [%s] %s', $index + 1,
                (string) $question['discipline'], (string) $question['question']);
            $lines[] = '   Bron: '.(string) $question['source_ref'];
            if (!empty($question['building_part_ref'] ?? $question['building_part_id'] ?? null)) {
                $lines[] = '   Bouwdeel: '.(string) ($question['building_part_ref'] ?? $question['building_part_id']);
            }
            $lines[] = '   Status: '.(string) ($question['status'] ?? 'open');
            $lines[] = '';
        }
        $lines[] = 'Deze memo is een informatieverzoek, geen technische vrijgave.';
        return implode("\n", $lines)."\n";
    }
}
