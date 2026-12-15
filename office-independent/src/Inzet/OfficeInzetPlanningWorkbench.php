<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

/**
 * Native planning entry point. Only accepts project rows already authorized
 * by the Office session query. No synthetic workers or shifts are displayed.
 */
final class OfficeInzetPlanningWorkbench {
  /**
   * @param list<array<string,mixed>> $shifts Pre-filtered by server-side project access
   * @param list<int> $authorizedProjectIds
   */
  public static function renderWeek(array $shifts, array $authorizedProjectIds, int $year, int $week, array $projectNames = [], array $manageableProjectIds = [], ?string $cancelCsrfToken = null, bool $rescheduleEnabled = false, ?array $approvedMinutes = null, ?array $registeredMinutes = null, array $personNames = [], ?array $calendarSnapshot = null): string {
    require_once __DIR__ . '/OfficeInzetWeekPlanning.php';
    $rows = OfficeInzetWeekPlanning::rows($shifts, $authorizedProjectIds, $year, $week);
    $escape = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<section class="inzet-week"><h2>Weekplanning ' . $year . '-W'
      . str_pad((string)$week, 2, '0', STR_PAD_LEFT) . '</h2>';
    $mondayNav = (new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->setISODate($year,$week,1);
    $prev = $mondayNav->modify('-7 days');
    $next = $mondayNav->modify('+7 days');
    $path = '/office-test/projecten?view=inzet&amp;tab=planning';
    $html .= '<nav aria-label="Weeknavigatie" class="inzet-layout-1">'
      . '<a href="' . $path . '&amp;year=' . $prev->format('o') . '&amp;week=' . $prev->format('W') . '">← Vorige week</a>'
      . '<a href="' . $path . '">Huidige week</a>'
      . '<a href="' . $path . '&amp;year=' . $next->format('o') . '&amp;week=' . $next->format('W') . '">Volgende week →</a></nav>';

    $days = ['Ma','Di','Wo','Do','Vr','Za','Zo'];
    $monday = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Brussels')))->setISODate($year,$week,1)->setTime(0,0);
    $people = [];
    $personLabels = [];
    foreach ($rows as $row) {
      $name = trim((string)($row['person_name'] ?? ''));
      $personId = $row['person_id'];
      $number = trim((string)($row['personnel_number'] ?? ''));
      $person = $personId === null ? 'Niet toegewezen' : ($name !== '' ? $name : 'Medewerker')
        . ($number !== '' ? ' · ' . $number : '') . ' (#' . (int)$personId . ')';
      // Stable employee ID is the row key, not the displayed name.
      $personKey = $personId === null ? 'unassigned' : 'person:' . (int)$personId;
      $personLabels[$personKey] = $person;
      $localTz = new \DateTimeZone('Europe/Brussels');
      $start = (new \DateTimeImmutable($row['starts_at'],new \DateTimeZone('UTC')))->setTimezone($localTz);
      $finish = (new \DateTimeImmutable($row['ends_at'],new \DateTimeZone('UTC')))->setTimezone($localTz);
      $weekEnd = $monday->modify('+7 days');
      for ($day = $start->setTime(0,0); $day < $finish && $day < $weekEnd; $day = $day->modify('+1 day')) {
        if ($day < $monday) continue;
        $people[$personKey][$day->format('Y-m-d')][] = $row;
      }
    }
    $ftdByDay=[];
    foreach($calendarSnapshot['ftd_comparison']['rows']??[] as $comparison){
      if(!in_array($comparison['project_id'],$authorizedProjectIds,true))continue;
      $ftdByDay[$comparison['person_id']][$comparison['work_date']][]=$comparison;
    }
    $ftdSeconds=static function(?int $seconds):string {
      if($seconds===null)return 'Onbekend';
      $sign=$seconds<0?'-':'';$seconds=abs($seconds);
      return $sign.sprintf('%d:%02d:%02d',intdiv($seconds,3600),intdiv($seconds%3600,60),$seconds%60);
    };
    // Actual hours are visible even when the employee has no planned shift.
    foreach (array_unique(array_merge(array_keys($approvedMinutes??[]),array_keys($registeredMinutes??[]),array_keys($personNames),array_keys($ftdByDay))) as $id) {
      $id=(int)$id;
      if($id<1)continue;
      $key='person:'.$id;
      if(!isset($people[$key]))$people[$key]=[];
      if(!isset($personLabels[$key]))$personLabels[$key]=($personNames[$id]??'Medewerker').' (#'.$id.')';
    }
    if ($people===[]) return $html . '<p>Geen geautoriseerde diensten of uren in deze week.</p></section>';
    ksort($people,SORT_NATURAL);
    if($calendarSnapshot!==null) {
      require_once __DIR__.'/OfficeInzetCalendar.php';
      $html.='<p>Dagreferentie: 8 uur op werkdagen. Feestdagen worden gemarkeerd; alleen ingestelde sluitingen en volledige verlofdagen verminderen de dagreferentie. Deeltijd en verlofsaldo zijn nog niet berekend.</p>';
    }
    $html .= '<div class="inzet-layout-2"><table aria-label="Weekrooster per medewerker" class="inzet-layout-3"><thead><tr><th scope="col">Medewerker</th>';
    foreach ($days as $offset => $label) {
      $date = $monday->modify('+' . $offset . ' days');
      $html .= '<th scope="col">' . $label . '<small class="inzet-layout-4">' . $date->format('d-m') . '</small></th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($people as $personKey => $shiftsByDay) {
      $person = $personLabels[$personKey];
      $html .= '<tr><th scope="row" class="inzet-layout-5">' . $escape($person) . '</th>';
      $weekMinutes = 0;
      foreach ($days as $offset => $label) {
        $dayStart = $monday->modify('+' . $offset . ' days');
        $date = $dayStart->format('Y-m-d');
        $dayEnd = $dayStart->modify('+1 day');
        $daySeconds = 0;
        foreach ($shiftsByDay[$date] ?? [] as $dayShift) {
          if (in_array($dayShift['status'],['cancelled','canceled'],true)) continue;
          $shiftStart = (new \DateTimeImmutable($dayShift['starts_at'], new \DateTimeZone('UTC')))->setTimezone($dayStart->getTimezone());
          $shiftEnd = (new \DateTimeImmutable($dayShift['ends_at'], new \DateTimeZone('UTC')))->setTimezone($dayStart->getTimezone());
          $overlapStart = max($shiftStart->getTimestamp(), $dayStart->getTimestamp());
          $overlapEnd = min($shiftEnd->getTimestamp(), $dayEnd->getTimestamp());
          if ($overlapEnd > $overlapStart) $daySeconds += $overlapEnd - $overlapStart;
        }
        $dayMinutes=(int)round($daySeconds/60);
        $weekMinutes += $dayMinutes;
        $personId=str_starts_with((string)$personKey,'person:')?(int)substr((string)$personKey,7):0;
        $actualMinutes=$personId>0?($approvedMinutes[$personId][$date]??null):null;
        $registered=$personId>0?($registeredMinutes[$personId][$date]??null):null;
        $hours = number_format($dayMinutes / 60, 2, ',', '.');
        $periods=$calendarSnapshot['availability'][$personId]??[];
        $calendar=$calendarSnapshot===null?null:OfficeInzetCalendar::day($dayStart,$periods,$calendarSnapshot['closed_holidays']);
        $capacity=$calendarSnapshot===null?480:($calendarSnapshot['availability']!==null?$calendar['capacity']:null);
        $absenceConflict=$calendar!==null&&OfficeInzetCalendar::conflicts($shiftsByDay[$date]??[],$periods,$dayStart);
        $percent=$capacity===null?null:($capacity>0?(int)round($dayMinutes*100/$capacity):($dayMinutes>0?100:0));
        $barWidth = $percent===null?0:min(100, $percent);
        $difference = $actualMinutes === null ? null : $actualMinutes - $dayMinutes;
        // A missing approved source is never treated as zero actual hours.
        $over=($capacity!==null&&($dayMinutes>$capacity||($actualMinutes!==null&&$actualMinutes>$capacity)))||$absenceConflict;
        $severity = $over ? 'red'
          : ($capacity===null ? 'neutral' : ($difference === null ? ($calendar!==null&&$capacity>0&&$dayMinutes>0 ? ($percent>=90?'orange':($calendarSnapshot['availability']!==null?'green':'neutral')) : 'neutral')
          : (abs($difference) <= 30 ? 'green' : (abs($difference) <= 60 ? 'orange' : 'red'))));
        $palette = [
          'neutral'=>$capacity===null?'Dagreferentie niet beschikbaar':($dayMinutes===0&&$registered===null?'Niet ingepland':'Nog geen OnSite-vergelijking'),
          'green'=>$difference===null?'Binnen dagreferentie; nog niet vergeleken':'Binnen 30 minuten afwijking',
          'orange'=>$difference===null?'Capaciteit bijna volledig benut':'Afwijking 31 tot 60 minuten',
          'red'=>$absenceConflict?'Conflict met verlof of niet-beschikbaarheid':($over?($capacity===0?'Inzet op niet-beschikbare dag':'Overbezetting boven 100%'):'Afwijking groter dan 60 minuten'),
        ];
        $statusLabel = $palette[$severity];
        $html .= '<td class="inzet-status-' . $severity . '">'
          . '<div class="inzet-day-capacity" aria-label="Gepland ' . $escape($hours) . ' uur, ' . ($percent===null?'dagreferentie onbekend':$percent . '% van dagreferentie') . '">'
          . '<small>Gepland: ' . $escape($hours) . ' u (' . ($percent===null?'referentie onbekend':$percent.'%') . ')</small>'
          . '<small class="inzet-status-label">' . $escape($statusLabel) . '</small>'
          . '<div class="inzet-layout-6" role="img" aria-label="' . ($percent===null?'dagreferentie onbekend':$percent.'% van dagreferentie') . '; ' . $escape($statusLabel) . '">'
          . '<progress class="inzet-capacity-fill" max="100" value="' . $barWidth . '" aria-label="' . $escape($statusLabel) . '"></progress></div></div>';
        if($calendar!==null) {
          if($calendar['holiday']!=='')$html.='<small class="inzet-layout-4">'.$escape($calendar['holiday']).'</small>';
          if($calendar['absence']!=='')$html.='<small class="inzet-layout-4">'.$escape($calendar['absence']).($calendar['full_absence']?'':' · deel van dag').'</small>';
          if($capacity!==480)$html.='<small class="inzet-layout-4">Dagreferentie: '.($capacity===null?'Niet beschikbaar':number_format($capacity/60,2,',','.').' u').'</small>';
        }
        if($calendarSnapshot!==null&&$personId>0)$html.='<small class="inzet-layout-4" data-onsite-live-person="'.$personId.'" data-onsite-live-date="'.$escape($date).'"></small>';
        if($registered!==null) $html.='<small class="inzet-layout-4">OnSite geregistreerd: '.number_format($registered/60,2,',','.').' u bruto</small>';
        $net=$calendarSnapshot['actual_net'][$personId][$date]??null;
        if($net!==null)$html.='<small class="inzet-layout-4">Netto kloktijd: '.number_format($net/60,2,',','.').' u (standaardpauzes)</small>';
        if($calendarSnapshot!==null&&$personId>0) {
          $exact=$calendarSnapshot['actual_net_seconds'][$personId][$date]??null;
          $html.='<div class="inzet-day-actual" data-onsite-day-person="'.$personId.'" data-onsite-day-date="'.$escape($date).'">';
          if(is_int($exact)&&$exact>=0) {
            $overEight=$exact>28800;
            $duration=sprintf('%02d:%02d:%02d',intdiv($exact,3600),intdiv($exact%3600,60),$exact%60);
            $html.='<small>Netto daguren (zichtbare projecten): '.$duration.' · '.number_format($exact/288,2,',','.').'%'.($overEight?' · Boven 8 uur':'').'</small>'
              .'<progress class="inzet-actual-fill'.($overEight?' inzet-actual-over':'').'" max="28800" value="'.min(28800,$exact).'" aria-label="Netto daguren; geen goedkeuring"></progress>';
          } elseif(array_key_exists($date,$calendarSnapshot['actual_net_seconds'][$personId]??[])) {
            $html.='<small>Netto daguren: controle nodig</small>';
          }
          $html.='</div>';
        }
        if($registered!==null&&$actualMinutes===null&&$approvedMinutes!==null)$html.='<small class="inzet-layout-4">Geen goedgekeurde uren op deze dag</small>';
        if ($actualMinutes !== null) {
          $difference = $actualMinutes - $dayMinutes;
          $html .= '<small class="inzet-layout-4">OnSite goedgekeurd: ' . number_format($actualMinutes / 60, 2, ',', '.')
            . ' u · Afwijking: ' . ($difference > 0 ? '+' : '') . number_format($difference / 60, 2, ',', '.') . ' u</small>';
        }
        foreach($ftdByDay[$personId][$date]??[] as $comparison){
          $label=match($comparison['state']){
            'outside_margin'=>'ROOD · Buiten ingestelde marge',
            'inside_margin'=>'Binnen ingestelde marge · geen vrijgave',
            'source_stale'=>'Verlopen FTD-bron',
            'source_review'=>'FTD-bron vereist beoordeling',
            'source_missing'=>'FTD-bron ontbreekt',
            'claim_missing'=>'Geschreven uren ontbreken',
            'clock_review'=>'Klokbron onvolledig of nog open',
            'tolerance_missing'=>'Marge niet ingesteld',
            'precision_review'=>'Exacte decimalen beoordelen',
            default=>'Broncontrole vereist',
          };
          $written=$comparison['written_hours_decimal']===null?'Onbekend':str_replace('.',',',$comparison['written_hours_decimal']).' u';
          $delta=$comparison['difference_seconds'];
          $html.='<details class="inzet-layout-7"><summary class="inzet-status-label">'.$escape($projectNames[$comparison['project_id']]??('Project #'.$comparison['project_id'])).' · '.$escape($label).'</summary>'
            .'<small class="inzet-layout-4">FTD geschreven: '.$escape($written).'</small>'
            .'<small class="inzet-layout-4">OnSite netto (u:m:s): '.$escape($ftdSeconds($comparison['onsite_net_seconds'])).'</small>'
            .'<small class="inzet-layout-4">Verschil geschreven − netto: '.$escape(($delta!==null&&$delta>0?'+':'').$ftdSeconds($delta)).'</small>'
            .'<small class="inzet-layout-4">Alleen-lezen bronvergelijking; geen Office-goedkeuring.</small></details>';
        }
        foreach ($shiftsByDay[$date] ?? [] as $shift) {
          $html .= '<div class="inzet-layout-7">'
            . '<strong>' . $escape($projectNames[(int)$shift['project_id']] ?? ('Project #' . (int)$shift['project_id'])) . '</strong><small class="inzet-layout-4">'
            . $escape((new \DateTimeImmutable($shift['starts_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('H:i'))
            . '–' . $escape((new \DateTimeImmutable($shift['ends_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('H:i'))
            . '</small><small>' . $escape($shift['status']) . '</small>';
          if ($cancelCsrfToken !== null && preg_match('/^[a-f0-9]{64}$/D', $cancelCsrfToken)
            && in_array((int)$shift['project_id'], $manageableProjectIds, true)
            && in_array($shift['status'], ['planned','confirmed'], true)
            && (int)($shift['id'] ?? 0) > 0) {
            $html .= '<form method="post" action="/office-test/inzet/dienst/annuleren">'
              . '<input type="hidden" name="csrf_token" value="' . $escape($cancelCsrfToken) . '">'
              . '<input type="hidden" name="shift_id" value="' . (int)$shift['id'] . '">'
              . '<button type="submit">Annuleren</button></form>';
          }
          if ($rescheduleEnabled && $cancelCsrfToken !== null
            && preg_match('/^[a-f0-9]{64}$/D',$cancelCsrfToken)
            && in_array((int)$shift['project_id'],$manageableProjectIds,true)
            && in_array($shift['status'],['planned','confirmed'],true)
            && (int)($shift['id'] ?? 0)>0) {
            $localTz = new \DateTimeZone('Europe/Brussels');
            $startLocal = (new \DateTimeImmutable($shift['starts_at'],new \DateTimeZone('UTC')))->setTimezone($localTz)->format('Y-m-d\\TH:i');
            $endLocal = (new \DateTimeImmutable($shift['ends_at'],new \DateTimeZone('UTC')))->setTimezone($localTz)->format('Y-m-d\\TH:i');
            $html .= '<details><summary>Tijden wijzigen</summary><form class="office-dossier-form" method="post" action="/office-test/inzet/dienst/verplaatsen">'
              . '<input type="hidden" name="csrf_token" value="' . $escape($cancelCsrfToken) . '">'
              . '<input type="hidden" name="shift_id" value="' . (int)$shift['id'] . '">'
              . '<input type="hidden" name="expected_starts_at" value="' . $escape($shift['starts_at']) . '">'
              . '<input type="hidden" name="expected_ends_at" value="' . $escape($shift['ends_at']) . '">'
              . '<label>Van <input type="datetime-local" name="starts_at_local" required value="' . $escape($startLocal) . '"></label>'
              . '<label>Tot <input type="datetime-local" name="ends_at_local" required value="' . $escape($endLocal) . '"></label>'
              . '<button type="submit">Wijzig dienst</button></form></details>';
          }
          $html .= '</div>';
        }
        $html .= '</td>';
      }
      $actualWeek = 0;
      if ($approvedMinutes !== null && str_starts_with((string)$personKey, 'person:')) {
        $personApproved = $approvedMinutes[(int)substr((string)$personKey, 7)] ?? [];
        foreach ($days as $offset => $_) $actualWeek += $personApproved[$monday->modify('+' . $offset . ' days')->format('Y-m-d')] ?? 0;
      }
      $registeredWeek=0;
      if($registeredMinutes!==null&&str_starts_with((string)$personKey,'person:')) {
        $personRegistered=$registeredMinutes[(int)substr((string)$personKey,7)]??[];
        foreach($days as $offset=>$_)$registeredWeek+=$personRegistered[$monday->modify('+'.$offset.' days')->format('Y-m-d')]??0;
      }
      $html .= '</tr><tr><td colspan="8"><small>Weektotaal ' . $escape($person) . ': ' . number_format($weekMinutes / 60, 2, ',', '.') . ' geplande uren' . ($registeredMinutes !== null ? ' · ' . number_format($registeredWeek/60,2,',','.') . ' OnSite geregistreerde uren' : '') . ($approvedMinutes !== null ? ' · ' . number_format($actualWeek / 60, 2, ',', '.') . ' OnSite goedgekeurde uren' : '') . '</small></td></tr>';
    }
    return $html . '</tbody></table></div><p><small>Alleen-lezen weekrooster. Ontbrekende medewerker- of projectnamen tonen een nummer.</small></p></section>';
  }

  /** @param list<array<string,mixed>> $projects */
  public static function render(array $projects, string $basePath, array $projectTeams = []): string {
    if (!in_array($basePath, ['/office', '/office-test'], true)) {
      throw new \InvalidArgumentException('Invalid Office mount');
    }
    $escape = static fn(mixed $value): string =>
      htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<details class="inzet-planning" aria-labelledby="inzet-planning-heading">'
      . '<summary id="inzet-planning-heading">Projectteams en planning <span>'.count($projects).' projecten</span></summary>'
      . '<p>Projectgegevens en gekoppelde medewerkers binnen jouw rechten.</p>';
    if ($projects === []) {
      return $html . '<p>Geen projecten beschikbaar binnen jouw rechten.</p></details>';
    }
    $html .= '<div class="inzet-project-cards inzet-layout-8">';
    foreach ($projects as $project) {
      $id = filter_var($project['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      if ($id === false) continue;
      $url = $basePath . '/projecten/detail?id=' . $id . '#inzet';
      $code = trim((string)($project['code'] ?? ''));
      $title = trim((string)($project['title'] ?? ''));
      $status = trim((string)($project['status'] ?? ''));
      $buildings = filter_var($project['building_count'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
      $html .= '<article class="inzet-layout-9">'
        . '<small class="inzet-layout-10">' . $escape($code) . '</small>'
        . '<h3 class="inzet-layout-11"><a href="' . $escape($url) . '">' . $escape($title !== '' ? $title : 'Project #' . $id) . '</a></h3>'
        . '<p class="inzet-layout-11">Status: ' . $escape($status !== '' ? $status : 'Onbekend') . '</p>'
        . '<small>' . (is_int($buildings) ? $buildings : 0) . ' gekoppelde gebouwen</small>';
      if (array_key_exists($id, $projectTeams) && is_array($projectTeams[$id])) {
        require_once __DIR__ . '/OfficeInzetProjectTeamView.php';
        $editPrefix = getenv('OFFICE_TEST_INZET_PERSONNEL_WRITE_ENABLED') === 'enabled'
          && getenv('OFFICE_TEST_INZET_PERSONNEL_SCHEMA_VERIFIED') === 'enabled'
          && $basePath === '/office-test'
          ? $basePath . '/projecten?view=inzet&profile_project=' . $id . '&profile_person=' : null;
        $html .= OfficeInzetProjectTeamView::render($projectTeams[$id], $title, $editPrefix);
      }
      $html .= '</article>';
    }
    return $html . '</div></details>';
  }
}
