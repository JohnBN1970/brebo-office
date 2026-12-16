<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** Map only the fields established by the read-only VPS response. No CRM identities. */
final class TwelveBuildInvitationMapping
{
    public static function fromRow(#[\SensitiveParameter] array $row, string $cohort): array
    {
        if (!in_array($cohort, ['recent', 'archive'], true)) {
            throw new \InvalidArgumentException('Invalid 12Build collection.');
        }
        $id = $row['id'] ?? null;
        if (is_int($id) && $id > 0) {
            $id = (string) $id;
        }
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,127}$/D', $id)) {
            throw new \UnexpectedValueException('Invalid 12Build invitation identity.');
        }
        $updated = $row['lastUpdated'] ?? null;
        // The live JSON API returns integer timestamps; older fixtures also use strings.
        // Normalize only lossless, nonnegative integers to the existing decimal string.
        if (is_int($updated) && $updated >= 0) {
            $updated = (string) $updated;
        }
        if (!is_string($updated) || !preg_match('/^[0-9]{1,20}$/D', $updated)) {
            throw new \UnexpectedValueException('Invalid 12Build source revision.');
        }
        $project = $row['project'] ?? null;
        $contractor = $row['contractor'] ?? null;
        if (!is_array($project) || ($contractor !== null && !is_array($contractor))) {
            throw new \UnexpectedValueException('Invalid 12Build project or contractor shape.');
        }
        $coc = $contractor['cocNumber'] ?? null;
        if (is_int($coc) && $coc >= 0) {
            $coc = (string) $coc;
        }
        return [
            'external_id' => $id,
            'collection' => $cohort,
            'source_status' => self::text($row['status'] ?? null, 100, true),
            'source_last_updated' => $updated,
            'project_name' => self::text($project['name'] ?? null, 255, true),
            'contractor_name' => self::text($contractor['name'] ?? null, 255, false),
            'contractor_coc' => self::text($coc, 64, false),
        ];
    }

    private static function text(#[\SensitiveParameter] mixed $value, int $max, bool $required): ?string
    {
        if (!$required && ($value === null || $value === '')) {
            return null;
        }
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new \UnexpectedValueException('Invalid 12Build mapped text.');
        }
        return $value;
    }

    /** Do not cast source timestamps to floating point or assume seconds vs milliseconds. */
    public static function compareRevision(string $left, string $right): int
    {
        $left = ltrim($left, '0') ?: '0';
        $right = ltrim($right, '0') ?: '0';
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }

    /** Choose the latest source revision; for equal cross-collection revisions prefer recent. */
    public static function combine(array $recent, array $archive): array
    {
        $unique = [];
        foreach (['recent' => $recent, 'archive' => $archive] as $collection => $rows) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new \UnexpectedValueException('Invalid 12Build invitation row.');
                }
                $candidate = self::fromRow($row, $collection);
                $key = '12build:' . $candidate['external_id'];
                $previous = $unique[$key] ?? null;
                if ($previous === null) {
                    $unique[$key] = $candidate;
                    continue;
                }
                $revision = self::compareRevision($candidate['source_last_updated'], $previous['source_last_updated']);
                if ($revision > 0 || ($revision === 0 && $collection === 'recent' && $previous['collection'] === 'archive')) {
                    $unique[$key] = $candidate;
                } elseif ($revision === 0 && $collection === $previous['collection'] && $candidate !== $previous) {
                    throw new \UnexpectedValueException('Conflicting 12Build invitation revision.');
                }
            }
        }
        ksort($unique, SORT_STRING);
        return array_values($unique);
    }
}
