<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use RuntimeException;

/**
 * Read-only expert reference source. No source data belongs in Git.
 * All human assessments, NEN scores, commercial rates and building dossier writes
 * remain separate, user-confirmed operations.
 */
final class OfficeMaintenanceLibrary
{
    private const DEFAULT_DIR = '/srv/brebo/office-test/private/mjop-library';
    private const FORMAT = 'companycontrol-mjop-source-2025-v1';
    private const MAX_JSON_BYTES = 5000000;
    private const FILES = [
        'building_parts'=>'building_parts.json',
        'activities'=>'activities.json',
        'compliance'=>'compliance.json',
        'defects'=>'defects.json',
        'additional_activities'=>'additional_activities.json',
    ];

    private function __construct(private readonly array $manifest, private readonly array $entries) {}

    public static function open(?string $testDirectory = null): ?self
    {
        $path = $testDirectory ?? self::DEFAULT_DIR;
        if (!is_dir($path)) return null;
        if (is_link($path)) throw new RuntimeException('MJOP_LIBRARY_SYMLINK_DENIED');
        $manifest = json_decode(self::bytes($path.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)
            || ($manifest['format'] ?? null) !== self::FORMAT
            || ($manifest['source_title'] ?? null) !== 'Onderhoudsbibliotheek 2025'
            || !is_array($manifest['counts'] ?? null)
            || !is_array($manifest['quality'] ?? null)
            || !is_array($manifest['policy'] ?? null)) {
            throw new RuntimeException('MJOP_LIBRARY_MANIFEST_UNSUPPORTED');
        }
        foreach (['building_parts','activities','compliance'] as $required) {
            if (!is_int($manifest['counts'][$required] ?? null) || $manifest['counts'][$required] < 0) {
                throw new RuntimeException('MJOP_LIBRARY_REQUIRED_COUNT_INVALID');
            }
        }
        foreach (['defects','additional_activities'] as $optional) {
            if (!isset($manifest['counts'][$optional])) $manifest['counts'][$optional] = 0;
            if (!is_int($manifest['counts'][$optional]) || $manifest['counts'][$optional] < 0) {
                throw new RuntimeException('MJOP_LIBRARY_OPTIONAL_COUNT_INVALID');
            }
        }
        $items = [];
        foreach (self::FILES as $type => $file) {
            $count = $manifest['counts'][$type];
            if ($count === 0 && !is_file($path.'/'.$file)) {
                $items[$type]=[];
                continue;
            }
            $bytes = self::bytes($path.'/'.$file);
            $hash = $manifest[$type.'_sha256'] ?? null;
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
                || !hash_equals($hash, hash('sha256', $bytes))) {
                throw new RuntimeException('MJOP_LIBRARY_CHECKSUM_MISMATCH');
            }
            $rows = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($rows) || !array_is_list($rows) || count($rows) !== $count) {
                throw new RuntimeException('MJOP_LIBRARY_RECORD_COUNT_MISMATCH');
            }
            $seen = [];
            foreach ($rows as $item) {
                if (!is_array($item) || !is_int($item['source_id'] ?? null)
                    || $item['source_id'] < 1 || isset($seen[$item['source_id']])
                    || !is_string($item['name'] ?? ($item['document'] ?? null))) {
                    throw new RuntimeException('MJOP_LIBRARY_RECORD_INVALID');
                }
                $seen[$item['source_id']] = true;
            }
            $items[$type] = $rows;
        }
        if (isset($manifest['counts']['all_activity_records'])
            && $manifest['counts']['all_activity_records']
                !== count($items['activities']) + count($items['additional_activities'])) {
            throw new RuntimeException('MJOP_LIBRARY_ACTIVITY_TOTAL_MISMATCH');
        }
        return new self($manifest, $items);
    }

    private static function bytes(string $path): string
    {
        if (!is_file($path) || is_link($path)) throw new RuntimeException('MJOP_LIBRARY_FILE_MISSING');
        clearstatcache(true, $path);
        $size = filesize($path);
        if (!is_int($size) || $size < 2 || $size > self::MAX_JSON_BYTES) {
            throw new RuntimeException('MJOP_LIBRARY_FILE_SIZE');
        }
        $bytes = file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            throw new RuntimeException('MJOP_LIBRARY_FILE_READ');
        }
        return $bytes;
    }

    public function info(): array
    {
        return [
            'title'=>$this->manifest['source_title'],
            'counts'=>$this->manifest['counts'],
            'quality'=>$this->manifest['quality'],
            'reference_price_year'=>2025, // original library only; MY REV has unknown price level
            'defects_available'=>count($this->entries['defects']) > 0,
            'additional_activities_available'=>count($this->entries['additional_activities']) > 0,
        ];
    }

    /** Search is bounded and returns summaries, not inspectable property facts. */
    public function search(string $type, string $query, int $limit = 24): array
    {
        if (!in_array($type, ['building_parts','activities','additional_activities','defects'], true)) return [];
        $query = trim($query);
        if ($query === '' || mb_strlen($query) > 100) return [];
        $limit = min(max($limit, 1), 40);
        $needle = mb_strtolower($query);
        $matches = [];
        foreach ($this->entries[$type] as $entry) {
            $haystack = mb_strtolower(implode(' ',[
                (string)($entry['name'] ?? ''), (string)($entry['nlsfb'] ?? $entry['code'] ?? ''),
                (string)($entry['building_part_code'] ?? ''),
                (string)($entry['category_name'] ?? ''),
            ]));
            if (!str_contains($haystack, $needle)) continue;
            $matches[] = self::summary($entry, $type);
            if (count($matches) >= $limit) break;
        }
        return $matches;
    }

    public function item(string $type, int $sourceId): ?array
    {
        if (!in_array($type, ['building_parts','activities','additional_activities','defects'], true)
            || $sourceId < 1) return null;
        foreach ($this->entries[$type] as $entry) {
            if ($entry['source_id'] === $sourceId) return self::summary($entry, $type);
        }
        return null;
    }

    private static function summary(array $entry, string $type): array
    {
        $base = [
            'source_id'=>$entry['source_id'],
            'code'=>(string)($entry['nlsfb'] ?? $entry['code'] ?? ''),
            'name'=>(string)($entry['name'] ?? ''),
        ];
        if ($type === 'building_parts') return $base + [
            'unit'=>(string)($entry['unit'] ?? 'st'),
            'category_code'=>(string)($entry['category_code'] ?? ''),
            'mapping_status'=>(string)($entry['nl_sfb_mapping_status'] ?? 'unclassified'),
        ];
        if ($type === 'defects') return $base + [
            'category_code'=>(string)($entry['category_code'] ?? ''),
            'category_name'=>(string)($entry['category_name'] ?? ''),
            'severity_reference'=>$entry['severity_reference'] ?? null,
            'intensity_reference'=>$entry['intensity_reference'] ?? null,
            'extent_percentage_raw'=>$entry['extent_percentage_raw'] ?? null,
            'link_status'=>'manual_nlsfb_mapping_required',
        ];
        return $base + [
            'unit'=>(string)($entry['unit'] ?? ''),
            'rate'=>$entry['rate'] ?? null,
            'cycle_years'=>$entry['cycle_years'] ?? null,
            'start_year'=>$entry['start_year'] ?? null,
            'link_status'=>(string)($entry['link_status'] ?? 'unmapped_no_exact_part'),
            'building_part_code'=>(string)($entry['building_part_code'] ?? ''),
            'vat_rate_code_raw'=>$entry['vat_rate_code_raw'] ?? null,
            'price_year_known'=>$type === 'activities', // base library has explicitly 2025 reference
            'source'=>$type,
        ];
    }
}
