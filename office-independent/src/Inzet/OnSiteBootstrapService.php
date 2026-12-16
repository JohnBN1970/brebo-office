<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use RuntimeException;

/** Authenticated, read-only OnSite project/zone bootstrap. */
final class OnSiteBootstrapService {
  public function __construct(private OnSiteDeviceTokenRepository $devices) {}

  /** @param \Closure(string):array $assignments */
  public function bootstrap(string $deviceToken, \Closure $assignments, ?\Closure $workspace = null): array {
    $employeeId = $this->devices->resolveEmployee($deviceToken);
    if ($employeeId === null) {
      return ['status'=>401,'body'=>['ok'=>false,'error'=>'device_not_linked']];
    }
    $zones = $assignments($employeeId);
    if (!is_array($zones)) throw new RuntimeException('Invalid bootstrap assignments');
    $projects = [];
    // The deployed endpoint always supplies the canonical workspace projection.
    // The optional argument preserves historical zone-only fixture callers.
    $employee = ['id'=>$employeeId,'display_name'=>$employeeId,'language'=>'nl'];
    if ($workspace !== null) {
      $snapshot=$workspace($employeeId);
      $employee=$snapshot['employee']??null;
      if (!is_array($employee)||($employee['id']??null)!==$employeeId
        ||!is_string($employee['display_name']??null)||trim($employee['display_name'])===''
        ||!is_string($employee['language']??null)||!is_array($snapshot['projects']??null)) {
        throw new RuntimeException('Invalid employee workspace');
      }
      foreach ($snapshot['projects'] as $project) {
        if (!is_array($project)||!is_string($project['id']??null)||!preg_match('/^[1-9][0-9]{0,18}$/D',$project['id'])
          ||!is_string($project['name']??null)||trim($project['name'])===''||isset($projects[$project['id']])) {
          throw new RuntimeException('Invalid project assignment');
        }
        $projects[$project['id']]=['id'=>$project['id'],'name'=>$project['name'],'zones'=>[]];
      }
    }
    foreach ($zones as $zone) {
      if (!is_array($zone)
        || !isset($zone['project_id'],$zone['zone_id'],$zone['zone_name'],$zone['latitude'],$zone['longitude'],$zone['radius_metres'])
        || !is_string($zone['project_id']) || !is_string($zone['zone_id'])
        || !preg_match('/^[1-9][0-9]{0,18}$/D',$zone['project_id'])
        || !preg_match('/^[1-9][0-9]{0,18}$/D',$zone['zone_id'])
        || !is_string($zone['zone_name']) || trim($zone['zone_name']) === ''
        || !is_numeric($zone['latitude']) || !is_numeric($zone['longitude']) || !is_numeric($zone['radius_metres'])) {
        throw new RuntimeException('Unverified bootstrap assignment');
      }
      $lat = (float)$zone['latitude'];
      $lon = (float)$zone['longitude'];
      $radius = (float)$zone['radius_metres'];
      if (!is_finite($lat) || !is_finite($lon) || !is_finite($radius)
        || abs($lat) > 90 || abs($lon) > 180 || $radius <= 0 || $radius > 1000) {
        throw new RuntimeException('Invalid bootstrap geometry');
      }
      $projectId = $zone['project_id'];
      if (!isset($projects[$projectId])) {
        if($workspace!==null)throw new RuntimeException('Zone without current project assignment');
        $projects[$projectId] = ['id'=>$projectId,'name'=>$projectId,'zones'=>[]];
      }
      $projects[$projectId]['zones'][] = [
        'id'=>$zone['zone_id'],
        'name'=>$zone['zone_name'],
        'latitude'=>$lat,
        'longitude'=>$lon,
        'radius_metres'=>$radius,
      ];
    }
    return ['status'=>200,'body'=>[
      'ok'=>true,
      'employee'=>$employee,
      'projects'=>array_values($projects),
    ]];
  }
}
