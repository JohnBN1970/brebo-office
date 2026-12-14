<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use Brebo\Office\Inzet\OfficeInzetProjectIdentityGuard;

require_once dirname(__DIR__).'/Inzet/OfficeInzetProjectIdentityGuard.php';

/**
 * Read-only FTD project inventory preview. Never creates projects, users or mappings.
 * Caller must provide the configured source identity, verified FTD mappings and
 * the complete canonical project list within the authorized review scope.
 */
final class OfficeFtdProjectImportPreview
{
    public const SCHEMA = 'ftd-project-export/v1';

    private static function positiveInt(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    private static function validInstance(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $value) === 1;
    }

    private static function validName(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= 500
            && !str_contains($value, "\0");
    }

    /** Stable key for the existing verified-project identity guard; IDs alone are unsafe. */
    public static function sourceKey(string $instance, int $id, int $generation): string
    {
        if (!self::validInstance($instance) || $id < 1 || $generation < 1) {
            throw new \InvalidArgumentException('Ongeldige FTD-bronidentiteit');
        }
        return hash('sha256', $instance).':'.$id.':'.$generation;
    }

    private static function fold(string $value): string
    {
        $value = trim($value);
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /**
     * @param list<array{id:int,code:?string,title:string,status:string}> $officeProjects
     * @param list<array{source_instance:string,id:int,generation:int,office_project_id:int}> $verifiedMappings
     * @return array<string,mixed>
     */
    public static function inspect(
        string $json, string $expectedInstance, array $officeProjects, array $verifiedMappings
    ): array {
        if (!self::validInstance($expectedInstance) || strlen($json) > 8 * 1024 * 1024) {
            throw new \InvalidArgumentException('Ongeldige of te grote FTD-export');
        }
        $export = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($export) || ($export['schema'] ?? null) !== self::SCHEMA
            || ($export['source_instance'] ?? null) !== $expectedInstance
            || !is_bool($export['customer_source_available'] ?? null)
            || !is_string($export['exported_at'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\+00:00$/D', $export['exported_at'])
            || !is_array($export['projects'] ?? null) || !array_is_list($export['projects'])
            || ($export['project_count'] ?? null) !== count($export['projects'])
            || count($export['projects']) > 10000) {
            throw new \InvalidArgumentException('Onvolledig of onjuist FTD-exportcontract');
        }
        $targets = [];
        $labels = [];
        foreach ($officeProjects as $row) {
            if (!self::positiveInt($row['id'] ?? null) || isset($targets[$row['id']])
                || !self::validName($row['title'] ?? null) || !array_key_exists('code',$row)
                || ($row['code']!==null && !self::validName($row['code']))
                || !self::validName($row['status'] ?? null)) {
                throw new \InvalidArgumentException('Ongeldig canoniek Office-projectoverzicht');
            }
            $target = ['id'=>$row['id'], 'code'=>$row['code'], 'title'=>$row['title'], 'status'=>$row['status']];
            $targets[$row['id']] = $target;
            $labels[self::fold($row['title'])][] = $row['id'];
        }
        $guardRows = [];
        $priorGenerations = [];
        foreach ($verifiedMappings as $mapping) {
            if (($mapping['source_instance'] ?? null) !== $expectedInstance
                || !self::positiveInt($mapping['id'] ?? null)
                || !self::positiveInt($mapping['generation'] ?? null)
                || !self::positiveInt($mapping['office_project_id'] ?? null)) {
                throw new \InvalidArgumentException('Ongeldige geverifieerde FTD-koppeling');
            }
            $guardRows[] = [
                'source_system'=>'ftd',
                'source_project_id'=>self::sourceKey($expectedInstance, $mapping['id'], $mapping['generation']),
                'office_project_id'=>$mapping['office_project_id'],
            ];
            $priorGenerations[$mapping['id']][$mapping['generation']] = true;
        }
        $verified = OfficeInzetProjectIdentityGuard::validate($guardRows);
        $seenIds = [];
        $seenGenerations = [];
        $results = [];
        $counts = [];
        foreach ($export['projects'] as $row) {
            if (!is_array($row) || !self::positiveInt($row['id'] ?? null)
                || !self::positiveInt($row['generation'] ?? null)
                || isset($seenIds[$row['id']]) || isset($seenGenerations[$row['generation']])
                || !self::validName($row['name'] ?? null) || !is_bool($row['archived'] ?? null)
                || !array_key_exists('customer', $row)) {
                throw new \InvalidArgumentException('Dubbelzinnige FTD-projectregel');
            }
            $id = $row['id'];
            $generation = $row['generation'];
            $seenIds[$id] = $seenGenerations[$generation] = true;
            $customer = $row['customer'];
            if ($customer !== null) {
                if (!$export['customer_source_available'] || !is_array($customer)
                    || !self::positiveInt($customer['id'] ?? null)
                    || !self::validName($customer['name'] ?? null)
                    || !is_bool($customer['archived'] ?? null)) {
                    throw new \InvalidArgumentException('Ongeldige FTD-klantreferentie');
                }
                $customer = ['id'=>$customer['id'], 'name'=>$customer['name'], 'archived'=>$customer['archived']];
            }
            $key = self::sourceKey($expectedInstance, $id, $generation);
            $verifiedTargetId = $verified["ftd\0".$key] ?? null;
            $target = null;
            $candidates = [];
            if ($verifiedTargetId !== null) {
                $target = $targets[$verifiedTargetId] ?? null;
                $state = $target === null ? 'mapping_target_unavailable'
                    : ($row['archived'] ? 'linked_historical' : 'linked');
            } else {
                foreach ($labels[self::fold($row['name'])] ?? [] as $candidateId) {
                    $candidates[] = $targets[$candidateId];
                }
                $state = isset($priorGenerations[$id]) ? 'identity_reused_review'
                    : ($row['archived'] ? 'historical_review'
                        : ($candidates !== [] ? 'candidate_review' : 'new_project_review'));
            }
            $counts[$state] = ($counts[$state] ?? 0) + 1;
            $results[] = [
                'source_instance'=>$expectedInstance, 'source_id'=>$id, 'source_generation'=>$generation,
                'source_project_key'=>$key, 'name'=>$row['name'], 'archived'=>$row['archived'],
                'customer'=>$customer, 'state'=>$state, 'office_project'=>$target,
                'candidates'=>$candidates, 'requires_review'=>!in_array($state, ['linked', 'linked_historical'], true),
            ];
        }
        return [
            'schema'=>self::SCHEMA, 'source_instance'=>$expectedInstance,
            'exported_at'=>$export['exported_at'], 'project_count'=>count($results),
            'customer_source_available'=>$export['customer_source_available'],
            'counts'=>$counts, 'projects'=>$results, 'write_allowed'=>false,
        ];
    }
}
