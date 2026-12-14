<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/OfficeMaintenanceAccess.php';
require_once __DIR__ . '/OfficeMaintenanceInput.php';
require_once __DIR__ . '/OfficeMaintenancePlan.php';
require_once __DIR__ . '/OfficeMaintenancePhotos.php';
require_once __DIR__ . '/OfficeMaintenanceReport.php';
require_once __DIR__ . '/OfficeMaintenanceReportArchive.php';

/** Revisioned building dossier and immutable report snapshots; no browser storage. */
final class OfficeMaintenanceRepository
{
    private readonly OfficeMaintenanceAccess $access;
    public function __construct(private readonly PDO $db) { $this->access = new OfficeMaintenanceAccess($db); }

    public function load(int $actor, int $buildingId): array
    {
        $this->access->require($actor, $buildingId);
        $q = $this->db->prepare('SELECT revision,payload,updated_at FROM office_maintenance_dossiers WHERE building_id=?');
        $q->execute([$buildingId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['revision'=>0, 'dossier'=>OfficeMaintenanceInput::defaults((int)date('Y')), 'updated_at'=>null];
        return ['revision'=>(int)$row['revision'], 'dossier'=>json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR), 'updated_at'=>$row['updated_at']];
    }

    public function save(int $actor, int $buildingId, array $dossier, int $expectedRevision, string $action): int
    {
        $this->access->require($actor, $buildingId, true);
        if ($expectedRevision < 0 || !preg_match('/^(?:save_(?:settings|policy|element|defect|measure|allocation|scenario|factor|year_advice|optimization|dmjop_energy|dmjop_asset|dmjop_funding)|archive_item|restore_revision)$/D', $action)) throw new DomainException('Ongeldige wijziging.');
        $dossier = OfficeMaintenanceInput::validate($dossier);
        $this->access->validateReferences($buildingId, $dossier);
        // A saved dossier must remain calculable in every saved scenario.
        OfficeMaintenancePlan::compare($dossier);
        $json = self::encode($dossier);
        if ($this->db->inTransaction()) throw new RuntimeException('Nested maintenance transaction.');
        $this->db->beginTransaction();
        try {
            $this->lockBuilding($actor, $buildingId);
            $q = $this->db->prepare('SELECT revision FROM office_maintenance_dossiers WHERE building_id=?');
            $q->execute([$buildingId]);
            $prior = $q->fetchColumn();
            if (($prior === false ? 0 : (int)$prior) !== $expectedRevision) throw new DomainException('Revisieconflict: het dossier is inmiddels gewijzigd. Herlaad voordat wijzigingen worden opgeslagen.');
            $revision = $expectedRevision + 1;
            if ($prior === false) {
                $q = $this->db->prepare('INSERT INTO office_maintenance_dossiers (building_id,revision,payload,created_by_operator_id,updated_by_operator_id) VALUES (?,?,?,?,?)');
                $q->execute([$buildingId, $revision, $json, $actor, $actor]);
            } else {
                $q = $this->db->prepare('UPDATE office_maintenance_dossiers SET revision=?,payload=?,updated_by_operator_id=?,updated_at=CURRENT_TIMESTAMP WHERE building_id=? AND revision=?');
                $q->execute([$revision, $json, $actor, $buildingId, $expectedRevision]);
                if ($q->rowCount() !== 1) throw new DomainException('Revisieconflict.');
            }
            $q = $this->db->prepare('INSERT INTO office_maintenance_revisions (building_id,revision,payload,action,actor_operator_id) VALUES (?,?,?,?,?)');
            $q->execute([$buildingId, $revision, $json, $action, $actor]);
            $this->db->commit();
            return $revision;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function lockBuilding(int $actor, int $buildingId): void
    {
        $suffix = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $q = $this->db->prepare('SELECT id FROM office_buildings WHERE id=?' . $suffix);
        $q->execute([$buildingId]);
        if ($q->fetchColumn() === false) throw new DomainException('Gebouw niet gevonden.');
        $this->access->require($actor, $buildingId, true);
    }

    public function history(int $actor, int $buildingId): array
    {
        $this->access->require($actor, $buildingId);
        $q = $this->db->prepare('SELECT revision,action,actor_operator_id,created_at FROM office_maintenance_revisions WHERE building_id=? ORDER BY revision DESC LIMIT 100');
        $q->execute([$buildingId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function restore(int $actor, int $buildingId, int $sourceRevision, int $expectedRevision): int
    {
        $this->access->require($actor, $buildingId, true);
        $q = $this->db->prepare('SELECT payload FROM office_maintenance_revisions WHERE building_id=? AND revision=?');
        $q->execute([$buildingId, $sourceRevision]);
        $payload = $q->fetchColumn();
        if (!is_string($payload)) throw new DomainException('Historische revisie niet gevonden.');
        return $this->save($actor, $buildingId, json_decode($payload, true, 64, JSON_THROW_ON_ERROR), $expectedRevision, 'restore_revision');
    }

    public function preview(int $actor, int $buildingId, string $scenarioId, array $scope = []): array
    {
        $building = $this->access->require($actor, $buildingId);
        $state = $this->load($actor, $buildingId);
        return $this->snapshot($actor, $building, $state, $scenarioId, $scope);
    }

    private function snapshot(int $actor, array $building, array $state, string $scenarioId, array $scope, bool $requireAllPhotos=false): array
    {
        $plan = OfficeMaintenancePlan::build($state['dossier'], $scenarioId, $scope);
        $photos = (new OfficeMaintenancePhotos($this->db))->capture($actor, (int)$building['id'], $state['dossier'], $plan, $requireAllPhotos);
        $snapshot = [
            'building'=>$building, 'dossier'=>$state['dossier'], 'revision'=>$state['revision'],
            'scenario_id'=>$scenarioId, 'scope'=>$scope,
            'plan'=>$plan, 'photos'=>$photos,
            'comparison'=>OfficeMaintenancePlan::compare($state['dossier'], $scope),
            'generated_at'=>gmdate('c'), 'generated_by'=>(string)$actor, 'report_id'=>'', 'status'=>'concept',
        ];
        $snapshot['narrative']=OfficeMaintenanceReport::narrative($snapshot);
        return $snapshot;
    }

    public function issue(int $actor, int $buildingId, int $expectedRevision, string $scenarioId, array $scope = [], ?array $editorial=null): string
    {
        $this->access->require($actor, $buildingId, true);
        if ($expectedRevision < 1) throw new DomainException('Sla het onderhoudsdossier op voordat een rapport wordt vastgelegd.');
        $this->db->beginTransaction();
        try {
            $this->lockBuilding($actor, $buildingId);
            $state = $this->load($actor, $buildingId);
            if ($state['revision'] !== $expectedRevision) throw new DomainException('Revisieconflict: maak een nieuw rapport van de actuele revisie.');
            $snapshot = $this->snapshot($actor, $this->access->require($actor, $buildingId), $state, $scenarioId, $scope, true);
            if($editorial!==null)$snapshot=OfficeMaintenanceReport::withText($snapshot,$editorial);
            $id = 'MJOP-' . gmdate('Ymd') . '-' . bin2hex(random_bytes(8));
            $snapshot['report_id'] = $id;
            $snapshot['status'] = 'vastgesteld';
            if(OfficeMaintenanceReportArchive::enabled()){
                $bytes=OfficeMaintenanceReport::pdf($snapshot);
                $snapshot['pdf_archive']=(new OfficeMaintenanceReportArchive($this->db))->store($actor,$buildingId,$snapshot,$bytes);
            }
            $json = self::encode($snapshot, 12000000);
            $q = $this->db->prepare('INSERT INTO office_maintenance_reports (report_id,building_id,dossier_revision,scenario_id,snapshot,sha256,created_by_operator_id) VALUES (?,?,?,?,?,?,?)');
            $q->execute([$id, $buildingId, $expectedRevision, $scenarioId, $json, hash('sha256',$json), $actor]);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function reports(int $actor, int $buildingId): array
    {
        $this->access->require($actor, $buildingId);
        $q = $this->db->prepare('SELECT report_id,dossier_revision,scenario_id,sha256,created_by_operator_id,created_at FROM office_maintenance_reports WHERE building_id=? ORDER BY created_at DESC,report_id DESC LIMIT 100');
        $q->execute([$buildingId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function report(int $actor, int $buildingId, string $reportId): array
    {
        $this->access->require($actor, $buildingId);
        if (!preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D', $reportId)) throw new DomainException('Rapport niet gevonden.');
        $q = $this->db->prepare('SELECT snapshot,sha256 FROM office_maintenance_reports WHERE report_id=? AND building_id=?');
        $q->execute([$reportId, $buildingId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('Rapport niet gevonden.');
        if (!hash_equals($row['sha256'], hash('sha256', $row['snapshot']))) throw new RuntimeException('MAINTENANCE_REPORT_INTEGRITY_FAILED');
        return json_decode($row['snapshot'], true, 64, JSON_THROW_ON_ERROR);
    }

    /** Always return the originally stored bytes if an archive exists. Older
     * snapshots remain readable, but were not byte-fixed at original creation.
     */
    public function reportPdf(int $actor,int $buildingId,string $reportId):string
    {
        $snapshot=$this->report($actor,$buildingId,$reportId);
        if(array_key_exists('pdf_archive',$snapshot))return (new OfficeMaintenanceReportArchive($this->db))->read($actor,$buildingId,$snapshot);
        return OfficeMaintenanceReport::pdf($snapshot);
    }

    private static function encode(array $data, int $max = 2000000): string
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > $max) throw new DomainException('Onderhoudsdossier is te groot.');
        return $json;
    }
}
