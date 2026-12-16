<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeCalcQuantityControl.php';
require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcDealBuildingResolver.php';
require_once __DIR__.'/../Project/OfficeCalcBuildingTruthReader.php';
require_once __DIR__.'/../Project/OfficeCalcHousingQuantityReader.php';
require_once __DIR__.'/../Project/OfficeBuildingElementRepository.php';
require_once __DIR__.'/../Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/../Buildings/OfficeBuildingDwellingRepository.php';

/**
 * Read-only adapter for native Office scope identities and physical quantities.
 * Building-element totals are never silently reinterpreted as per-home values.
 * Project per-home lines retain their own canonical scope, without copy records.
 */
final class OfficeCalcTypedQuantitySource
{
    public function __construct(private readonly PDO $db) {}

    public function forDraft(int $draft, int $actor, callable $rights): array
    {
        (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
        $query = $this->db->prepare('SELECT opportunity_id FROM office_calc_crm_drafts WHERE id=?');
        $query->execute([$draft]);
        $deal = (int)$query->fetchColumn();
        $result = ['context' => ['kind' => 'deal', 'draft_id' => $draft, 'deal_id' => $deal],
            'buildings' => [], 'scopes' => [], 'lines' => [], 'notices' => []];
        if (getenv('OFFICE_CALC_BUILDING_CONTEXT_ENABLED') !== 'enabled') {
            $result['notices'][] = 'Gebouwcontext is nog niet vrijgegeven.';
            return self::finish($result);
        }
        $ids = (new OfficeCalcDealBuildingResolver($this->db, getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED') === 'enabled'))->resolveAll($deal);
        $reader = new \Brebo\Office\Project\OfficeCalcBuildingTruthReader($this->db);
        $elements = new \Brebo\Office\Project\OfficeBuildingElementRepository($this->db);
        foreach ($ids as $id) {
            $building = $reader->forBuilding($id);
            if ($building === null) throw new DomainException('Gekoppeld gebouw is niet beschikbaar.');
            $building = $this->withDwellingCounts($building, $actor);
            $result['buildings'][] = $building;
            if (getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED') !== 'enabled') continue;
            $types = [];
            foreach ($building['housing_types'] as $type) $types[$type['id']] = $type;
            foreach ($elements->forBuilding($id) as $element) {
                $typeId = $element['housing_type_id'] === null ? null : (int)$element['housing_type_id'];
                $row = [
                    'building_id' => $id, 'building_name' => $building['name'],
                    'housing_type_id' => $typeId, 'housing_type_name' => $typeId === null ? '' : $types[$typeId]['name'],
                    'mark' => (string)$element['element_code'], 'description' => (string)$element['description'],
                    'unit' => OfficeCalcQuantityControl::unit($element['unit']),
                    'quantity' => OfficeCalcQuantityControl::quantity($element['quantity']),
                    'basis' => 'scope_total', 'quantity_per_dwelling' => null, 'dwelling_count' => null,
                    'source_kind' => 'building_element', 'element_id' => (int)$element['id'],
                    'revision' => (int)$element['revision'], 'source_ref' => 'office:building-element:'.$element['id'].'@'.$element['revision'],
                    'measurement_source_kind' => (string)$element['source_kind'],
                    'measurement_source_reference' => $element['source_reference'] === null ? null : (string)$element['source_reference'],
                ];
                $row['key'] = OfficeCalcQuantityControl::key($row);
                $result['lines'][] = $row;
            }
        }
        if ($ids === []) $result['notices'][] = 'Geen eenduidige gebouwen gekoppeld aan deze Deal.';
        if (getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED') !== 'enabled') $result['notices'][] = 'Bouwdelenregister is nog niet vrijgegeven.';
        $result['notices'][] = 'Bouwdeelhoeveelheden zijn totalen voor het gebouw of woningtype. Deze worden niet opnieuw met het aantal woningen vermenigvuldigd.';
        return self::finish($result);
    }

    /** Native project membership is mandatory even if the caller knows a scope ID. */
    public function forProject(int $project, int $actor, ?int $scopeId = null): array
    {
        if (!(new \Brebo\Office\Project\OfficeNativeProjectAccess($this->db))->canRead($actor, $project))
            throw new DomainException('Geen toegang tot deze projectscope.');
        if ($scopeId !== null && $scopeId < 1) throw new DomainException('Ongeldige deelcalculatiescope.');
        $result = ['context' => ['kind' => 'project', 'project_id' => $project, 'scope_id' => $scopeId],
            'buildings' => [], 'scopes' => [], 'lines' => [], 'notices' => []];
        if (!$this->hasTables(['office_project_buildings', 'office_project_housing_types', 'office_housing_types',
            'office_project_calculation_scopes', 'office_scope_quantity_lines'])) {
            $result['notices'][] = 'Woningtypehoeveelheden zijn nog niet beschikbaar.';
            return self::finish($result);
        }
        $buildings = (new \Brebo\Office\Project\OfficeCalcBuildingTruthReader($this->db))->forProject($project)['buildings'];
        $byId = [];
        foreach ($buildings as $building) {
            $building['building_id'] = $building['id'];
            unset($building['id']);
            $building = $this->withDwellingCounts($building, $actor);
            $byId[$building['building_id']] = $building;
            $result['buildings'][] = $building;
        }
        $scopes = (new \Brebo\Office\Project\OfficeCalcHousingQuantityReader($this->db))->forProject($project)['scopes'];
        if ($scopeId !== null) {
            $scopes = array_values(array_filter($scopes, static fn(array $scope): bool => $scope['scope_id'] === $scopeId));
            if ($scopes === []) throw new DomainException('Deelcalculatiescope hoort niet bij dit project.');
        }
        $physicalScopes = [];
        foreach ($scopes as $scope) {
            $building = $byId[$scope['building_id']] ?? null;
            if ($building === null || $scope['dwelling_count'] < 0) throw new DomainException('Onvolledige woningtypescope.');
            $result['scopes'][] = [
                'scope_id' => $scope['scope_id'], 'building_id' => $scope['building_id'], 'housing_type_id' => $scope['housing_type_id'],
                'dwelling_count' => $scope['dwelling_count'], 'calculation_id' => $scope['calculation_id'],
            ];
            foreach ($scope['lines'] as $line) {
                $perHome = OfficeCalcQuantityControl::quantity($line['quantity_per_dwelling']);
                $row = [
                    'building_id' => $scope['building_id'], 'building_name' => $building['name'],
                    'housing_type_id' => $scope['housing_type_id'], 'housing_type_name' => $scope['housing_name'],
                    'mark' => $line['code'], 'description' => $line['description'],
                    'unit' => OfficeCalcQuantityControl::unit($line['unit']),
                    'quantity' => bcmul($perHome, (string)$scope['dwelling_count'], 4),
                    'basis' => 'per_dwelling', 'quantity_per_dwelling' => $perHome, 'dwelling_count' => $scope['dwelling_count'],
                    'source_kind' => 'project_housing_scope', 'scope_id' => $scope['scope_id'],
                    'calculation_id' => $scope['calculation_id'],
                    'source_ref' => 'office:project-scope:'.$scope['scope_id'].':'.$line['code'],
                ];
                $row['key'] = OfficeCalcQuantityControl::key($row);
                // Several calculation scopes may be alternatives for the same
                // type. Without an explicit selection they are not additive.
                if (isset($physicalScopes[$row['key']]))
                    throw new DomainException('Meerdere deelcalculaties bevatten hetzelfde woningtype en merk. Kies één deelcalculatiescope.');
                $physicalScopes[$row['key']] = $scope['scope_id'];
                $result['lines'][] = $row;
            }
        }
        $result['notices'][] = 'Per-woninghoeveelheden gebruiken het vastgelegde projectaantal. Het gebouwregister bevat alle actieve woningen; een projectselectie van concrete woningen is niet vastgelegd.';
        return self::finish($result);
    }

    private function withDwellingCounts(array $building, int $actor): array
    {
        $building['concrete_dwelling_count'] = null;
        $building['untyped_dwelling_count'] = null;
        $building['count_status'] = 'unavailable';
        $building['dwellings'] = [];
        foreach ($building['housing_types'] as &$type) $type['concrete_dwelling_count'] = null;
        unset($type);
        if (getenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED') !== 'enabled'
            || getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED') !== 'enabled') return $building;
        // An unauthorized empty listing must not become a claimed zero homes.
        $query = $this->db->prepare('SELECT 1 FROM office_building_register_grants g
            INNER JOIN office_buildings b ON b.id=g.building_id AND b.active=1
            INNER JOIN office_operator_accounts a ON a.id=g.operator_id AND a.active=1
            WHERE g.building_id=? AND g.operator_id=?');
        $query->execute([$building['building_id'], $actor]);
        if ($query->fetchColumn() === false) {
            $building['count_status'] = 'not_authorized';
            return $building;
        }
        $building['count_status'] = 'verified';
        $building['concrete_dwelling_count'] = 0;
        $building['untyped_dwelling_count'] = 0;
        $counts = [];
        foreach ((new \Brebo\Office\Buildings\OfficeBuildingDwellingRepository($this->db))->listing($actor, $building['building_id']) as $dwelling) {
            if ((int)$dwelling['active'] !== 1) continue;
            $type = $dwelling['housing_type_id'] === null ? null : (int)$dwelling['housing_type_id'];
            $building['dwellings'][] = ['id' => (int)$dwelling['id'], 'code' => (string)$dwelling['dwelling_code'], 'housing_type_id' => $type,
                'housing_type_name' => $dwelling['housing_type_name'] === null ? null : (string)$dwelling['housing_type_name']];
            $building['concrete_dwelling_count']++;
            if ($type === null || $dwelling['housing_type_name'] === null) $building['untyped_dwelling_count']++;
            else $counts[$type] = ($counts[$type] ?? 0) + 1;
        }
        foreach ($building['housing_types'] as &$type) $type['concrete_dwelling_count'] = $counts[$type['id']] ?? 0;
        unset($type);
        return $building;
    }

    private function hasTables(array $names): bool
    {
        $marks = implode(',', array_fill(0, count($names), '?'));
        $sql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ($marks)"
            : "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ($marks)";
        $query = $this->db->prepare($sql);
        $query->execute($names);
        return (int)$query->fetchColumn() === count($names);
    }

    private static function finish(array $result): array
    {
        $result['source_hash'] = hash('sha256', json_encode([$result['context'], $result['buildings'], $result['scopes'], $result['lines']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $result;
    }
}
