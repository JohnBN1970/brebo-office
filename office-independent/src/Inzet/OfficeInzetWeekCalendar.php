<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

/** Read-only weekly visualization. Eight hours is a reference, not a verified shift. */
final class OfficeInzetWeekCalendar {
  /** KPI values use the same weekly overlap calculation as the calendar. */
  public static function kpis(array $sessions, \DateTimeImmutable $monday): array {
    $start = $monday->setTime(0, 0)->getTimestamp();
    $end = $monday->modify('+7 days')->setTime(0, 0)->getTimestamp();
    $total = 0;
    $people = [];
    $projects = [];
    foreach ($sessions as $session) {
      try {
        $from = (new \DateTimeImmutable((string)$session['started_at']))->getTimestamp();
        $until = (new \DateTimeImmutable((string)$session['ended_at']))->getTimestamp();
      } catch (\Throwable $error) { continue; }
      $seconds = max(0, min($until, $end) - max($from, $start));
      if ($seconds === 0) continue;
      $person = (int)($session['person_id'] ?? 0);
      $project = (int)($session['project_id'] ?? 0);
      if ($person <= 0 || $project <= 0) continue;
      $total += $seconds;
      $people[$person] = true;
      $projects[$project] = true;
    }
    return ['seconds'=>$total,'people'=>count($people),'projects'=>count($projects)];
  }

  public static function renderKpis(array $sessions, \DateTimeImmutable $monday): string {
    $data = self::kpis($sessions, $monday);
    $hours = $data['seconds'] / 3600;
    $people = $data['people'];
    $reference = $people * 40;
    $values = [
      ['Geregistreerde uren', number_format($hours, 2, ',', '.') . ' u', 'OnSite-sessies in geselecteerde week'],
      ['Actieve medewerkers', (string)$people, 'Met afgeronde sessies'],
      ['Actieve projecten', (string)$data['projects'], 'Met geregistreerde uren'],
      ['Gemiddeld per medewerker', $people ? number_format($hours / $people, 2, ',', '.') . ' u' : '—', 'Over actieve medewerkers'],
      ['40-uursreferentie', $reference ? number_format($hours / $reference * 100, 1, ',', '.') . '%' : '—', 'Geen geverifieerde planning'],
      ['Totale afwijking', $reference ? (($hours - $reference >= 0 ? '+' : '') . number_format($hours - $reference, 2, ',', '.') . ' u') : '—', 'Verschil met 40 uur per actieve medewerker'],
    ];
    $out = '<div class="inzet-kpis">';
    foreach ($values as [$label,$value,$note]) {
      $out .= '<div class="inzet-kpi">';
      $out .= '<span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
      $out .= '<strong>' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</strong>';
      $out .= '<small>' . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') . '</small></div>';
    }
    return $out . '</div>';
  }
  /** Closed clock intervals only; caller supplies project-scoped evidence. No approval inference. */
  public static function registrations(array $sessions, \DateTimeImmutable $monday): array {
    $from = $monday->setTime(0, 0);
    $until = $from->modify('+7 days');
    $rows = [];
    foreach ($sessions as $session) {
      $person = (int)($session['person_id'] ?? 0);
      $project = (int)($session['project_id'] ?? 0);
      if ($person <= 0 || $project <= 0 || empty($session['started_at']) || empty($session['ended_at'])) continue;
      try {
        $start = (new \DateTimeImmutable((string)$session['started_at'], new \DateTimeZone('UTC')))->setTimezone($from->getTimezone());
        $end = (new \DateTimeImmutable((string)$session['ended_at'], new \DateTimeZone('UTC')))->setTimezone($from->getTimezone());
      } catch (\Throwable $error) { continue; }
      if ($end <= $start || $end <= $from || $start >= $until) continue;
      $overlap = min($end->getTimestamp(), $until->getTimestamp()) - max($start->getTimestamp(), $from->getTimestamp());
      $rows[] = ['person_id'=>$person, 'project_id'=>$project, 'started_at'=>$start, 'ended_at'=>$end, 'seconds'=>$overlap];
    }
    usort($rows, static fn(array $a, array $b): int => ($b['started_at']->getTimestamp() <=> $a['started_at']->getTimestamp()) ?: ([$a['person_id'], $a['project_id']] <=> [$b['person_id'], $b['project_id']]));
    return $rows;
  }

  public static function renderRegistrations(array $sessions, \DateTimeImmutable $monday, callable $escape, array $projectNames = []): string {
    $rows = self::registrations($sessions, $monday);
    $html = '<details class="inzet-live-details"><summary>Registraties in deze week (' . count($rows) . ')</summary>'
      . '<p class="inzet-source-note">Oorspronkelijke kloktijden in lokale tijd. Bruto overlap met deze week; pauzes en fiattering staan in de afzonderlijke urencontrole.</p>'
      . '<div class="inzet-review-scroll"><table class="inzet-review-table"><thead><tr><th>Medewerker</th><th>Project</th><th>Begintijd</th><th>Eindtijd</th><th>Bruto deze week</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      $html .= '<tr><th scope="row">Medewerker #' . $row['person_id'] . '</th><td>'
        . $escape((string)($projectNames[$row['project_id']] ?? ('Project #' . $row['project_id']))) . '</td><td>'
        . $escape($row['started_at']->format('d-m-Y H:i:s P')) . '</td><td>'
        . $escape($row['ended_at']->format('d-m-Y H:i:s P')) . '</td><td>'
        . $escape(number_format($row['seconds'] / 3600, 2, ',', '.') . ' u') . '</td></tr>';
    }
    if ($rows === []) $html .= '<tr><td colspan="5">Geen afgesloten klokregistraties in deze week.</td></tr>';
    return $html . '</tbody></table></div></details>';
  }

  public static function render(array $sessions, \DateTimeImmutable $monday, callable $escape, array $projectNames = [], ?array $exactNet = null): string {
    $days = [];
    for ($i = 0; $i < 7; $i++) {
      $date = $monday->modify('+' . $i . ' days');
      $days[$date->format('Y-m-d')] = $date;
    }
    $byPerson = [];
    $byProject = [];
    foreach ($sessions as $session) {
      $person = (int)($session['person_id'] ?? 0);
      if ($person <= 0) continue;
      try {
        $start = new \DateTimeImmutable((string)$session['started_at']);
        $end = new \DateTimeImmutable((string)$session['ended_at']);
      } catch (\Throwable $e) {
        continue;
      }
      if ($end <= $start) continue;
      // Split sessions across midnight and week boundaries, using local date.
      foreach ($days as $dateKey => $date) {
        $dayStart = $date->setTime(0, 0);
        $dayEnd = $dayStart->modify('+1 day');
        $overlap = max(0, min($end->getTimestamp(), $dayEnd->getTimestamp()) - max($start->getTimestamp(), $dayStart->getTimestamp()));
        if ($overlap > 0) {
          $byPerson[$person][$dateKey] = ($byPerson[$person][$dateKey] ?? 0) + $overlap;
          $projectId = (int)($session['project_id'] ?? 0);
          $byProject[$person][$projectId][$dateKey] = ($byProject[$person][$projectId][$dateKey] ?? 0) + $overlap;
        }
      }
    }
    ksort($byPerson);
    $out = '<div class="inzet-review-scroll"><table class="inzet-review-table"><thead><tr><th>Medewerker</th>';
    foreach ($days as $date) {
      $out .= '<th>' . $escape(['ma','di','wo','do','vr','za','zo'][(int)$date->format('N')-1] . ' ' . $date->format('d-m')) . '</th>';
    }
    $out .= '<th>Totaal</th></tr></thead><tbody>';
    foreach ($byPerson as $person => $values) {
      $total = array_sum($values);
      $out .= '<tr><th scope="row">Medewerker #' . $person . '</th>';
      foreach ($days as $key => $date) {
        $seconds = $values[$key] ?? 0;
        $reference = (int)$date->format('N') <= 5 ? 8 * 3600 : 0;
        $percent = $reference > 0 ? round($seconds / $reference * 100, 1) : null;
        $fill = $reference > 0 ? min(100, $percent) : ($seconds > 0 ? 100 : 0);
        // A read-only OnSite registration is not an approval. Never show green
        // (approved) or red (rejected) without actual approval evidence.
        // Blue = registered; amber = above the 8-hour weekday reference.
        $status = $reference > 0 && $seconds > $reference ? 'over' : 'registered';
        $out .= '<td class="inzet-review-day inzet-review-'.$status.'">';
        $out .= '<progress class="inzet-review-progress" max="100" value="'.$fill.'" aria-label="Geregistreerd aandeel dagreferentie"></progress>';
        $out .= '<div class="inzet-review-value">' . number_format($seconds / 3600, 2, ',', '.') . ' u';
        $out .= $percent === null ? ' / vrij' : ' / 8 u (' . number_format($percent, 1, ',', '.') . '%)';
        $out .= '</div>';
        $net=$exactNet[$person][$key]??null;
        if(is_int($net)&&$net>=0) {
          $overEight=$net>28800;
          $time=sprintf('%02d:%02d:%02d',intdiv($net,3600),intdiv($net%3600,60),$net%60);
          $out.='<div class="inzet-day-actual"><small>Netto: '.$time.' · '.number_format($net/288,2,',','.').'%'.($overEight?' · Boven 8 uur':'').'</small>'
            .'<progress class="inzet-actual-fill'.($overEight?' inzet-actual-over':'').'" max="28800" value="'.min(28800,$net).'" aria-label="Netto daguren; geen goedkeuring"></progress></div>';
        } elseif(array_key_exists($key,$exactNet[$person]??[])) {
          $out.='<small>Netto daguren: controle nodig</small>';
        }
        $out .= '</td>';
      }
      $out .= '<td class="inzet-review-total">' . number_format($total / 3600, 2, ',', '.') . ' u</td></tr>';
      if (isset($byProject[$person])) {
        $projectRows = '';
        foreach ($byProject[$person] as $projectId => $projectDays) {
          $projectRows .= '<tr><th scope="row">' . $escape((string)($projectNames[$projectId] ?? ('Project #' . $projectId))) . '</th>';
          foreach ($days as $dayKey => $date) {
            $seconds = $projectDays[$dayKey] ?? 0;
            $share = ($values[$dayKey] ?? 0) > 0 ? min(100, $seconds / $values[$dayKey] * 100) : 0;
            $projectRows .= '<td class="inzet-review-day inzet-review-registered"><progress class="inzet-review-progress" max="100" value="' . round($share, 1) . '" aria-label="Aandeel projecturen"></progress><div class="inzet-review-value">' . number_format($seconds / 3600, 2, ',', '.') . ' u</div></td>';
          }
          $projectRows .= '<td>' . number_format(array_sum($projectDays) / 3600, 2, ',', '.') . ' u</td></tr>';
        }
        $out .= '<tr><td colspan="9"><details><summary>▸ Projecten van medewerker #' . $person . '</summary><table class="inzet-review-table inzet-review-detail"><tbody>' . $projectRows . '</tbody></table></details></td></tr>';
      }
    }
    if ($byPerson === []) $out .= '<tr><td colspan="9">Geen afgeronde OnSite-sessies in deze week.</td></tr>';
    return $out . '</tbody></table></div>' . self::renderRegistrations($sessions, $monday, $escape, $projectNames) . '<p class="inzet-source-note">Blauw = geregistreerde OnSite-uren (nog niet goedgekeurd); geel = boven de 8-uursreferentie op werkdagen; grijs = resterende referentieruimte. De afzonderlijke netto-urenbalk is groen tot en met 8 uur en donkergroen boven 8 uur; deze kleur geeft geen goedkeuring aan. Dit is geen geverifieerde planning of urenfiattering. Overuren blijven als percentage boven 100% zichtbaar.</p>';
  }
}
