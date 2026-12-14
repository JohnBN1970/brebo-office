<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeNativeProjectAccess.php';
require_once __DIR__.'/../Buildings/OfficeBuildingAudit.php';
require_once __DIR__.'/../Calculation/OfficeCalcProjectScopeRepository.php';

final class OfficeHousingScopeConflict extends DomainException {}
final class OfficeHousingScopeAccessDenied extends DomainException {}

/**
 * Prepares and links existing native project housing scopes only.
 * Never creates calculation identities, versions, financial rows or dwellings.
 * Existing building audit events own the project-context change evidence.
 */
final class OfficeHousingCalculationScopeWriter
{
    public function __construct(private readonly PDO $db) {}

    public static function available(): bool
    {
        return getenv('OFFICE_BASE_PATH') === '/office-test'
            && getenv('OFFICE_HOUSING_TYPE_WRITE_ENABLED') === 'enabled'
            && getenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED') === 'enabled';
    }

    public function revision(int $projectId, int $actorId): string
    {
        $this->authorize($projectId, $actorId);
        return self::token($this->state($projectId));
    }

    public function create(int $projectId, int $housingTypeId, int $actorId, string $expectedRevision): int
    {
        return $this->createMany($projectId, [$housingTypeId], $actorId, $expectedRevision)[$housingTypeId];
    }

    /** A bulk preparation is one transaction; a bad final type cannot leave a partial batch. */
    public function createMany(int $projectId, array $housingTypeIds, int $actorId, string $expectedRevision): array
    {
        if ($housingTypeIds === [] || count($housingTypeIds) > 100) throw new DomainException('Selecteer maximaal 100 woningtypen.');
        $seen = [];
        foreach ($housingTypeIds as $id) {
            if (!is_int($id) || $id < 1 || isset($seen[$id])) throw new DomainException('Ongeldige of dubbele woningtypeselectie.');
            $seen[$id] = true;
        }
        return $this->locked($projectId, $actorId, $expectedRevision, function(array $state) use ($projectId, $actorId, $housingTypeIds): array {
            $types = array_column($state['housing_types'], null, 'housing_type_id');
            $prepared = [];
            foreach ($housingTypeIds as $id) {
                if (!isset($types[$id]) || (int)$types[$id]['active'] !== 1)
                    throw new DomainException('Woningtype hoort niet bij een actief gebouw van dit project.');
                $type = $types[$id];
                $matches = array_values(array_filter($state['scopes'], static fn(array $scope): bool => $scope['scope_kind'] === 'housing_type'
                    && (int)($scope['housing_type_id'] ?? 0) === $id));
                if (count($matches) > 1 || (count($matches) === 1 && (int)$matches[0]['building_id'] !== (int)$type['building_id']))
                    throw new DomainException('De bestaande woningtypescope is niet eenduidig.');
                if ($matches !== []) { $prepared[$id] = (int)$matches[0]['id']; continue; }
                $label = mb_substr('Woningtype '.$type['code'].' · '.$type['name'], 0, 255);
                $q = $this->db->prepare("INSERT INTO office_project_calculation_scopes (project_id,building_id,housing_type_id,scope_kind,scope_label,calc_calculation_id) VALUES (?,?,?,'housing_type',?,NULL)");
                $q->execute([$projectId, $type['building_id'], $id, $label]);
                $scopeId = (int)$this->db->lastInsertId();
                $scope = ['id'=>$scopeId, 'project_id'=>$projectId, 'building_id'=>(int)$type['building_id'],
                    'housing_type_id'=>$id, 'scope_kind'=>'housing_type', 'scope_label'=>$label, 'calc_calculation_id'=>null];
                (new \Brebo\Office\Buildings\OfficeBuildingAudit($this->db))->record((int)$type['building_id'], $actorId, 'updated', 'project', $projectId,
                    ['kind'=>'housing_calculation_scope','scope'=>null], ['kind'=>'housing_calculation_scope','scope'=>$scope]);
                $prepared[$id] = $scopeId;
            }
            return $prepared;
        });
    }

    /** Attach the exact existing Office calculation identity; no copy or implicit grant. */
    public function linkCalculation(int $projectId, int $housingTypeId, int $officeCalculationId, int $actorId, string $expectedRevision): void
    {
        if ($housingTypeId < 1 || $officeCalculationId < 1 || getenv('OFFICE_CALC_HOUSING_LINK_ENABLED') !== 'enabled')
            throw new DomainException('Calculatiekoppeling niet beschikbaar.');
        $this->locked($projectId, $actorId, $expectedRevision, function(array $state) use ($projectId, $housingTypeId, $officeCalculationId, $actorId): array {
            $types = array_column($state['housing_types'], null, 'housing_type_id');
            if (!isset($types[$housingTypeId]) || (int)$types[$housingTypeId]['active'] !== 1)
                throw new DomainException('Woningtype hoort niet bij een actief projectgebouw.');
            $scopes = array_values(array_filter($state['scopes'], static fn(array $scope): bool => $scope['scope_kind'] === 'housing_type'
                && (int)($scope['housing_type_id'] ?? 0) === $housingTypeId));
            if (count($scopes) !== 1 || (int)$scopes[0]['building_id'] !== (int)$types[$housingTypeId]['building_id'])
                throw new DomainException('Bereid eerst precies één scope voor dit woningtype voor.');
            $scope = $scopes[0];
            $access = new \Brebo\Office\Calculation\OfficeCalcProjectScopeRepository($this->db);
            if (!$access->canLaunch($actorId, $projectId, $officeCalculationId))
                throw new OfficeHousingScopeAccessDenied('Geen expliciet bewerkrecht op deze projectcalculatie.');
            $lock = $this->lockSuffix();
            // Lock current identity and explicit permission, not an earlier UI
            // selection. Native project ownership is verified independently.
            $q = $this->db->prepare("SELECT c.id FROM office_calc_calculations c
                INNER JOIN office_calc_project_access g ON g.calculation_id=c.id AND g.project_id=c.project_id
                INNER JOIN office_operator_accounts a ON a.id=g.operator_id AND a.active=1
                INNER JOIN office_project_memberships m ON m.project_id=c.project_id AND m.operator_id=a.id AND m.permission='manage'
                WHERE c.id=? AND c.project_id=? AND g.operator_id=? AND g.permission='manage'".$lock);
            $q->execute([$officeCalculationId, $projectId, $actorId]);
            if ($q->fetchColumn() === false) throw new OfficeHousingScopeAccessDenied('Calculatierecht is intussen ingetrokken.');
            $q = $this->db->prepare('SELECT id FROM office_project_calculation_scopes WHERE calc_calculation_id=?'.$lock);
            $q->execute([$officeCalculationId]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $linkedScope)
                if ((int)$linkedScope !== (int)$scope['id']) throw new DomainException('Deze calculatie is al aan een andere scope gekoppeld.');
            if ($scope['calc_calculation_id'] !== null) {
                if ((int)$scope['calc_calculation_id'] === $officeCalculationId) return [];
                throw new DomainException('Deze woningtypescope heeft al een calculatiekoppeling.');
            }
            $q = $this->db->prepare('UPDATE office_project_calculation_scopes SET calc_calculation_id=? WHERE id=? AND project_id=? AND calc_calculation_id IS NULL');
            $q->execute([$officeCalculationId, $scope['id'], $projectId]);
            if ($q->rowCount() !== 1) throw new OfficeHousingScopeConflict('De woningtypescope is intussen gewijzigd.');
            $after = $scope; $after['calc_calculation_id'] = $officeCalculationId;
            (new \Brebo\Office\Buildings\OfficeBuildingAudit($this->db))->record((int)$scope['building_id'], $actorId, 'linked', 'project', $projectId,
                ['kind'=>'housing_calculation_scope','scope'=>$scope], ['kind'=>'housing_calculation_scope','scope'=>$after]);
            return [];
        });
    }

    private function locked(int $projectId, int $actorId, string $expectedRevision, callable $operation): array
    {
        if ($this->db->inTransaction()) throw new DomainException('Een eigen scopetransactie is vereist.');
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT id FROM office_projects WHERE id=?'.$this->lockSuffix());
            $q->execute([$projectId]);
            if ($q->fetchColumn() === false) throw new OfficeHousingScopeAccessDenied('Project niet beschikbaar.');
            $this->authorize($projectId, $actorId);
            // Hold the exact current membership and active operator until the
            // audited scope write commits; a rendered form is not a grant.
            $q = $this->db->prepare("SELECT m.project_id FROM office_project_memberships m
                INNER JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                WHERE m.project_id=? AND m.operator_id=? AND m.permission='manage'".$this->lockSuffix());
            $q->execute([$projectId, $actorId]);
            if ($q->fetchColumn() === false) throw new OfficeHousingScopeAccessDenied('Projectrecht is intussen ingetrokken.');
            $state = $this->state($projectId, true);
            if (!preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) || !hash_equals(self::token($state), $expectedRevision))
                throw new OfficeHousingScopeConflict('Gebouwen, woningtypen of calculatiekoppelingen zijn intussen gewijzigd. Open de actuele projectpagina en controleer opnieuw.');
            $result = $operation($state);
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function authorize(int $projectId, int $actorId): void
    {
        if (!self::available()) throw new DomainException('Scopebewerking vereist de bestaande test- en auditvrijgave.');
        if (!(new OfficeNativeProjectAccess($this->db))->canManage($actorId, $projectId))
            throw new OfficeHousingScopeAccessDenied('Geen beheerrecht op dit project.');
    }

    private function state(int $projectId, bool $lock = false): array
    {
        $suffix = $lock ? $this->lockSuffix() : '';
        $q = $this->db->prepare('SELECT id,status FROM office_projects WHERE id=?'.$suffix);
        $q->execute([$projectId]); $project = $q->fetch(PDO::FETCH_ASSOC);
        if ($project === false) throw new OfficeHousingScopeAccessDenied('Project niet beschikbaar.');
        $q = $this->db->prepare('SELECT pb.building_id,b.active FROM office_project_buildings pb INNER JOIN office_buildings b ON b.id=pb.building_id WHERE pb.project_id=? ORDER BY pb.building_id'.$suffix);
        $q->execute([$projectId]); $buildings = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $this->db->prepare('SELECT pht.building_id,pht.housing_type_id,pht.dwelling_count,h.code,h.name,b.active
            FROM office_project_housing_types pht
            INNER JOIN office_project_buildings pb ON pb.project_id=pht.project_id AND pb.building_id=pht.building_id
            INNER JOIN office_housing_types h ON h.id=pht.housing_type_id AND h.building_id=pht.building_id
            INNER JOIN office_buildings b ON b.id=pht.building_id
            WHERE pht.project_id=? ORDER BY pht.building_id,pht.housing_type_id'.$suffix);
        $q->execute([$projectId]); $types = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $this->db->prepare('SELECT id,project_id,building_id,housing_type_id,scope_kind,scope_label,calc_calculation_id FROM office_project_calculation_scopes WHERE project_id=? ORDER BY id'.$suffix);
        $q->execute([$projectId]); $scopes = $q->fetchAll(PDO::FETCH_ASSOC);
        // A locking read must use the current audit head as well as current
        // source rows, including a change subsequently restored to its old value.
        $q = $this->db->prepare("SELECT id FROM office_building_audit_events WHERE context_type='project' AND context_id=? ORDER BY id DESC LIMIT 1".$suffix);
        $q->execute([$projectId]);
        return ['project'=>$project,'buildings'=>$buildings,'housing_types'=>$types,'scopes'=>$scopes,'sequence'=>(int)$q->fetchColumn()];
    }

    private static function token(array $state): string { return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)); }
    private function lockSuffix(): string { return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''; }
}
