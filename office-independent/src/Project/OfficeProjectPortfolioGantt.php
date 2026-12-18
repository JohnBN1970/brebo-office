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


  /** Local ISO week window, bounded and validated. */
  public static function window(array $query, ?\DateTimeImmutable $today = null): array {
    $today = ($today ?? new \DateTimeImmutable('today', new \DateTimeZone('Europe/Amsterdam')))->setTime(0,0);
    $weeks = filter_var($query['weeks'] ?? 13, FILTER_VALIDATE_INT);
    if (!in_array($weeks,[4,13,26,52],true)) $weeks=13;
    $from=self::date($query['from']??null);
    if (!$from || (int)$from->format('Y')<2020 || (int)$from->format('Y')>2098) {
      $from=$today->modify('monday this week')->modify('-14 days');
    } else {
      $from=(new \DateTimeImmutable($from->format('Y-m-d'),$today->getTimezone()))->modify('monday this week');
    }
    $choice=static fn(string $k,array $allowed,string $fallback):string =>
      is_string($query[$k]??null)&&in_array($query[$k],$allowed,true)?$query[$k]:$fallback;
    return ['today'=>$today,'from'=>$from,'weeks'=>$weeks,
      'mode'=>$choice('mode',['planning','capacity'],'planning'),
      'scope'=>$choice('scope',['open','all','closed'],'open'),
      'filter'=>$choice('filter',['kritiek','all'],'all'),
      'sort'=>$choice('sort',['name_asc','name_desc','newest','oldest','status','buildings'],'name_asc'),
      'group'=>$choice('group',['none','status','buildings'],'none'),
      'q'=>is_string($query['q']??null)?mb_substr(trim($query['q']),0,120):''];
  }

  /** Portfolio-specific compact view; existing dashboard and legacy view unchanged. */
  public static function renderCompact(array $projects,string $base,array $window,?array $capacity=null,bool $demo=false,?string $nonce=null):string {
    require_once __DIR__.'/OfficeProjectTrafficLight.php';
    require_once __DIR__.'/OfficeProjectPageStructure.php';
    require_once __DIR__.'/OfficeProjectPlanReader.php';
    $e=static fn($v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $from=$window['from'];$today=$window['today'];$weeks=$window['weeks'];$days=$weeks*7;
    $end=$from->modify('+'.($days-1).' days');
    $todayDay=(int)$from->diff($today)->format('%r%a');
    $params=['view'=>'gantt','from'=>$from->format('Y-m-d'),'weeks'=>$weeks,'mode'=>$window['mode'],
      'scope'=>$window['scope'],'filter'=>$window['filter'],'sort'=>$window['sort'],'group'=>$window['group'],'q'=>$window['q']];
    if($demo)$params['demo']='1';
    $url=static fn(array $change=[]):string=>$base.'/projecten?'.http_build_query(array_replace($params,$change));
    $link=static fn(string $label,array $change=[],bool $active=false):string=>
      '<a href="'.$e($url($change)).'"'.($active?' aria-current="page"':'').'>'.$e($label).'</a>';
    $closed=static fn(array $p):bool=>in_array(strtolower(trim((string)($p['status']??''))),
      ['completed','finished','afgerond','gereed','cancelled','canceled','geannuleerd','afgevoerd','vervallen'],true);
    $assess=static function(array $p)use($closed):array {
      if($closed($p))return ['color'=>'gray','label'=>'Afgesloten','reason'=>'Project is afgesloten'];
      $note=trim((string)($p['critical_note']??''));
      if($note!=='')return ['color'=>'red','label'=>'Kritiek','reason'=>$note];
      return OfficeProjectTrafficLight::assess($p);
    };
    $visible=array_values(array_filter($projects,static function(array $p)use($window,$closed,$assess):bool{
      if((int)($p['id']??0)<1)return false;
      if($window['scope']==='open'&&$closed($p))return false;
      if($window['scope']==='closed'&&!$closed($p))return false;
      if($window['filter']==='kritiek'&&$assess($p)['color']!=='red')return false;
      return $window['q']===''||mb_stripos((string)($p['title']??'').' '.(string)($p['code']??''),$window['q'])!==false;
    }));
    usort($visible,static function(array $a,array $b)use($window,$assess):int{
      $name=strnatcasecmp((string)$a['title'],(string)$b['title']);$rank=['red'=>0,'orange'=>1,'green'=>2,'gray'=>3];
      return match($window['sort']){
        'name_desc'=>-$name,'newest'=>(int)$b['id']<=>(int)$a['id'],'oldest'=>(int)$a['id']<=>(int)$b['id'],
        'status'=>($rank[$assess($a)['color']]<=>$rank[$assess($b)['color']])?:$name,
        'buildings'=>((int)($b['building_count']??0)<=>(int)($a['building_count']??0))?:$name,default=>$name};
    });
    $html='<div class="overall-planning"><div class="overall-toolbar"><nav class="office-view-switch" aria-label="Informatie">'
      .$link('Planning',['mode'=>'planning'],$window['mode']==='planning')
      .$link('Capaciteit',['mode'=>'capacity'],$window['mode']==='capacity').'</nav>'
      .'<nav class="office-view-switch" aria-label="Periode">'
      .$link('← Vorige',['from'=>$from->modify('-'.$days.' days')->format('Y-m-d')])
      .$link('Vandaag',['from'=>$today->modify('monday this week')->modify('-14 days')->format('Y-m-d')])
      .$link('Volgende →',['from'=>$from->modify('+'.$days.' days')->format('Y-m-d')]).'</nav>'
      .'<nav class="office-view-switch" aria-label="Tijdschaal">';
    foreach([4=>'4 weken',13=>'Kwartaal',26=>'Halfjaar',52=>'Jaar']as$n=>$label)$html.=$link($label,['weeks'=>$n],$weeks===$n);
    $html.='</nav></div><div class="overall-toolbar"><nav class="office-view-switch" aria-label="Projectselectie">'
      .$link('Lopend / voorbereiding',['scope'=>'open'],$window['scope']==='open')
      .$link('Alle projecten',['scope'=>'all'],$window['scope']==='all')
      .$link('Afgesloten',['scope'=>'closed'],$window['scope']==='closed')
      .$link($window['filter']==='kritiek'?'Alle statussen':'Alleen kritiek',['filter'=>$window['filter']==='kritiek'?'all':'kritiek'],$window['filter']==='kritiek')
      .'</nav><form class="office-portfolio-filter-form" method="get" action="'.$e($base.'/projecten').'">';
    foreach($params as$key=>$value)if(!in_array($key,['q','sort','group'],true))$html.='<input type="hidden" name="'.$e($key).'" value="'.$e($value).'">';
    $html.='<label>Zoek project <input type="search" name="q" maxlength="120" value="'.$e($window['q']).'"></label>';
    foreach(['sort'=>['name_asc'=>'Naam A-Z','name_desc'=>'Naam Z-A','newest'=>'Nieuwste eerst','oldest'=>'Oudste eerst','status'=>'Status','buildings'=>'Meeste gebouwen'],
      'group'=>['none'=>'Geen','status'=>'Status','buildings'=>'Gebouwen']]as$key=>$options){
      $html.='<label>'.($key==='sort'?'Sorteren':'Groeperen').' <select name="'.$key.'">';
      foreach($options as$value=>$label)$html.='<option value="'.$value.'"'.($window[$key]===$value?' selected':'').'>'.$e($label).'</option>';
      $html.='</select></label>';
    }
    $html.='<button type="submit">Toepassen</button></form></div><div class="overall-meta"><span>Klik om te selecteren · Dubbelklik of tik om te openen</span><strong>'.$e($from->format('d-m-Y').' – '.$end->format('d-m-Y')).'</strong><span>'.count($visible).' van '.count($projects).' toegankelijke projecten</span>'
      .'<span class="overall-key overall-green">Op schema</span><span class="overall-key overall-red">Kritiek</span><span class="overall-key overall-orange">Aandacht</span><span class="overall-key overall-gray">Onbekend / afgesloten</span><span class="overall-key overall-today-key">Vandaag</span></div>';
    $html.='<div class="overall-scroll" role="region" aria-label="Overallplanning projecten" tabindex="0"><table class="overall-grid overall-weeks-'.$weeks.'"><colgroup><col class="overall-project-col"><col class="overall-date-col">';
    for($i=0;$i<$weeks;$i++)$html.='<col>';
    $html.='</colgroup><thead><tr><th scope="col" class="overall-project">Project</th><th scope="col">Start / einde</th>';
    for($i=0;$i<$weeks;$i++){
      $week=$from->modify('+'.($i*7).' days');$current=$todayDay>=$i*7&&$todayDay<($i+1)*7;
      $html.='<th scope="col"'.($current?' class="overall-current-week" aria-current="date"':'').' title="'.$e($week->format('d-m-Y')).'">W'.$e($week->format('W')).'<small>'.$e($week->format('o')).'</small></th>';
    }
    $html.='</tr></thead><tbody>';
    $groups=[];
    foreach($visible as$project){
      $group=match($window['group']){
        'status'=>OfficeProjectPageStructure::statusLabel((string)($project['status']??'')),
        'buildings'=>(int)($project['building_count']??0)>0?'Met gebouwen':'Zonder gebouwen',default=>''};
      $groups[$group][]=$project;
    }
    if($window['group']!=='none')ksort($groups,SORT_NATURAL|SORT_FLAG_CASE);
    foreach($groups as$group=>$rows){
      if($group!=='')$html.='<tr class="overall-group"><th colspan="'.($weeks+2).'">'.$e($group).' ('.count($rows).')</th></tr>';
      foreach($rows as$project){
        $light=$assess($project);$detail=$base.'/projecten/detail?id='.(int)$project['id'];
        $start=self::date($project['planned_start']??null);$finish=self::date($project['planned_end']??null);
        $valid=$start&&$finish&&$finish>=$start;
        $dateLabel=$valid?$start->format('d-m-Y').' / '.$finish->format('d-m-Y'):'Niet vastgesteld';
        $html.='<tr class="overall-project-row" data-project-url="'.$e($detail).'" title="Dubbelklik om project te openen"><th scope="row" class="overall-project"><a class="overall-project-name" href="'.$e($detail).'">'.$e($project['title']).'</a>'
          .'<details class="overall-detail"><summary class="overall-key overall-'.$e($light['color']).'">'.$e($light['label']).'</summary><div>'
          .$e($light['reason']).'<br>'.$e(OfficeProjectPlanReader::laborLabel($project)).'<br><a href="'.$e($detail).'">Project openen →</a></div></details></th>'
          .'<td class="overall-dates">'.$e($dateLabel).'</td><td colspan="'.$weeks.'" class="overall-track">';
        $left=$valid?max(0,min($days,(int)$from->diff(new \DateTimeImmutable($start->format('Y-m-d'),$from->getTimezone()))->format('%r%a'))):0;
        $right=$valid?max(0,min($days,(int)$from->diff(new \DateTimeImmutable($finish->format('Y-m-d'),$from->getTimezone()))->format('%r%a')+1)):0;
        $html.='<svg class="overall-geometry" viewBox="0 0 '.$days.' 32" preserveAspectRatio="none" aria-label="'.$e($project['title'].': '.$dateLabel.'; '.$light['label']).'">';
        for($i=1;$i<$weeks;$i++)$html.='<line class="overall-week-line" x1="'.($i*7).'" x2="'.($i*7).'" y1="0" y2="32"/>';
        if($right>$left)$html.='<a class="overall-bar overall-'.$e($light['color']).'" href="'.$e($detail).'" aria-label="'.$e($project['title'].': '.$dateLabel.'; '.$light['label']).'"><title>'.$e($dateLabel.' · '.$light['reason']).'</title><rect x="'.$left.'" y="9" width="'.($right-$left).'" height="14"/></a>';
        if($todayDay>=0&&$todayDay<$days)$html.='<line class="overall-standline" x1="'.$todayDay.'" x2="'.$todayDay.'" y1="0" y2="32"/>';
        $html.='</svg>';
        if($right<=$left)$html.='<span class="overall-empty">'.($valid?'Buiten periode':'Planning nog niet beschikbaar').'</span>';
        $html.='</td></tr>';
      }
    }
    if($visible===[])$html.='<tr><td colspan="'.($weeks+2).'">Geen projecten voor deze selectie.</td></tr>';
    $html.='</tbody>';
    if($window['mode']==='capacity'){
      $html.='<tfoot><tr><th scope="row" class="overall-project">Ingeplande uren</th><td>Alle toegankelijke projecten</td>';
      for($i=0;$i<$weeks;$i++)$html.='<td>'.(isset($capacity[$i])&&is_int($capacity[$i])?$e(number_format($capacity[$i]/3600,1,',','.')):'—').'</td>';
      $html.='</tr></tfoot>';
    }
    $html.='</table></div>';
    if ($nonce !== null && $nonce !== '') {
      $html.='<script nonce="'.$e($nonce).'">';
      $html.=<<<'JS'
(() => {
  const board = document.currentScript.closest('.overall-planning');
  let pointer = '';
  board.addEventListener('pointerdown', event => { pointer = event.pointerType; });
  function projectRow(event) {
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.shiftKey ||
        event.altKey || event.metaKey || event.target.closest('details,button,input,select,textarea')) return null;
    return event.target.closest('tr.overall-project-row');
  }
  board.addEventListener('click', event => {
    const row = projectRow(event);
    if (!row || event.detail === 0) return;
    event.preventDefault();
    if ((event.pointerType || pointer) === 'touch') {
      window.location.assign(row.dataset.projectUrl);
      return;
    }
    board.querySelector('.is-selected')?.classList.remove('is-selected');
    row.classList.add('is-selected');
  });
  board.addEventListener('dblclick', event => {
    const row = projectRow(event);
    if (row) window.location.assign(row.dataset.projectUrl);
  });
})();
JS;
      $html.='</script>';
    }
    if($window['mode']==='capacity')$html.='<p class="portfolio-gantt-note">Bruto geplande diensturen uit Inzet, voor alle toegankelijke projecten, onafhankelijk van de projectfilter. — = bron niet beschikbaar. Benodigde en beschikbare medewerkers zijn nog niet vastgesteld.</p>';
    return $html.'</div>';
  }

  private static function date(mixed $value): ?\DateTimeImmutable {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return null;
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $date : null;
  }
}
