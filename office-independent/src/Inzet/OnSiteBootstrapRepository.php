<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use RuntimeException;

/**
 * Read-only Office assignments for a device-authenticated person.
 * Zones are sourced exclusively from the trusted canonical projection.
 */
final class OnSiteBootstrapRepository {
  public function __construct(private PDO $db) {}

  /** All active employee assignments, also projects without any clock zone. */
  public function workspace(string $employeeId, bool $personnelDetailsVerified): array {
    if (!preg_match('/^[1-9][0-9]{0,18}$/D',$employeeId)) throw new RuntimeException('Invalid verified employee');
    $profile = $this->db->prepare('SELECT CAST(p.id AS CHAR) AS id,p.display_name'.($personnelDetailsVerified?',d.preferred_language':'').'
      FROM office_inzet_people p'.($personnelDetailsVerified?' LEFT JOIN office_inzet_personnel_details d ON d.person_id=p.id':'').'
      WHERE p.id=? AND p.active=1');
    $profile->execute([$employeeId]);
    $employee=$profile->fetch(PDO::FETCH_ASSOC);
    if (!$employee || trim((string)$employee['display_name'])==='') throw new RuntimeException('Employee workspace unavailable');
    $language=$employee['preferred_language']??'nl';
    if (!is_string($language)||strlen($language)>8||!preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D',$language)) $language='nl';
    $projects=$this->db->prepare('SELECT DISTINCT CAST(pr.id AS CHAR) AS id,pr.title AS name
      FROM office_inzet_project_team t JOIN office_projects pr ON pr.id=t.project_id
      JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1
      WHERE t.person_id=? ORDER BY pr.title,pr.id LIMIT 201');
    $projects->execute([$employeeId]);$rows=$projects->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)>200)throw new RuntimeException('Workspace assignment limit');
    return ['employee'=>['id'=>$employeeId,'display_name'=>$employee['display_name'],'language'=>$language],'projects'=>$rows];
  }

  /** @return array<int,array<string,mixed>> */
  public function forEmployee(string $employeeId, bool $nativeBuildingZones = false): array {
    if (!preg_match('/^[1-9][0-9]{0,18}$/D', $employeeId)) {
      throw new RuntimeException('Invalid verified employee');
    }
    if ($nativeBuildingZones) {
      $statement = $this->db->prepare('SELECT DISTINCT CAST(t.project_id AS CHAR) AS project_id,
        CAST(z.id AS CHAR) AS zone_id, z.zone_name, z.latitude, z.longitude, z.radius_metres
        FROM office_inzet_project_team t
        INNER JOIN office_projects pr ON pr.id = t.project_id
        INNER JOIN office_inzet_people p ON p.id = t.person_id AND p.active = 1
        INNER JOIN office_project_buildings b ON b.project_id = t.project_id
        INNER JOIN office_buildings building ON building.id = b.building_id AND building.active = 1
        INNER JOIN office_building_zones z ON z.building_id = building.id AND z.active = 1
        WHERE t.person_id = ?
          AND z.latitude BETWEEN -90 AND 90 AND z.longitude BETWEEN -180 AND 180
          AND z.radius_metres > 0 AND z.radius_metres <= 1000
          AND z.zone_name IS NOT NULL AND CHAR_LENGTH(TRIM(z.zone_name)) > 0
        ORDER BY project_id, zone_id');
      $statement->execute([$employeeId]);
      return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
    $statement = $this->db->prepare(
      'SELECT DISTINCT CAST(t.project_id AS CHAR) AS project_id,
              CAST(z.zone_id AS CHAR) AS zone_id,
              z.zone_name, z.latitude, z.longitude, z.radius_metres
       FROM office_inzet_project_team t
       INNER JOIN office_inzet_people p ON p.id = t.person_id AND p.active = 1
       INNER JOIN office_onsite_canonical_zones z ON z.project_id = t.project_id AND z.active = 1
         AND z.synchronized_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
         AND z.latitude BETWEEN -90 AND 90
         AND z.longitude BETWEEN -180 AND 180
         AND z.radius_metres > 0 AND z.radius_metres <= 5000
         AND z.zone_name IS NOT NULL AND CHAR_LENGTH(TRIM(z.zone_name)) > 0
       WHERE t.person_id = ?
       ORDER BY project_id, zone_id'
    );
    $statement->execute([$employeeId]);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
