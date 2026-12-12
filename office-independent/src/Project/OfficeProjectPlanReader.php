<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use PDO;
use DateTimeImmutable;
use DateTimeZone;

/** Read-only projection. Caller supplies project rows already authorized by Office ACL.
 * Canonical WBS activities take precedence per project; never merge duplicate schedules.
 */
final class OfficeProjectPlanReader {
  private static function hasTable(PDO $db,string $name): bool {
    $q=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $q->execute([$name]);
    return (int)$q->fetchColumn()===1;
  }
  public static function enrich(PDO $db, array $projects): array {
    if ($projects === []) return [];
    $ids=array_values(array_unique(array_filter(array_map(static fn(array $p):int=>(int)($p['id']??0),$projects),static fn(int $id):bool=>$id>0)));
    if($ids===[])return $projects;
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $byProject=[];
    require_once dirname(__DIR__).'/Intake/OfficeMount.php';
    $testMount=\Brebo\Office\Intake\OfficeMount::isTest();
    if($testMount&&getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED')==='enabled'&&self::hasTable($db,'office_project_plan_activities')&&self::hasTable($db,'office_project_wbs_nodes')) {
      $q=$db->prepare("SELECT a.project_id,a.id AS activity_id,a.wbs_node_id,a.code,a.title,a.starts_at,a.ends_at,a.planned_minutes,a.status
        FROM office_project_plan_activities a
        JOIN office_project_wbs_nodes w ON w.project_id=a.project_id AND w.id=a.wbs_node_id
        WHERE a.project_id IN ($placeholders) ORDER BY a.project_id,a.starts_at,a.id LIMIT 10001");
      $q->execute($ids);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
      if(count($rows)>10000)throw new \RuntimeException('Projectplanning scope onvolledig');
      foreach($rows as $item) {
        $id=(int)$item['project_id'];
        // Even a fully cancelled native schedule must not revive obsolete legacy dates.
        $byProject[$id]??=['planning_source'=>'wbs','planned_start'=>null,'planned_end'=>null,'critical_note'=>'',
          'plan_items'=>[],'planning_draft_count'=>0,'planning_missing_dates'=>0,'wbs_planned_minutes'=>0];
        if($item['status']==='cancelled')continue;
        $start=self::dateTime($item['starts_at']);$end=self::dateTime($item['ends_at']);
        $valid=$start!==null&&$end!==null&&$end>$start;
        $item['planned_start']=$valid?$start->format('Y-m-d'):null;
        $item['planned_end']=$valid?$end->format('Y-m-d'):null;
        $item['critical_note']='';
        $byProject[$id]['plan_items'][]=$item;
        $byProject[$id]['wbs_planned_minutes']+=(int)$item['planned_minutes'];
        if($item['status']==='draft')$byProject[$id]['planning_draft_count']++;
        if(!$valid){$byProject[$id]['planning_missing_dates']++;continue;}
        self::extend($byProject[$id],$item);
      }
    }
    // Historical projects without a native WBS plan retain their existing legacy projection.
    $legacyIds=array_values(array_diff($ids,array_keys($byProject)));
    if($legacyIds!==[]&&self::hasTable($db,'office_project_plan_items')) {
      $legacyPlaceholders=implode(',',array_fill(0,count($legacyIds),'?'));
      $q=$db->prepare("SELECT project_id,title,planned_start,planned_end,status,critical_note
        FROM office_project_plan_items WHERE project_id IN ($legacyPlaceholders) ORDER BY project_id,planned_start,id");
      $q->execute($legacyIds);
      foreach($q->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $id=(int)$item['project_id'];
        $byProject[$id]??=['planning_source'=>'legacy','planned_start'=>null,'planned_end'=>null,'critical_note'=>'','plan_items'=>[]];
        $byProject[$id]['plan_items'][]=$item;
        self::extend($byProject[$id],$item);
        if(trim((string)($item['critical_note']??''))!==''&&$byProject[$id]['critical_note']==='')$byProject[$id]['critical_note']=(string)$item['critical_note'];
      }
    }
    // Project-level assignment is not an activity-level match. Keep the two totals separate.
    $assigned=null;
    if($testMount&&getenv('OFFICE_TEST_INZET_SHIFTS_ENABLED')==='enabled'&&getenv('OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED')==='enabled') {
      try {
        if(self::hasTable($db,'office_inzet_shifts')) {
          $q=$db->prepare("SELECT project_id,starts_at,ends_at FROM office_inzet_shifts
            WHERE project_id IN ($placeholders) AND person_id IS NOT NULL AND person_id>0
            AND status IN ('planned','confirmed') ORDER BY project_id,id LIMIT 10001");
          $q->execute($ids);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
          if(count($rows)>10000)throw new \RuntimeException('Arbeidsplanning scope onvolledig');
          $seconds=array_fill_keys($ids,0);
          foreach($rows as $row) {
            $s=self::dateTime($row['starts_at'],true);$e=self::dateTime($row['ends_at'],true);
            if(!$s||!$e||$e<=$s)throw new \RuntimeException('Ongeldige dienstperiode');
            $seconds[(int)$row['project_id']]+=$e->getTimestamp()-$s->getTimestamp();
          }
          $assigned=array_map(static fn($v)=>(int)round($v/60),$seconds);
        }
      } catch(\Throwable $error) {
        error_log('Project arbeidsplanning bron niet beschikbaar: '.get_class($error));
      }
    }
    foreach($projects as &$project) {
      $id=(int)$project['id'];
      if(isset($byProject[$id]))$project=array_merge($project,$byProject[$id]);
      if($testMount&&(isset($byProject[$id])||$assigned!==null))$project['project_assigned_minutes']=$assigned[$id]??null;
    }
    unset($project);
    return $projects;
  }
  private static function dateTime(mixed $value,bool $utc=false): ?DateTimeImmutable {
    if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value))return null;
    $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone($utc?'UTC':'Europe/Brussels'));
    return $d&&$d->format('Y-m-d H:i:s')===$value?$d:null;
  }
  private static function extend(array &$project,array $item): void {
    $s=$item['planned_start']??null;$e=$item['planned_end']??null;
    if(!is_string($s)||!is_string($e)||$s===''||$e===''||$e<$s)return;
    if($project['planned_start']===null||$s<$project['planned_start'])$project['planned_start']=$s;
    if($project['planned_end']===null||$e>$project['planned_end'])$project['planned_end']=$e;
  }
  public static function laborLabel(array $project): string {
    if(!array_key_exists('wbs_planned_minutes',$project)&&!array_key_exists('project_assigned_minutes',$project))return '';
    $format=static fn($minutes)=>$minutes===null?'niet beschikbaar':number_format((int)$minutes/60,2,',','.').' u';
    return 'WBS-uren (incl. concept): '.$format($project['wbs_planned_minutes']??null)
      .' · Toegewezen diensturen: '.$format($project['project_assigned_minutes']??null)
      .' (projectniveau; activiteittoewijzing nog niet gekoppeld)';
  }
}
