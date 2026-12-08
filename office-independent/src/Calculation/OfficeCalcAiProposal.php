<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;

final class OfficeCalcAiProposal
{
    public const FIELDS = [
        'quantity',
        'labor_norm',
        'unit_price'
    ];

    public static function validate(array $input): array
    {
        $line = $input['line_id'] ?? null;
        $field = $input['field'] ?? null;
        $value = $input['proposed_value'] ?? null;
        $reason = $input['reason'] ?? null;
        $source = $input['source'] ?? null;

        if (!is_string($line)
            || !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D', $line)
            || !in_array($field, self::FIELDS, true)
            || !is_string($value)
            || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value)
            || !is_string($reason)
            || trim($reason) === ''
            || strlen($reason) > 2000
            || !is_string($source)
            || trim($source) === ''
            || strlen($source) > 1000
        ) {
            throw new DomainException(
                'Invalid AI calculation proposal'
            );
        }

        if ($field === 'quantity'
            && bccomp($value, '0', 4) <= 0
        ) {
            throw new DomainException(
                'Invalid proposed quantity'
            );
        }

        return [
            'line_id' => $line,
            'field' => $field,
            'proposed_value' => $value,
            'reason' => trim($reason),
            'source' => trim($source),
            'status' => 'pending',
            'human_review_required' => true
        ];
    }
}
