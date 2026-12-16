<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;
use PDO;
use RuntimeException;

/**
 * Reads map coordinates only for an active Office operator with project manage rights.
 * Coordinates are sourced from active buildings linked to the authorized project.
 */
final class OnSiteOfficeProjectMapRepository {
  public function __construct(private PDO $db) {}

  /** @return array{project_id:string,latitude:float,longitude:float} */
  public function forManager(int $operatorId, int $projectId, ?int $buildingId = null): array {
    if ($operatorId < 1 || $projectId < 1) throw new RuntimeException('office_project_map_access_denied');
    $statement=$this->db->prepare(
      "SELECT p.id, b.latitude, b.longitude
       FROM office_projects p
       INNER JOIN office_project_buildings pb ON pb.project_id=p.id
       INNER JOIN office_buildings b ON b.id=pb.building_id AND b.active=1
       INNER JOIN office_project_memberships m ON m.project_id=p.id
       INNER JOIN office_operator_accounts a ON a.id=m.operator_id
       WHERE p.id=:project_id AND m.operator_id=:operator_id
         AND m.permission='manage' AND a.active=1
         AND b.latitude BETWEEN -90 AND 90 AND b.longitude BETWEEN -180 AND 180
         AND NOT (b.latitude=0 AND b.longitude=0)
         AND (:building_filter IS NULL OR b.id=:building_id)
       ORDER BY b.id LIMIT 1"
    );
    $statement->execute([':project_id'=>$projectId,':operator_id'=>$operatorId, ':building_filter'=>$buildingId, ':building_id'=>$buildingId]);
    $project=$statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($project)) throw new RuntimeException('office_project_map_access_denied');
    return OnSiteOfficeProjectMapSeed::fromAuthorizedProject($project);
  }
}
