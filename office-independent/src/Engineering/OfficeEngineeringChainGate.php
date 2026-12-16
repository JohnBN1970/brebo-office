<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

use InvalidArgumentException;

/**
 * Engineering control gate shared by Deal, calculation and project.
 * Does not mutate business state; the owning workflow enforces any block.
 */
final class OfficeEngineeringChainGate
{
    public const STAGES = [
        'deal', 'calculation', 'quotation_issue',
        'project_takeoff', 'procurement', 'execution', 'handover',
    ];

    /** @param list<array<string,mixed>> $questions */
    public static function evaluate(string $stage, array $questions): array
    {
        if (!in_array($stage, self::STAGES, true)) {
            throw new InvalidArgumentException('Onbekende Office-ketenfase');
        }
        $blocking = [];
        $assumptions = [];
        foreach ($questions as $question) {
            if (!is_array($question)) {
                throw new InvalidArgumentException('Ongeldige engineeringvraag');
            }
            $status = (string) ($question['status'] ?? 'open');
            if ($status === 'closed_approved') {
                continue;
            }
            $impact = (string) ($question['impact'] ?? 'unclassified');
            if ($impact === 'unclassified' || $impact === 'blocking') {
                $blocking[] = $question;
            } elseif ($impact === 'assumption') {
                $assumptions[] = $question;
                if (in_array($stage, ['procurement', 'execution', 'handover'], true)) {
                    $blocking[] = $question;
                }
            } elseif ($impact !== 'informational') {
                throw new InvalidArgumentException('Ongeldige engineeringimpact');
            }
        }
        return [
            'stage' => $stage,
            'status' => $blocking === [] ? 'reviewable' : 'blocked',
            'blocking_count' => count($blocking),
            'assumption_count' => count($assumptions),
            'requires_authorized_decision' => true,
            'technical_approval' => false,
        ];
    }
}
