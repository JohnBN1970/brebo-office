<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/**
 * Read-only portfolio Gantt. Only renders dates and blockers supplied by a
 * verified, authorized planning source. Never invents schedule data.
 */
final class OfficeProjectPortfolioGantt {
  public static function render(array $projects, string $base, bool $demo = false): string {
    require_once __DIR__.'/OfficeProjectPlanReader.php';
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $today = new \DateTimeImmutable('today');
    $from = $today->modify('monday this week')->modify('-14 days');
    $days = 84;
    $external = $base === '/office-test';
    $html = $external ? '' : '<style>.portfolio-gantt{overflow-x:auto;margin-top:18px}.portfolio-gantt-grid{min-width:850px}.portfolio-gantt-row{display:grid;grid-template-columns:240px minmax(580px,1fr);border-bottom:1px solid #e1e6ed;min-height:52px;align-items:center}.portfolio-gantt-name{padding:10px;font-size:14px}.portfolio-gantt-track{height:42px;position:relative;background:repeating-linear-gradient(to right,#f8fafc 0,#f8fafc calc(100% / 12 - 1px),#dbe1e8 calc(100% / 12 - 1px),#dbe1e8 calc(100% / 12))}.portfolio-gantt-today{position:absolute;left:var(--today);top:0;bottom:0;border-left:2px dashed #172c45;z-index:2}.portfolio-gantt-bar{position:absolute;top:13px;height:17px;border-radius:4px;background:#247b55}.portfolio-gantt-empty{font-size:12px;color:#64748b;position:absolute;top:12px;left:10px}.portfolio-gantt-badge{font-size:11px;padding:3px 6px;border-radius:5px;background:#edf1f6;display:inline-block}.portfolio-gantt-badge.critical{background:#fee2e2;color:#991b1b}.portfolio-gantt-badge.ontrack{background:#dcfce7;color:#166534}.portfolio-gantt-badge.waiting{background:#fef3c7;color:#92400e}.portfolio-gantt-badge.done{background:#dbeafe;color:#1e40af}.portfolio-gantt-note{font-size:12px;color:#64748b}.portfolio-gantt-weeks{display:grid;grid-template-columns:repeat(12,1fr);font-size:11px;text-align:center;color:#526278}</style>';

    $html .= '<p class="portfolio-gantt-note">Peildatum: '.$e($today->format('d-m-Y')).'. De stippellijn is vandaag. Planning, voortgang en kritieke-padmeldingen worden uitsluitend getoond wanneer de geautoriseerde bron deze levert.</p>';
    $html .= '<div class="portfolio-gantt" role="region" aria-label="Projectplanschema" tabindex="0"><div class="portfolio-gantt-grid"><div class="portfolio-gantt-row"><strong>Project / status</strong><div class="portfolio-gantt-weeks">';
    for ($w=0;$w<12;$w++) $html .= '<span>W'.$e($from->modify('+'.($w*7).' days')->format('W / o')).'</span>';
    $html .= '</div></div>';
    $todayDay = max(0,min($days,(int)$from->diff($today)->format('%r%a')));
    $todayOffset = $todayDay / $days * 100;
    foreach ($projects as $project) {
      $status = strtolower(trim((string)($project['status'] ?? '')));
      $statuses = [
        'kritiek'=>['Kritiek','critical'],'critical'=>['Kritiek','critical'],
        'op schema'=>['Op schema','ontrack'],'in de pas'=>['Op schema','ontrack'],
        'in wacht'=>['In wacht','waiting'],'on hold'=>['In wacht','waiting'],
        'afgevoerd'=>['Afgevoerd',''],'gereed'=>['Gereed','done'],
        'completed'=>['Gereed','done'],'vervallen'=>['Vervallen','']
      ];
      [$label,$class] = $statuses[$status] ?? [($status !== '' ? $project['status'] : 'Onbekend'),''];
      $url = $demo ? $base.'/projecten?view=gantt&demo=1&demo_project='.(int)$project['id'] : $base.'/projecten/detail?id='.(int)$project['id'];
      $risks = [];
      foreach (($project['plan_items'] ?? []) as $phase) {
        $phaseStatus = strtolower(trim((string)($phase['status'] ?? '')));
        $phaseNote = trim((string)($phase['critical_note'] ?? ''));
        if (in_array($phaseStatus, ['critical','kritiek','waiting','in wacht','on hold'], true) || $phaseNote !== '') {
          $risks[] = trim((string)($phase['title'] ?? 'Planningsfase')).': '.($phaseNote !== '' ? $phaseNote : ($phaseStatus === 'waiting' ? 'In wacht' : 'Aandacht vereist'));
        }
      }
      $criticalNote = trim((string)($project['critical_note'] ?? ''));
      if ($criticalNote !== '' && !in_array($criticalNote, $risks, true)) $risks[] = $criticalNote;
      $riskText = $risks === [] ? 'Geen geregistreerde planningsrisico’s.' : implode(' | ', array_unique($risks));
      if ($risks !== [] && $class !== 'done') { $label = 'Aandacht'; $class = 'critical'; }
      elseif (($project['planning_source']??'')==='wbs' && $class!=='critical' && $class!=='done'
        && ((int)($project['planning_draft_count']??0)>0 || (int)($project['planning_missing_dates']??0)>0)) {
        $label='Concept / onvolledig';$class='waiting';
      }
      $hoverNote = ' title="'.$e($riskText).'"';
      $html .= '<div class="portfolio-gantt-row"><div class="portfolio-gantt-name"><a href="'.$e($base.'/projecten/detail?id='.(int)$project['id']).'"'.$hoverNote.'>'.$e($project['title']).'</a><br><span class="portfolio-gantt-badge '.$e($class).'"'.$hoverNote.'>'.$e($label).'</span>';
      $labor=OfficeProjectPlanReader::laborLabel($project);
      if($labor!=='')$html.='<div class="portfolio-gantt-note">'.$e($labor).'</div>';
      $html .= '<details class="portfolio-gantt-risk"><summary aria-label="Projectrisico’s bekijken" title="'.$e($riskText).'">ⓘ Risico</summary><div class="portfolio-gantt-risk-panel"><strong>Wat brengt dit project in gevaar?</strong><p>'.$e($riskText).'</p><a href="'.$e($base.'/projecten/detail?id='.(int)$project['id']).'">Projectdetails bekijken</a></div></details></div>';
      if ($external) {
        $html .= '<div class="portfolio-gantt-track"><svg class="portfolio-gantt-standline" viewBox="0 0 '.$days.' 42" preserveAspectRatio="none" role="img" aria-label="Standlijn vandaag"><line class="portfolio-gantt-today" x1="'.$todayDay.'" y1="0" x2="'.$todayDay.'" y2="42"/></svg>';
      } else {
      $html .= '<div class="portfolio-gantt-track" style="--today:'.$todayOffset.'%"><span class="portfolio-gantt-today" aria-label="Standlijn vandaag"></span>';
      }
      $start = self::date($project['planned_start'] ?? null);
      $end = self::date($project['planned_end'] ?? null);
      if ($start && $end && $end >= $start) {
        $startDay = (int)$from->diff($start)->format('%r%a');
        $endDay = (int)$from->diff($end)->format('%r%a')+1;
        $left = max(0,min($days,$startDay));
        $right = max(0,min($days,$endDay));
        if ($right > $left) {
          $note = trim((string)($project['critical_note'] ?? ''));
          $title = $riskText;
          $barColor = ['critical'=>'#b91c1c','waiting'=>'#b45309','done'=>'#2563eb','ontrack'=>'#247b55'][$class] ?? '#64748b';
          if ($external) {
            $barClass = in_array($class,['critical','waiting','done','ontrack'],true) ? $class : 'neutral';
            $html .= '<svg class="portfolio-gantt-geometry" viewBox="0 0 '.$days.' 42" preserveAspectRatio="none"><a class="portfolio-gantt-bar portfolio-gantt-bar-'.$barClass.'" href="'.$e($url).'" aria-label="'.$e($project['title'].': '.$title).'"><title>'.$e($title).'</title><rect x="'.$left.'" y="13" width="'.($right-$left).'" height="17"/></a></svg>';
          } else {
          $html .= '<a class="portfolio-gantt-bar" href="'.$e($url).'" title="'.$e($title).'" aria-label="'.$e($project['title'].': '.$title).'" style="background:'.$barColor.';left:'.round($left/$days*100,3).'%;width:'.round(($right-$left)/$days*100,3).'%"></a>';
          }
        } else {
          $html .= '<span class="portfolio-gantt-empty">Buiten zichtbare periode</span>';
        }
      } else {
        $html .= '<span class="portfolio-gantt-empty">Planning nog niet beschikbaar</span>';
      }
      $html .= '</div></div>';

    }
    return $html.'</div></div>';
  }


  /** A four-year monthly overview with bounded weekly zoom levels. */
  public static function window(array $query, ?\DateTimeImmutable $today = null): array {
    $tz = new \DateTimeZone('Europe/Amsterdam');
    $today = ($today ?? new \DateTimeImmutable('today', $tz))->setTimezone($tz)->setTime(0, 0);
    $legacyWeeks = filter_var($query['weeks'] ?? null, FILTER_VALIDATE_INT);
    $range = is_string($query['range'] ?? null) ? $query['range']
      : (in_array($legacyWeeks, [4, 13, 26, 52], true) ? (string)$legacyWeeks : '4y');
    if (!in_array($range, ['4', '13', '26', '52', '4y'], true)) $range = '4y';
    $mode = is_string($query['mode'] ?? null) && in_array($query['mode'], ['planning', 'capacity', 'source'], true)
      ? $query['mode'] : 'planning';
    if ($mode === 'source') {
      require_once __DIR__.'/OfficeProjectPortfolioSourceSnapshot.php';
      $today = new \DateTimeImmutable(OfficeProjectPortfolioSourceSnapshot::DATE, $tz);
    }
    // The existing source provides weekly gross shift hours, not a four-year capacity series.
    $capacityReset = $mode === 'capacity' && $range === '4y';
    if ($capacityReset) $range = '13';
    $fromInput = self::date($query['from'] ?? null);
    if ($range === '4y') {
      $year = $fromInput !== null && (int)$fromInput->format('Y') >= 2020 && (int)$fromInput->format('Y') <= 2098
        ? (int)$fromInput->format('Y') : (int)$today->format('Y');
      $from = new \DateTimeImmutable(sprintf('%04d-01-01', $year), $tz);
      $weeks = 0;
      $months = 48;
    } else {
      $weeks = (int)$range;
      $months = 0;
      if ($capacityReset || $fromInput === null || (int)$fromInput->format('Y') < 2020 || (int)$fromInput->format('Y') > 2098) {
        $from = $today->modify('monday this week')->modify('-14 days');
      } else {
        $from = (new \DateTimeImmutable($fromInput->format('Y-m-d'), $tz))->modify('monday this week');
      }
    }
    $choice = static fn(string $key, array $allowed, string $fallback): string =>
      is_string($query[$key] ?? null) && in_array($query[$key], $allowed, true) ? $query[$key] : $fallback;
    return [
      'today' => $today, 'from' => $from, 'range' => $range, 'weeks' => $weeks, 'months' => $months,
      'mode' => $mode,
      'scope' => $choice('scope', ['open', 'all', 'closed'], 'open'),
      'filter' => $choice('filter', ['kritiek', 'all'], 'all'),
      'q' => is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 120) : '',
    ];
  }

  /** Spread each confirmed WBS budget across its actual interval, clipping at local ISO weeks. */
  private static function weeklyDemand(array $project, \DateTimeImmutable $from, int $weeks, bool $draftOnly=false): ?array {
    if (($project['planning_source'] ?? '') !== 'wbs' || empty($project['plan_items'])) return null;
    $totals = array_fill(0, $weeks, 0.0);
    $bounds = [];
    for ($i=0; $i<=$weeks; ++$i) $bounds[] = $from->modify('+'.$i.' weeks')->getTimestamp();
    $known = false;
    foreach ($project['plan_items'] as $item) {
      if (($item['status'] ?? '') === 'cancelled') continue;
      if (!in_array($item['status'] ?? '', $draftOnly ? ['draft'] : ['planned','ready','in_progress','done'], true)) return null;
      $minutes = filter_var($item['planned_minutes'] ?? null, FILTER_VALIDATE_INT);
      $times = [];
      foreach (['starts_at','ends_at'] as $key) {
        $raw = $item[$key] ?? null;
        if (!is_string($raw) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $raw)) return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $from->getTimezone());
        if (!$date || $date->format('Y-m-d H:i:s') !== $raw) return null;
        $times[] = $date->getTimestamp();
      }
      [$start,$end] = $times;
      if ($end <= $start || !is_int($minutes) || $minutes <= 0) return null;
      $known = true;
      for ($i=0; $i<$weeks; ++$i) {
        $overlap = max(0, min($end,$bounds[$i+1])-max($start,$bounds[$i]));
        $totals[$i] += ($minutes/60)*($overlap/($end-$start));
      }
    }
    return $known ? $totals : null;
  }

  /** Portfolio-specific compact view; existing dashboard and legacy view unchanged. */
  public static function renderCompact(array $projects, string $base, array $window, ?array $capacity = null, bool $demo = false, ?string $nonce = null, bool $progressEntryEnabled = false, array $weekAssignments = [], bool $wallboard = false): string {
    require_once __DIR__.'/OfficeProjectTrafficLight.php';
    require_once __DIR__.'/OfficeProjectPlanReader.php';
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $sourceMode = $base === '/office-test' && !$demo && $window['mode'] === 'source';
    $liveProgress = $base === '/office-test' && !$demo && !$sourceMode && $window['mode'] === 'planning';
    $from = $window['from'];
    $today = $window['today'];
    $referenceLabel = $sourceMode ? 'Historische peildatum' : 'Vandaag';
    $weekly = $window['range'] !== '4y';
    $periodCount = $weekly ? (int)$window['weeks'] : (int)$window['months'];
    $end = $weekly ? $from->modify('+'.($periodCount * 7).' days')->modify('-1 day')
      : $from->modify('+'.$periodCount.' months')->modify('-1 day');
    $positionForDate = static function(\DateTimeImmutable $date) use ($weekly, $from): float {
      $date = new \DateTimeImmutable($date->format('Y-m-d'), $from->getTimezone());
      if ($weekly) return (int)$from->diff($date)->format('%r%a') / 7;
      $monthIndex = (((int)$date->format('Y') - (int)$from->format('Y')) * 12)
        + ((int)$date->format('n') - (int)$from->format('n'));
      return $monthIndex + (((int)$date->format('j') - 1) / (int)$date->format('t'));
    };
    $todayPosition = $positionForDate($today);
    $currentWeekFrom = $today->modify('monday this week')->modify('-14 days');
    $currentYearFrom = new \DateTimeImmutable($today->format('Y').'-01-01', $today->getTimezone());
    $previousFrom = $weekly ? $from->modify('-'.$periodCount.' weeks') : $from->modify('-4 years');
    $nextFrom = $weekly ? $from->modify('+'.$periodCount.' weeks') : $from->modify('+4 years');
    $todayFrom = $weekly ? $currentWeekFrom : $currentYearFrom;
    $params = [
      'view'=>'gantt', 'from'=>$from->format('Y-m-d'), 'range'=>$window['range'],
      'mode'=>$window['mode'], 'scope'=>$window['scope'], 'filter'=>$window['filter'], 'q'=>$window['q']
    ];
    if ($demo) $params['demo'] = '1';
    $url = static fn(array $change = []): string => $base.'/projecten?'.http_build_query(array_replace($params, $change));
    $link = static fn(string $label, array $change = [], bool $active = false): string =>
      '<a href="'.$e($url($change)).'"'.($active ? ' aria-current="page"' : '').'>'.$e($label).'</a>';
    $closed = static fn(array $p): bool => in_array(strtolower(trim((string)($p['status'] ?? ''))),
      ['completed','finished','afgerond','gereed','cancelled','canceled','geannuleerd','afgevoerd','vervallen'], true);
    $assess = static function(array $p) use ($closed, $sourceMode): array {
      if ($sourceMode) return ['color'=>'gray','label'=>'Historische stand','reason'=>'Geen actuele projectbewaking'];
      if ($closed($p)) return ['color'=>'gray','label'=>'Afgesloten','reason'=>'Project is afgesloten'];
      $note = trim((string)($p['critical_note'] ?? ''));
      if ($note !== '') return ['color'=>'red','label'=>'Kritiek','reason'=>$note];
      return OfficeProjectTrafficLight::assess($p);
    };
    $visible = array_values(array_filter($projects, static function(array $p) use ($window, $closed, $assess, $sourceMode): bool {
      if ((int)($p['id'] ?? 0) < 1) return false;
      if ($sourceMode && !is_array($p['source_snapshot'] ?? null)) return false;
      if (!$sourceMode && $window['scope'] === 'open' && $closed($p)) return false;
      if (!$sourceMode && $window['scope'] === 'closed' && !$closed($p)) return false;
      if (!$sourceMode && $window['filter'] === 'kritiek' && $assess($p)['color'] !== 'red') return false;
      return $window['q'] === '' || mb_stripos((string)($p['title'] ?? '').' '.(string)($p['code'] ?? '').($sourceMode?' '.(string)$p['source_snapshot']['key']:''), $window['q']) !== false;
    }));
    usort($visible, static fn(array $a, array $b): int => strnatcasecmp((string)$a['title'], (string)$b['title']));
    $html = '<div class="overall-planning">';
    if ($sourceMode) $html .= '<p role="status" class="office-portfolio-test-notice"><strong>Historische stand · 24-11-2026.</strong> Historische brongegevens, geen vastgestelde basisplanning of actuele voortgang. </p>';
    if (!$wallboard) {
    $html .= '<div class="overall-toolbar"><nav class="office-view-switch" aria-label="Informatie">'
      .$link('Overallplanning', ['mode'=>'planning','from'=>$sourceMode?'':$from->format('Y-m-d')], $window['mode']==='planning')
      .$link($base === '/office-test' && !$demo ? 'Capaciteitsplanning · Geplande uren' : 'Geplande uren', ['mode'=>'capacity','range'=>'13','from'=>$sourceMode?'':$currentWeekFrom->format('Y-m-d')], $window['mode']==='capacity').'</nav>'
      .'<nav class="office-view-switch" aria-label="Periode">'
      .$link('← Vorige', ['from'=>$previousFrom->format('Y-m-d')])
      .$link($referenceLabel, ['from'=>$sourceMode && !$weekly ? '' : $todayFrom->format('Y-m-d')])
      .$link('Volgende →', ['from'=>$nextFrom->format('Y-m-d')]).'</nav>'
      .'<nav class="office-view-switch" aria-label="Tijdschaal">';
    $rangeOptions = ['4'=>'4 weken','13'=>'Kwartaal','26'=>'Halfjaar','52'=>'Jaar','4y'=>'4 jaar'];
    foreach ($rangeOptions as $range => $label) {
      $rangeFrom = $range === '4y' ? $currentYearFrom : $currentWeekFrom;
      $change = ['range'=>$range,'from'=>$rangeFrom->format('Y-m-d')];
      if ($range === '4y') {
        $change['mode'] = $sourceMode ? 'source' : 'planning';
        if ($sourceMode) $change['from'] = '';
      }
      $html .= $link($label, $change, $window['range'] === $range);
    }
    $html .= '</nav></div><div class="overall-toolbar">';
    if (!$sourceMode) $html .= '<nav class="office-view-switch" aria-label="Projectselectie">'
      .$link('Lopend / voorbereiding', ['scope'=>'open'], $window['scope']==='open')
      .$link('Alle projecten', ['scope'=>'all'], $window['scope']==='all')
      .$link('Afgesloten', ['scope'=>'closed'], $window['scope']==='closed')
      .$link($window['filter']==='kritiek' ? 'Alle statussen' : 'Alleen kritiek',
        ['filter'=>$window['filter']==='kritiek' ? 'all' : 'kritiek'], $window['filter']==='kritiek')
      .'</nav>';
    $html .= '<form class="office-portfolio-filter-form" method="get" action="'.$e($base.'/projecten').'">';
    foreach ($params as $key => $value) if ($key !== 'q') $html .= '<input type="hidden" name="'.$e($key).'" value="'.$e($value).'">';
    $html .= '<label>Zoek project <input type="search" name="q" maxlength="120" value="'.$e($window['q']).'"></label>'
      .'<button type="submit">Zoeken</button></form></div><div class="overall-meta">'
      .'<span>Klik op projectnaam of balk om te openen · klik op de regel om te selecteren · dubbelklik op de regel om te openen</span>'
      .'<strong>'.$e($from->format('d-m-Y').' – '.$end->format('d-m-Y')).'</strong>'
      .'<span>'.count($visible).' van '.count($projects).' toegankelijke projecten'.'</span>'
      .($sourceMode
        ? '<span class="overall-key overall-green">Op planning (historisch)</span><span class="overall-key overall-darkgreen">Voor op planning (historisch)</span><span class="overall-key overall-purple">Achter op planning (historisch)</span><span class="overall-key overall-gray">Onvolledig</span>'
        : '<span class="overall-key overall-green">Op lineaire planning</span><span class="overall-key overall-darkgreen">Voor op planning</span><span class="overall-key overall-purple">10 werkdagen of meer achter</span><span class="overall-key overall-gray">Voortgang onbekend</span>')
       .(!$sourceMode ? '<span class="overall-key overall-red">Minder dan 10 werkdagen achter</span>' : '')
      .'<span class="overall-key overall-today-key">'.$e($referenceLabel.' · '.$today->format('d-m-Y')).'</span></div>';

    }
    if ($base==='/office-test' && !$demo && !$sourceMode) {
      $html.='<span class="overall-key overall-preview">Concept met begrote uren · nog niet vrijgegeven</span>';
    }
    if (!$wallboard && $liveProgress) {
      $html .= '<p class="portfolio-gantt-note"><a href="'.$e($url()).'">Nu verversen</a>'
        .(is_string($nonce) && $nonce !== '' ? ' · Automatische verversing elke minuut, tijdens gebruik gepauzeerd.' : '')
        .' · Werkelijke voortgang komt uit de bestaande projectuitvoering.</p>';
    }
    $gridClass = $weekly ? 'overall-weeks-'.$periodCount : 'overall-months-48';
    $bulk=!$wallboard && $liveProgress && is_string($nonce) && $nonce!=='';
    if($bulk){
      $html.='<details id="baseline-tools"><summary>Basisplanningen controleren en vaststellen</summary>'
        .'<label>Planningstatus <select><option value="">Alle</option><option>Concept</option><option>Vastgesteld</option><option>Onvolledig</option><option>Onbekend</option></select></label> '
        .'<label><input type="checkbox"> Alle zichtbare concepten</label> '
        .'<button type="button" data-check>Controleer selectie</button> <output aria-live="polite"></output><ol></ol>'
        .'<button type="button" data-publish hidden>Definitief vaststellen</button><button type="button" data-refresh hidden>Verversen</button></details>';
    }
    $html .= '<div class="overall-scroll" role="region" aria-label="Overallplanning projecten" tabindex="0"><table class="overall-grid '.$gridClass.'"><colgroup><col class="overall-project-col"><col class="overall-date-col">';
    for ($i=0; $i<$periodCount; $i++) $html .= '<col>';
    $html .= '</colgroup><thead>';
    if ($weekly) {
      $html .= '<tr><th scope="col" class="overall-project">Project</th><th scope="col">Start / einde</th>';
      for ($i=0; $i<$periodCount; $i++) {
        $period = $from->modify('+'.$i.' weeks');
        $current = $today >= $period && $today < $period->modify('+7 days');
        $html .= '<th scope="col"'.($current ? ' class="overall-current-week" aria-current="date"' : '')
          .' title="'.$e($period->format('d-m-Y')).'">W'.$e($period->format('W')).'<small>'.$e($period->format('o')).'</small></th>';
      }
      $html .= '</tr>';
    } else {
      $html .= '<tr class="overall-year-row"><th scope="col" rowspan="2" class="overall-project">Project</th><th scope="col" rowspan="2">Start / einde</th>';
      for ($year=0; $year<4; $year++) {
        $yearLabel = (int)$from->format('Y') + $year;
        $html .= '<th scope="colgroup" colspan="12">'.$yearLabel.'</th>';
      }
      $html .= '</tr><tr class="overall-month-row">';
      $months = ['jan','feb','mrt','apr','mei','jun','jul','aug','sep','okt','nov','dec'];
      for ($i=0; $i<$periodCount; $i++) {
        $period = $from->modify('+'.$i.' months');
        $current = $today->format('Y-m') === $period->format('Y-m');
        $html .= '<th scope="col"'.($current ? ' class="overall-current-month" aria-current="date"' : '')
          .' title="'.$e($period->format('m-Y')).'">'.$months[(int)$period->format('n')-1].'</th>';
      }
      $html .= '</tr>';
    }
    $html .= '</thead><tbody>';
    foreach ($visible as $project) {
      $light = $assess($project);
      $detail = $base.'/projecten/detail?id='.(int)$project['id'];
      $snapshot = is_array($project['source_snapshot'] ?? null) ? $project['source_snapshot'] : null;
      $startDate = self::date($sourceMode ? ($snapshot['start'] ?? null) : ($project['planned_start'] ?? null));
      $finishDate = self::date($sourceMode ? ($snapshot['end'] ?? null) : ($project['planned_end'] ?? null));
      $valid = $startDate && $finishDate && $finishDate >= $startDate;
      // A historical date reference is visible, but never promoted to an approved current plan.
      $historicalDates = false;
      if (!$sourceMode && !$valid && $snapshot !== null) {
        $historicalStart = self::date($snapshot['start'] ?? null);
        $historicalEnd = self::date($snapshot['end'] ?? null);
        if ($historicalStart && $historicalEnd && $historicalEnd >= $historicalStart) {
          $startDate = $historicalStart;
          $finishDate = $historicalEnd;
          $valid = true;
          $historicalDates = true;
        }
      }
      $dateLabel = $valid ? $startDate->format('d-m-Y').' / '.$finishDate->format('d-m-Y') : 'Niet vastgesteld';
      $conceptDates = !$sourceMode && !$historicalDates && ($project['planning_source'] ?? '') === 'wbs'
        && ((int)($project['planning_draft_count'] ?? 0) > 0 || (int)($project['planning_missing_dates'] ?? 0) > 0);
      $preview = $base==='/office-test' && !$demo && $conceptDates && $valid
        && (int)($project['planning_draft_count']??0)>0 && (int)($project['planning_missing_dates']??0)===0
        ? self::weeklyDemand($project,$from,$weekly?$periodCount:1,true) : null;
      $dateNote = $historicalDates ? 'Historische datumreferentie; actuele planning niet vastgesteld'
        : ($preview!==null ? 'Concept · '.number_format(array_sum(array_map(static fn($row)=>($row['status']??'')==='draft'?(int)$row['planned_minutes']:0,$project['plan_items']))/60,1,',','.').' uur begroot' : ($conceptDates ? 'Conceptplanning / onvolledig' : ''));
      $progress = is_array($project['progress_summary'] ?? null) ? $project['progress_summary'] : null;
      $verifiedCompletedOnTime = ($progress['available'] ?? false) === true
        && ($progress['all_done'] ?? false) === true && ($progress['overdue'] ?? true) === false;
      $endExpired = $valid && !$historicalDates && !$conceptDates && !$closed($project) && $finishDate < $today && !$verifiedCompletedOnTime;
      $expiredDays = $endExpired
        ? max(0.001, OfficeProjectPlanReader::workingDaysBetween($finishDate,$today))
        : 0.0;
      $expiredColor = OfficeProjectPlanReader::delayColor($expiredDays);
      if (($progress['color'] ?? null) === 'purple') $expiredColor = 'purple';
      $progressColor = ($historicalDates || $conceptDates) ? 'gray' : ($endExpired ? $expiredColor
        : (in_array($progress['color'] ?? null,['purple','gray','green','darkgreen','red'],true) ? $progress['color'] : 'gray'));
      // Critical risks remain separate from the schedule color.
      $progressLabel = match($progressColor) {
        'purple'=>'10 werkdagen of meer achter','green'=>'Op lineaire planning','darkgreen'=>'Voor op planning',
        'red'=>'Minder dan 10 werkdagen achter','gray'=>'Voortgang onbekend',default=>'Voortgang onbekend'
      };
      $progressText = 'Werkelijke voortgang niet beschikbaar';
      if (($progress['available'] ?? false) === true) {
        $delta = (float)$progress['delta_percent_points'];
        $progressText = 'Werkelijk '.number_format((float)$progress['actual_percent'],1,',','.').'% · kalenderreferentie '
          .number_format((float)$progress['planned_percent'],1,',','.').'% · afwijking '.($delta>0?'+':'')
          .number_format($delta,1,',','.') .' procentpunt · laatst geregistreerd '.(string)$progress['observed_at'];
        if (($progress['fresh'] ?? true) === false) $progressText .= ' · Actualisatie nodig';
      } elseif (is_string($progress['reason'] ?? null)) {
        $progressText = (string)$progress['reason'];
      }
      if ($historicalDates || $conceptDates) {
        // Never paint a historical schedule using unrelated current progress or historic percentages.
        $progress = null;
        $progressText = $dateNote.' · Werkelijke voortgang niet beschikbaar voor deze planning';
      }
      if ($sourceMode) {
        $progressColor = $snapshot['color'];
        $progressLabel = match($progressColor) {'purple'=>'Achter op planning (historisch)','green'=>'Op planning (historisch)','darkgreen'=>'Voor op planning (historisch)',default=>'Onvolledig'};
        $formatSource = static fn(?float $n): string => $n === null ? 'onbekend' : number_format($n,1,',','.').'%';
        $progressText = 'Werkelijk (bron) '.$formatSource($snapshot['actual']).' · gepland (bron) '.$formatSource($snapshot['plan'])
          .' · bronstatus '.$snapshot['status'].' · peildatum 24-11-2026';
        $progress = ['available'=>$snapshot['actual'] !== null,'actual_percent'=>$snapshot['actual']];
      }
      if ($sourceMode) {
        $progressValue = '<span class="overall-progress-value">'.$e($formatSource($snapshot['actual']).' werkelijk · '.$formatSource($snapshot['plan']).' gepland (bron)').'</span>';
      } elseif (($progress['available'] ?? false) === true) {
        $progressValue = '<span class="overall-progress-value">'.$e(number_format((float)$progress['actual_percent'],1,',','.').'% werkelijk · '.number_format((float)$progress['planned_percent'],1,',','.') .'% lineaire kalenderreferentie'.(($progress['fresh'] ?? true) === false ? ' · Actualisatie nodig' : '')).'</span>';
      } else {
        $progressValue = '<span class="overall-progress-value">'.$e($dateNote !== '' ? $dateNote : 'Voortgang niet beschikbaar').'</span>';
      }
      if ($window['mode'] === 'capacity' && $base === '/office-test' && !$demo && $valid
          && ($project['planning_source'] ?? '') === 'wbs' && ($progress['available'] ?? false) === true
          && ($progress['fresh'] ?? false) === true && !($progress['all_done'] ?? false)
          && isset($progress['actual_percent'], $progress['planned_percent'])) {
        $firstWeek = $startDate->modify('monday this week');
        $lastWeek = $finishDate->modify('monday this week');
        $span = 1 + intdiv((int)$firstWeek->diff($lastWeek)->days, 7);
        $variance = round(($progress['actual_percent']-$progress['planned_percent'])*$span/100, 1);
        $progressValue .= '<strong>'.number_format(abs($variance),1,',','.').' wk '
          .($variance < 0 ? 'achter' : ($variance > 0 ? 'voor' : 'op schema')).'</strong>';
      }
      $progressLink = '';
      if (!$wallboard && $liveProgress && $progressEntryEnabled && !$closed($project)) {
        $hasEstablished = ($project['planning_source'] ?? '') === 'wbs'
          && (int)($project['planning_draft_count'] ?? 0) === 0
          && (int)($project['planning_missing_dates'] ?? 0) === 0
          && !empty($project['plan_items']);
        $progressLink = '<br><a href="'.$e($detail.($hasEstablished ? '&tab=uitvoering' : '&tab=planning')).'">'
          .($hasEstablished ? 'Werkelijke voortgang bekijken / bijwerken' : 'Projectplanning openen').'</a>';
      }
      $state=($historicalDates || ($project['planning_source']??'')!=='wbs')?'Onbekend':((int)($project['planning_draft_count']??0)>0?'Concept':($conceptDates||!$valid?'Onvolledig':'Vastgesteld'));
      $selection=$bulk && $state==='Concept' && !$closed($project)
        ? '<input type="checkbox" data-plan-select aria-label="Selecteer '.$e($project['title']).'"> ' : '';
      if ($wallboard) {
        $html .= '<tr class="overall-project-row">'
          .'<th scope="row" class="overall-project">'.$e($project['title'])
          .'<br><span class="overall-key overall-'.$e($progressColor).'">'.$e($progressLabel).'</span>'
          .($progressColor==='gray'?'<span class="overall-progress-value">'.$e($conceptDates?'Conceptplanning · niet vastgesteld':($historicalDates?'Historische datumreferentie':'Actuele voortgang niet beschikbaar')).'</span>':'')
          .'</th>'
          .'<td class="overall-dates">'.$e($dateLabel).'</td><td colspan="'.$periodCount.'" class="overall-track">'
          .'<svg class="overall-geometry" viewBox="0 0 '.($periodCount*100).' 32" preserveAspectRatio="none">';
      } else {
      $html .= '<tr class="overall-project-row" data-project-url="'.$e($detail).'" data-plan-state="'.$state.'" title="Dubbelklik om de projectregel te openen">'
        .'<th scope="row" class="overall-project">'.$selection.'<a class="overall-project-name" href="'.$e($detail).'">'.$e($project['title']).'</a>'
        .($bulk?'<br><a href="'.$e($detail.'&tab=planning').'">Planning · '.$state.'</a>':'')
        .'<details class="overall-detail"><summary class="overall-key overall-'.$e($progressColor).'">'.$e($progressLabel).'</summary><div>'
        .$e($progressText).($sourceMode ? '<br>'.$e($snapshot['key'].' · Niet vastgesteld') : '<br>Projectbewaking: '.$e($light['label'].' · '.$light['reason']).'<br>'.$e(OfficeProjectPlanReader::laborLabel($project))).'<br><a href="'.$e($detail).'">Project openen →</a>'.$progressLink.'</div></details>'.$progressValue.'</th>'
        .'<td class="overall-dates">'.$e($dateLabel).'</td><td colspan="'.$periodCount.'" class="overall-track">';
      $html .= '<svg class="overall-geometry" viewBox="0 0 '.($periodCount*100).' 32" preserveAspectRatio="none" aria-label="'.$e($project['title'].': '.$dateLabel.'; '.$progressText.'; '.$light['label'].' '.$light['reason']).'">';
      }
      for ($i=1; $i<$periodCount; $i++) {
        $lineClass = !$weekly && $i % 12 === 0 ? 'overall-year-line' : ($weekly ? 'overall-week-line' : 'overall-month-line');
        $html .= '<line class="'.$lineClass.'" x1="'.($i*100).'" x2="'.($i*100).'" y1="0" y2="32"/>';
      }
      $outsidePeriod = false;
      if ($valid) {
        $startDateForPosition = new \DateTimeImmutable($startDate->format('Y-m-d'), $from->getTimezone());
        $finishExclusive = (new \DateTimeImmutable($finishDate->format('Y-m-d'), $from->getTimezone()))->modify('+1 day');
        $left = max(0.0, min((float)$periodCount, $positionForDate($startDateForPosition)));
        $right = max(0.0, min((float)$periodCount, $positionForDate($finishExclusive)));
        $outsidePeriod = $right <= $left;
        if (!$outsidePeriod) {
          $barWidth = $right - $left;
          $actualLeft = $left;
          $actualWidth = 0.0;
          $actualEnd = null;
          if (($progress['available'] ?? false) === true) {
            $fullLeft = $positionForDate($startDateForPosition);
            $fullRight = $positionForDate($finishExclusive);
            $fullWidth = max(0.0,$fullRight-$fullLeft);
            $actualEnd = $fullLeft + $fullWidth * max(0.0,min(100.0,(float)$progress['actual_percent'])) / 100.0;
            $actualLeft = max(0.0,min((float)$periodCount,$fullLeft));
            $actualRight = max(0.0,min((float)$periodCount,$actualEnd));
            $actualWidth = max(0.0,$actualRight-$actualLeft);
          }
          $barLabel = $progressText.'; '.$progressLabel;
          if ($wallboard) {
          $html .= '<g class="overall-bar overall-'. $e($progressColor).'"><title>'.$e($dateLabel.' · '.$barLabel).'</title><rect x="'.round($left*100,3).'" y="9" width="'.round($barWidth*100,3).'" height="14"/>';
          } else {
          $html .= '<a class="overall-bar overall-'. $e($preview!==null && $progressColor==='gray'?'preview':$progressColor).'" href="'.$e($detail).'" aria-label="'.$e($project['title'].': '.$dateLabel.'; '.$barLabel).'"><title>'.$e($dateLabel.' · '.$barLabel).'</title><rect x="'.round($left*100,3).'" y="9" width="'.round($barWidth*100,3).'" height="14"/>';
          }
          if ($actualWidth > 0) $html .= '<rect class="overall-actual-progress" x="'.round($actualLeft*100,3).'" y="12" width="'.round($actualWidth*100,3).'" height="8"/>';
          if (!$sourceMode && $actualEnd !== null && $actualEnd >= 0 && $actualEnd <= $periodCount) {
            $point = round($actualEnd*100,3);
            $html .= '<line class="overall-actual-marker" x1="'.$point.'" x2="'.$point.'" y1="7" y2="25"/>';
          }
          $html .= $wallboard ? '</g>' : '</a>';
        }
      }
      if ($todayPosition >= 0 && $todayPosition < $periodCount) {
        $html .= '<line class="overall-standline" x1="'.round($todayPosition*100,3).'" x2="'.round($todayPosition*100,3).'" y1="0" y2="32"/>';
      }
      $html .= '</svg>';
      if (!$valid) $html .= '<span class="overall-empty">Planning nog niet beschikbaar</span>';
      elseif ($outsidePeriod) $html .= '<span class="overall-empty">Buiten periode</span>';
      $html .= '</td></tr>';
      if ($window['mode'] === 'capacity' && $base === '/office-test' && !$demo) {
        if($preview!==null){
          $html.='<tr><th scope="row" class="overall-project">'.$e($project['title']).'</th><td>Concepturen</td>';
          foreach($preview as $estimate)$html.='<td>'.number_format($estimate,1,',','.').'</td>';
          $html.='</tr>';
        }
        $demand = self::weeklyDemand($project, $from, $periodCount);
        $hours = static fn(?float $value): string => $value === null ? '—' : number_format($value,1,',','.');
        $html .= '<tr><th scope="row" class="overall-project">'.$e($project['title']).'<br>Weekuren</th><td>WBS<br>Inzet<br>Tekort</td>';
        for ($i=0; $i<$periodCount; ++$i) {
          $need = $demand[$i] ?? null;
          $assigned = isset($weekAssignments[$i]) ? ($weekAssignments[$i][(int)$project['id']] ?? 0)/3600 : null;
          $gap = ($need === null || $assigned === null) ? null : max(0.0,$need-$assigned);
          $html .= '<td>'.$hours($need).'<br>'.$hours($assigned).'<br><strong>'.$hours($gap).'</strong></td>';
        }
        $html .= '</tr>';
      }
    }
    if ($visible === []) $html .= '<tr><td colspan="'.($periodCount+2).'">Geen projecten voor deze selectie.</td></tr>';
    $html .= '</tbody>';
    if ($window['mode'] === 'capacity') {
      $html .= '<tfoot><tr><th scope="row" class="overall-project">Geplande diensturen</th><td>Alle toegankelijke projecten</td>';
      for ($i=0; $i<$periodCount; $i++) $html .= '<td>'.(isset($capacity[$i]) && is_int($capacity[$i]) ? $e(number_format($capacity[$i]/3600,1,',','.')) : '—').'</td>';
      $html .= '</tr></tfoot>';
    }
    $html .= '</table></div>';
    if($bulk){
      $html.='<script nonce="'.$e($nonce).'">'.<<<'JS'
(()=>{
 const panel=document.querySelector('#baseline-tools');
 if(!panel)return;
 const rows=Array.from(document.querySelectorAll('tr[data-plan-state]'));
 const filter=panel.querySelector('select'), all=panel.querySelector('input');
 const preview=panel.querySelector('[data-check]'), publish=panel.querySelector('[data-publish]');
 const report=panel.querySelector('ol'), message=panel.querySelector('output');
 const boxes=rows.flatMap(row=>Array.from(row.querySelectorAll('[data-plan-select]')));
 let pending=[];
 function reset(){
   pending=[];publish.hidden=true;report.replaceChildren();
   const n=boxes.filter(b=>b.checked).length;
   all.checked=n>0&&n===boxes.filter(b=>!b.closest('tr').hidden).length;
   preview.disabled=!n;message.textContent=n+' geselecteerd';
 }
 function busy(on){
   for(const el of [filter,all,preview,publish,...boxes])el.disabled=on;
 }
 filter.onchange=()=>{
   for(const row of rows)row.hidden=!!filter.value&&row.dataset.planState!==filter.value;
   boxes.forEach(b=>b.checked=false);reset();
 };
 all.onchange=()=>{boxes.forEach(b=>b.checked=all.checked&&!b.closest('tr').hidden);reset()};
 boxes.forEach(b=>b.onchange=reset);reset();
 preview.textContent='Geselecteerde planningen definitief maken';
 preview.onclick=async()=>{
   reset();busy(true);
   for(const box of boxes.filter(b=>b.checked)){
     const row=box.closest('tr'),item=document.createElement('li');
     const name=row.querySelector('.overall-project-name').textContent;
     const link=document.createElement('a');
     link.href=row.dataset.projectUrl+'&tab=planning';link.textContent=name;
     const result=document.createElement('span');item.append(link,' — ',result);report.append(item);
     result.textContent='Controleren…';
     try{
       const response=await fetch(link.href,{mode:'same-origin',cache:'no-store',redirect:'error'});
       if(!response.ok)throw Error();
       const doc=new DOMParser().parseFromString(await response.text(),'text/html');
       const form=doc.querySelector('input[name=planning_action][value=publish_baseline]')?.form;
       const reasons=Array.from(doc.querySelectorAll('[data-baseline-blockers] li'),li=>li.textContent);
       if(!form||doc.querySelector('[data-baseline-status]')?.textContent!=='Concept'){
         result.textContent=reasons.join(' · ')||'Niet beschikbaar. Controleer status en beheerrecht.';continue;
       }
       if(new URL(form.getAttribute('action'),location.href).href!==link.href)throw Error();
       const data=new FormData(form);
       if(!data.get('csrf')||!data.get('baseline_revisions'))throw Error();
       pending.push({url:link.href,data,result});result.textContent='Klaar voor vaststelling';
     }catch{result.textContent='Controle mislukt. Open de basisplanning.'}
   }
   busy(false);
   publish.hidden=!pending.length;
   publish.textContent='Definitief vaststellen ('+pending.length+')';
   message.textContent=pending.length+' klaar. Vaststellen vergrendelt de conceptactiviteiten.';
   if(pending.length>0) await publish.onclick();
 };
 publish.onclick=async()=>{
   if(!pending.length||publish.disabled)return;
   busy(true);let count=0;
   for(const {url,data,result} of pending){
     try{
       const response=await fetch(url,{mode:'same-origin',method:'POST',body:data});
       if(!response.ok||!response.redirected||response.url!==url+'&baseline_saved=1')throw Error();
       result.textContent='Vastgesteld';count++;
     }catch{result.textContent='Niet bevestigd. Controleer de projectstatus.'}
   }
   pending=[];publish.hidden=true;message.textContent=count+' vastgesteld. Ververs voor de actuele status en kleuren.';
   panel.querySelector('[data-refresh]').hidden=false;
 };
 panel.querySelector('[data-refresh]').onclick=()=>location.reload();
})();
JS
        .'</script>';
    }
    if (!$wallboard && is_string($nonce) && $nonce !== '') {
      $html .= '<script nonce="'.$e($nonce).'">(function(){'
        .'const pointer={type:""};'
        .'function projectRow(event){if(event.defaultPrevented||event.button!==0||event.ctrlKey||event.shiftKey||event.altKey||event.metaKey||event.target.closest(\'a,details,button,input,select,textarea\'))return null;return event.target.closest(\'.overall-project-row[data-project-url]\');}'
        .'document.querySelectorAll(\'.overall-project-row[data-project-url]\').forEach(row=>{'
        .'row.addEventListener(\'pointerdown\',event=>{pointer.type=event.pointerType||\'\';});'
        .'row.addEventListener(\'click\',event=>{const target=projectRow(event);if(!target||event.detail===0)return;event.preventDefault();document.querySelectorAll(\'.overall-project-row.is-selected\').forEach(other=>{if(other!==target)other.classList.remove(\'is-selected\');});target.classList.add(\'is-selected\');if(pointer.type===\'touch\')window.location.assign(target.dataset.projectUrl);});'
        .'row.addEventListener(\'dblclick\',event=>{const target=projectRow(event);if(!target)return;event.preventDefault();window.location.assign(target.dataset.projectUrl);});'
        .'});'
        .($liveProgress ? 'const region=document.querySelector(".overall-planning .overall-scroll");'
          .'const saved=history.state?.overallProgressScroll;if(region&&Array.isArray(saved)){region.scrollLeft=saved[0];region.scrollTop=saved[1];const state={...history.state};delete state.overallProgressScroll;try{history.replaceState(state,"");}catch{}}'
          .'let lastInteraction=Date.now();["pointerdown","keydown","wheel","touchstart"].forEach(type=>document.addEventListener(type,()=>{lastInteraction=Date.now();},{passive:true}));'
          .'window.setInterval(()=>{if(document.querySelector("#baseline-tools[open], [data-plan-select]:checked, #baseline-tools ol li")||document.hidden||Date.now()-lastInteraction<60000||document.querySelector(".overall-planning details[open]")||document.activeElement?.closest("input,textarea,select,button,a,[contenteditable=true]"))return;'
          .'const search=document.querySelector(".overall-planning input[name=q]");if(search&&search.value!==search.defaultValue)return;'
          .'if(region){try{history.replaceState({...history.state,overallProgressScroll:[region.scrollLeft,region.scrollTop]},"");}catch{}}window.location.reload();},60000);' : '')
        .'})();</script>';
    }
    if (!$weekly) $html .= '<p class="portfolio-gantt-note">Vierjaars-overzicht per maand. Kies Kwartaal of 4 weken voor weekdetail.</p>';
    if ($sourceMode) $html .= '<p class="portfolio-gantt-note">Kleuren vergelijken het werkelijke en geplande bronpercentage op 24-11-2026: groen binnen 1 procentpunt, donkergroen voor, paars achter, grijs bij ontbrekende datums of percentages. Bronstatus is geen actuele oplevering of kritieke-padbeoordeling.</p>';
    else $html .= '<p class="portfolio-gantt-note">De gele standlijn is vandaag; de markering in de balk geeft het werkelijke voortgangspercentage aan (geen werkelijke einddatum). Rood markeert achterstand korter dan 10 werkdagen; paars vanaf 10 werkdagen; grijs betekent dat voortgang niet betrouwbaar is vastgesteld. Groen en donkergroen volgen uitsluitend actuele voortgangsbewijzen ten opzichte van de lineaire kalenderreferentie. Deze referentie is geen resource-loaded basisplanning. Kritieke meldingen worden afzonderlijk bij projectbewaking weergegeven. Historische datumreferenties en conceptplanningen gelden niet als vastgestelde planning.</p>';
    if ($window['mode'] === 'capacity' && $base === '/office-test' && !$demo) {
      $html .= '<p class="portfolio-gantt-note">De afwijking in weken is het verschil tussen voortgang en kalenderreferentie maal de looptijd in weken, inclusief start- en eindweek. WBS verdeelt de vastgestelde uren gelijkmatig over de looptijd per activiteit. Inzet telt geplande en bevestigde bruto diensturen per project. Tekort is het deel van de weekraming zonder geplande inzet. De vergelijking houdt geen rekening met vakbekwaamheid, verlof of werkelijk gewerkte uren. — betekent onbekend.</p>';
    }
    if ($window['mode'] === 'capacity') $html .= '<p class="portfolio-gantt-note">Geplande uren zijn de som van bruto geplande diensten uit Inzet voor alle toegankelijke projecten, onafhankelijk van de projectfilter. Dit is geen capaciteits- of bezettingsgraad: benodigde en beschikbare medewerkers zijn nog niet gekoppeld. — = bron niet beschikbaar.</p>';
    return $html.'</div>';
  }

  private static function date(mixed $value): ?\DateTimeImmutable {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return null;
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $date : null;
  }
}
