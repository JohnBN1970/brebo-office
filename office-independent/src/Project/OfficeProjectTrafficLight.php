<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

/** Read-only traffic light; unknown planning never becomes green. */
final class OfficeProjectTrafficLight {
  public static function assess(array $project): array {
    $status = strtolower(trim((string)($project['status'] ?? '')));
    $critical = [];
    $attention = [];
    foreach (($project['plan_items'] ?? []) as $phase) {
      $state = strtolower(trim((string)($phase['status'] ?? '')));
      $note = trim((string)($phase['critical_note'] ?? ''));
      $title = trim((string)($phase['title'] ?? 'Planningsfase'));
      $reason = $title . ': ' . ($note !== '' ? $note : 'Status ' . ($state !== '' ? $state : 'onbekend'));
      if (in_array($state, ['critical','kritiek'], true) || $note !== '') $critical[] = $reason;
      elseif (in_array($state, ['waiting','in wacht','on hold'], true)) $attention[] = $reason;
    }
    if ($critical !== [] || in_array($status, ['critical','kritiek'], true)) {
      return ['color'=>'red','label'=>'Kritiek','reason'=>implode(' | ', array_unique($critical)) ?: 'Projectstatus kritiek'];
    }
    if ($attention !== [] || in_array($status, ['waiting','in wacht','on hold'], true)) {
      return ['color'=>'orange','label'=>'Aandacht','reason'=>implode(' | ', array_unique($attention)) ?: 'Projectstatus vraagt aandacht'];
    }
    if (in_array($status, ['gereed','completed','afgevoerd','vervallen'], true)) {
      return ['color'=>'gray','label'=>'Afgesloten','reason'=>'Project is afgesloten'];
    }
    if(($project['planning_source']??'')==='wbs'
      && ((int)($project['planning_draft_count']??0)>0||(int)($project['planning_missing_dates']??0)>0)) {
      return ['color'=>'orange','label'=>'Concept / onvolledig','reason'=>'WBS-planning bevat conceptactiviteiten of ontbrekende datums'];
    }
    // Green means an explicit schedule assessment, never merely "planned".
    if (in_array($status, ['ontrack','op schema'], true)) {
      return ['color'=>'green','label'=>'Op schema','reason'=>'Projectstatus expliciet als op schema vastgelegd'];
    }
    $items = $project['plan_items'] ?? [];
    if ($items !== [] && count(array_filter($items, static fn(array $p): bool =>
      in_array(strtolower(trim((string)($p['status'] ?? ''))), ['ontrack','op schema'], true)
    )) === count($items)) {
      return ['color'=>'green','label'=>'Op schema','reason'=>'Alle geregistreerde activiteiten expliciet als op schema beoordeeld'];
    }
    if ($items !== [] && count(array_filter($items, static fn(array $p): bool =>
      in_array(strtolower(trim((string)($p['status'] ?? ''))), ['planned','gepland'], true)
    )) === count($items)) {
      return ['color'=>'gray','label'=>'Nog niet beoordeeld','reason'=>'Activiteiten zijn ingepland, maar er is nog geen voortgangsbeoordeling vastgelegd'];
    }
    if ($items !== [] && count(array_filter($items, static fn(array $p): bool =>
      in_array(strtolower(trim((string)($p['status'] ?? ''))), ['done','gereed'], true)
    )) === count($items)) {
      return ['color'=>'gray','label'=>'Activiteiten afgerond','reason'=>'Alle geregistreerde activiteiten zijn afgerond; de projectoplevering is afzonderlijk'];
    }
    return ['color'=>'gray','label'=>'Onbekend','reason'=>'Planning of risicostatus onvoldoende vastgesteld'];
  }
  public static function render(array $project, bool $externalStyles = true): string {
    $light = self::assess($project);
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($externalStyles) {
      return '<span class="office-traffic-light" title="'.$e($light['reason']).'" aria-label="'.$e($light['label'].': '.$light['reason']).'"><span aria-hidden="true" class="office-traffic-dot office-traffic-dot-'.$e($light['color']).'"></span><span>'.$e($light['label']).'</span></span>';
    }
    $colors = ['red'=>'#b91c1c','orange'=>'#b45309','green'=>'#15803d','gray'=>'#64748b'];
    return '<span class="office-traffic-light" title="'.$e($light['reason']).'" aria-label="'.$e($light['label'].': '.$light['reason']).'" style="display:inline-flex;align-items:center;gap:7px;cursor:help"><span aria-hidden="true" style="display:inline-block;width:12px;height:12px;border-radius:50%;background:'.$colors[$light['color']].'"></span><span>'.$e($light['label']).'</span></span>';
  }
}
