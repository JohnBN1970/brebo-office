<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;
use JsonException;

final class OfficeCalcHistoricalRecipeProposals
{
    private const FILE = '/var/lib/brebo/office-test-recipe-review/recipe-proposals.jsonl';
    private const MAX_BYTES = 8388608;

    public static function forDraft(int $actor, int $draft, ?OfficeCalcDraftCollaboration $collaboration): ?array
    {
        if (getenv('OFFICE_BASE_PATH') !== '/office-test' || $collaboration === null) {
            return null;
        }
        $binding = (string) getenv('OFFICE_TEST_HISTORICAL_RECIPE_BATCH');
        if (!preg_match('/^([1-9][0-9]*):([1-9][0-9]*):([a-f0-9]{64})$/D', $binding, $match)
            || $match[1] !== (string) $actor || $match[2] !== (string) $draft
            || !$collaboration->owns($actor, $draft)) {
            return null;
        }

        clearstatcache(true, self::FILE);
        if (realpath(self::FILE) !== self::FILE || !is_readable(self::FILE)) {
            throw new DomainException('De historische receptbron is tijdelijk niet beschikbaar.');
        }
        $stream = fopen(self::FILE, 'rb');
        if ($stream === false) {
            throw new DomainException('De historische receptbron is tijdelijk niet beschikbaar.');
        }
        try {
            $stat = fstat($stream);
            if ($stat === false || $stat['uid'] !== 0 || ($stat['mode'] & 0170000) !== 0100000
                || ($stat['mode'] & 0037) !== 0 || $stat['size'] > self::MAX_BYTES) {
                throw new DomainException('De historische receptbron heeft ongeldige bestandsrechten of grootte.');
            }
            $raw = stream_get_contents($stream, self::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($raw === false || strlen($raw) > self::MAX_BYTES || !hash_equals($match[3], hash('sha256', $raw))) {
            throw new DomainException('De historische receptbron is gewijzigd. Laat de batch opnieuw controleren.');
        }
        return ['sha256' => $match[3], 'proposals' => self::parse($raw)];
    }

    /** Return editor metadata only. Candidate IDs and project source rows stay in the private batch. */
    public static function parse(string $raw): array
    {
        $proposals = [];
        $instances = [];
        foreach (explode("\n", rtrim($raw, "\r\n")) as $line) {
            try {
                $item = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new DomainException('Ongeldige historische receptbron.');
            }
            $id = $item['recipe_proposal_id'] ?? null;
            $name = $item['name_proposed'] ?? null;
            $discipline = $item['discipline_proposed'] ?? null;
            $unit = $item['proposed_unit'] ?? null;
            if (($item['schema'] ?? null) !== 'historical_calc_recipe_proposal_v1'
                || ($item['review_status'] ?? null) !== 'requires_human_review'
                || ($item['revision'] ?? null) !== 1 || ($item['lines'] ?? null) !== []
                || ($item['approved'] ?? null) !== false || ($item['executable'] ?? null) !== false
                || ($item['canonical_import_allowed'] ?? null) !== false
                || !is_string($id) || !preg_match('/^hist-calc-[a-f0-9]{64}$/D', $id)
                || !is_string($name) || trim($name) === '' || strlen($name) > 960
                || !is_string($discipline) || !preg_match('/^[a-z_]{1,60}$/D', $discipline)
                || !in_array($unit, ['st','m','m2','m3','kg','uur','dag','l','set'], true)
                || isset($proposals[$id]) || count($proposals) >= 1000) {
                throw new DomainException('Ongeldige of dubbele historische receptbron.');
            }
            $instance = 'hrp-' . substr(hash('sha256', $id), 0, 28);
            if (isset($instances[$instance])) {
                throw new DomainException('Dubbel historisch receptnummer.');
            }
            $instances[$instance] = true;
            $proposals[$id] = ['id' => $id, 'instance' => $instance, 'name' => $name, 'discipline' => $discipline, 'unit' => $unit];
        }
        uasort($proposals, static fn(array $a, array $b): int => [$a['discipline'], $a['name'], $a['id']] <=> [$b['discipline'], $b['name'], $b['id']]);
        return $proposals;
    }

    public static function verifyApplication(?array $batch, mixed $request, string $instance, array $source, mixed $lines): array
    {
        $id = is_array($request) ? ($request['proposal_id'] ?? null) : null;
        $proposal = is_string($id) ? ($batch['proposals'][$id] ?? null) : null;
        if ($proposal === null || ($request['confirmed'] ?? null) !== '1'
            || !is_string($request['batch_sha256'] ?? null) || !hash_equals($batch['sha256'], $request['batch_sha256'])
            || $instance !== $proposal['instance'] || ($source['unit'] ?? null) !== $proposal['unit']
            || !is_array($lines) || $lines === []) {
            throw new DomainException('Controleer de historische receptbron, de meeteenheid en de nieuwe receptregels.');
        }
        foreach ($lines as $line) {
            if (!is_string($line['norm_source'] ?? null) || trim($line['norm_source']) === '') {
                throw new DomainException('Vul voor elke receptregel de gecontroleerde normbron in.');
            }
        }
        return ['proposal_id' => $id, 'batch_sha256' => $batch['sha256'], 'revision' => 1];
    }
}
