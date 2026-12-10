<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use RuntimeException;

/**
 * Read-only expert reference source. No source data is committed to public Git.
 * Never writes a building dossier, changes NEN scores or imports price estimates.
 * The private folder is installed separately by the existing authorized VPS owner.
 */
final class OfficeMaintenanceLibrary
{
    private const DEFAULT_DIR = '/srv/brebo/office-test/private/mjop-library';
    private const FORMAT = 'companycontrol-mjop-source-2025-v1';
    private const MAX_JSON_BYTES = 5000000;
    private const FILES = ['building_parts'=>'building_parts.json','activities'=>'activities.json','compliance'=>'compliance.json'];

    private function __construct(private readonly array $manifest, private readonly array $entries) {}

    public static function open(?string $testDirectory = null): ?self
    {
        $path = $testDirectory ?? self::DEFAULT_DIR;
        if (!is_dir($path)) return null;
        if (is_link($path)) throw new RuntimeException('MJOP_LIBRARY_SYMLINK_DENIED');
        $manifestBytes = self::bytes($path.'/manifest.json');
        $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)
            || ($manifest['format'] ?? null) !== self::FORMAT
            || ($manifest['source_title'] ?? null) !== 'Onderhoudsbibliotheek 2025'
            || !is_array($manifest['counts'] ?? null)
            || !is_array($manifest['quality'] ?? null)
            || ($manifest['counts']['defects'] ?? null) !== 0) {
            throw new RuntimeException('MJOP_LIBRARY_MANIFEST_UNSUPPORTED');
        }
        $items = [];
        foreach (self::FILES as $type => $file) {
            $bytes = self::bytes($path.'/'.$file);
            $hash = $manifest[$type.'_sha256'] ?? null;
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
                || !hash_equals($hash, hash('sha256', $bytes))) {
                throw new RuntimeException('MJOP_LIBRARY_CHECKSUM_MISMATCH');
            }
            $rows = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($rows) || !array_is_list($rows)
                || count($rows) !== ($manifest['counts'][$type] ?? null)) {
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
            'reference_price_year'=>2025,
            'defects_available'=>false,
        ];
    }

    /** Search is deliberately bounded. Catalog suggestions are never inspections. */
    public function search(string $type, string $query, int $limit = 24): array
    {
        if (!in_array($type, ['building_parts','activities'], true)) return [];
        $query = trim($query);
        if ($query === '' || mb_strlen($query) > 100) return [];
        $limit = min(max($limit, 1), 40);
        $needle = mb_strtolower($query);
        $matches = [];
        foreach ($this->entries[$type] as $entry) {
            $haystack = mb_strtolower((string)($entry['name'] ?? '')
                .' '.(string)($entry['nlsfb'] ?? $entry['code'] ?? ''));
            if (!str_contains($haystack, $needle)) continue;
            $matches[] = self::summary($entry, $type);
            if (count($matches) >= $limit) break;
        }
        return $matches;
    }

    public function item(string $type, int $sourceId): ?array
    {
        if (!in_array($type, ['building_parts','activities'], true) || $sourceId < 1) return null;
        foreach ($this->entries[$type] as $entry) {
            if ($entry['source_id'] === $sourceId) return self::summary($entry, $type);
        }
        return null;
    }

    private static function summary(array $entry, string $type): array
    {
        if ($type === 'building_parts') {
            return [
                'source_id'=>$entry['source_id'],
                'code'=>(string)($entry['nlsfb'] ?? ''),
                'name'=>(string)$entry['name'],
                'unit'=>(string)($entry['unit'] ?? 'st'),
                'category_code'=>(string)($entry['category_code'] ?? ''),
                'mapping_status'=>(string)($entry['nl_sfb_mapping_status'] ?? 'unclassified'),
            ];
        }
        return [
            'source_id'=>$entry['source_id'],
            'code'=>(string)($entry['code'] ?? ''),
            'name'=>(string)$entry['name'],
            'unit'=>(string)($entry['unit'] ?? 'st'),
            'rate'=>$entry['rate'] ?? null,
            'cycle_years'=>$entry['cycle_years'] ?? null,
            'start_year'=>$entry['start_year'] ?? null,
            'link_status'=>(string)($entry['link_status'] ?? 'missing_code'),
        ];
    }
}
