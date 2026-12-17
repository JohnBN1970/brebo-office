<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Provisional presence from the authenticated native OnSite inbox.
 * Standard deduction is a rule-based estimate, not observed break evidence. */
final class OfficeInzetLiveClock
{
    /** Separate live-display policy; never changes the raw evidence or approval norm. */
    public static function dayWindow(DateTimeImmutable $day): array
    {
        $day=$day->setTimezone(new DateTimeZone('Europe/Brussels'));
        $start=getenv('OFFICE_ONSITE_LIVE_START');
        $end=getenv('OFFICE_ONSITE_LIVE_END');
        $start=$start===false?'06:00':$start;
        $end=$end===false?'18:00':$end;
        foreach([$start,$end] as $time) {
            if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time))
                throw new \DomainException('Ongeldig OnSite-dagvenster');
        }
        if($start>=$end)throw new \DomainException('Ongeldig OnSite-dagvenster');
        [$sh,$sm]=array_map('intval',explode(':',$start));
        [$eh,$em]=array_map('intval',explode(':',$end));
        $from=$day->setTime($sh,$sm);
        $to=$day->setTime($eh,$em);
        // Reject non-existent local times at a daylight-saving transition.
        if($from->format('H:i')!==$start||$to->format('H:i')!==$end)
            throw new \DomainException('Ongeldig lokaal OnSite-dagvenster');
        return ['start'=>$from->getTimestamp(),'end'=>$to->getTimestamp(),'start_label'=>$start,'end_label'=>$end];
    }

    public static function read(PDO $db,string $operator,array $projects,?DateTimeImmutable $now=null,array $authorizedGrants=[]): array
    {
        require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
        require_once __DIR__.'/OfficeInzetHoursOverview.php';
        require_once __DIR__.'/OfficeInzetCalendar.php';
        require_once __DIR__.'/OfficeInzetActualTime.php';
        $now=($now??new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('Europe/Brussels'));
        $asOf=$now->getTimestamp();
        $day=$now->setTime(0,0)->getTimestamp();
        $until=$now->setTime(0,0)->modify('+1 day')->getTimestamp();
        $window=self::dayWindow($now);
        $from=$window['start'];$to=$window['end'];
        // Grants must originate from a server-authorized week-planning reader, never request parameters.
        require_once __DIR__.'/OfficeInzetOvertimeWindow.php';
        $endFor=static function(int $projectId,int $personId) use($authorizedGrants,$now,$window):int {
            $key=$projectId.':'.$personId;
            $grants=$authorizedGrants[$key]??[];
            if(!is_array($grants))throw new \DomainException('Ongeldige overwerkvrijgave');
            return OfficeInzetOvertimeWindow::resolve($now,$window['end_label'],$grants)['end'];
        };
        // Include all local-day breaks, also if overtime extends a short standard window.
        $windows=OfficeInzetStandardTime::windows($from,$until);
        if(count($projects)>100)throw new \RuntimeException('Te brede klokscope');
        $check=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='office_onsite_event_inbox'");
        if((int)$check->fetchColumn()!==1)throw new \RuntimeException('OnSite inbox niet beschikbaar');
        $repo=new OfficeInzetHoursOverview($db);
        $rows=[];$seen=[];$opens=[];$dayIntervals=[];
        foreach($projects as $project) {
            $id=(int)($project['id']??0);
            if($id<1||isset($seen[$id]))continue;
            $seen[$id]=true;
            $evidence=$repo->forProject($operator,$id);
            if(!$evidence['available']||!array_key_exists('active',$evidence))throw new \RuntimeException('Geen native klokbron');
            $title=(string)($project['title']??('Project #'.$id));
            $row=static fn(int $person):array=>['person_id'=>$person,'project_id'=>$id,'project'=>$title,'closed_seconds'=>0,'active_since'=>null,
                    'active_today_seconds'=>0,'session_seconds'=>0,'closed_pause_seconds'=>0,'active_pause_seconds'=>0,'tick_from'=>0,'tick_until'=>0,'status'=>'closed','outside_window'=>false,'start_label'=>'','effective_end'=>$to,'overtime'=>false];
            $ambiguous=OfficeInzetActualTime::disputed($evidence);
            foreach($evidence['sessions'] as $session) {
                $person=(int)$session['person_id'];
                if($person<1)continue;
                $start=OfficeInzetCalendar::timestamp((string)$session['started_at']);
                $end=OfficeInzetCalendar::timestamp((string)$session['ended_at']);
                if($end<=$day||$start>$asOf)continue;
                $key=$person.':'.$id;
                $rows[$key]??=$row($person);
                if($end>$asOf||$end-$start>86400||$end<=$start||isset($ambiguous[(string)$session['in_event_id']])) {
                    $rows[$key]['status']='review';continue;
                }
                if($start<$day) {
                    $rows[$key]['status']='review';continue;
                }
                $dayIntervals[$person][]=[$start,$end];
                $personTo=$endFor($id,$person);
                $rows[$key]['effective_end']=$personTo;$rows[$key]['overtime']=$personTo>$to;
                $rows[$key]['outside_window']=$rows[$key]['outside_window']||$start<$from||$end>$personTo;
                $effectiveStart=max($start,$from);
                $effectiveEnd=max($effectiveStart,min($end,$personTo));
                $measurement=OfficeInzetStandardTime::measure($effectiveStart,$effectiveEnd);
                $rows[$key]['closed_seconds']+=$measurement['gross_seconds'];
                $rows[$key]['closed_pause_seconds']+=$measurement['pause_seconds'];
            }
            foreach($evidence['active'] as $entry) {
                $person=(int)$entry['person_id'];
                if($person<1)continue;
                $key=$person.':'.$id;$rows[$key]??=$row($person);
                $opens[$person][]=$key;
                $start=OfficeInzetCalendar::timestamp((string)$entry['entered_at']);
                $rows[$key]['start_label']=(new DateTimeImmutable('@'.$start))->setTimezone($now->getTimezone())->format('d-m H:i');
                if($start>$asOf||$start<$day||$asOf-$start>=86400||isset($ambiguous[(string)$entry['arrival_event_id']])||$rows[$key]['status']==='review') {
                    $rows[$key]['status']='review';continue;
                }
                if($asOf>$start)$dayIntervals[$person][]=[$start,$asOf];
                $effectiveStart=max($start,$from);
                $personTo=$endFor($id,$person);
                $rows[$key]['effective_end']=$personTo;$rows[$key]['overtime']=$personTo>$to;
                $effectiveEnd=max($effectiveStart,min($asOf,$personTo));
                $rows[$key]['status']=$asOf>=$personTo?'capped':($asOf<$from?'waiting':'active');
                $rows[$key]['active_since']=$start;
                $rows[$key]['outside_window']=$rows[$key]['outside_window']||$start<$from||$start>=$personTo;
                $measurement=OfficeInzetStandardTime::measure($effectiveStart,$effectiveEnd);
                $rows[$key]['session_seconds']=$measurement['gross_seconds'];
                $rows[$key]['active_today_seconds']=$measurement['gross_seconds'];
                $rows[$key]['active_pause_seconds']=$measurement['pause_seconds'];
                $rows[$key]['tick_from']=$effectiveStart;
                $rows[$key]['tick_until']=$personTo;
            }
        }
        // Never add two active clocks for the same person in the visible scope.
        foreach($opens as $keys)if(count($keys)>1)foreach($keys as $key) {
            $rows[$key]['status']='review';$rows[$key]['active_since']=null;
            $rows[$key]['active_today_seconds']=0;$rows[$key]['session_seconds']=0;$rows[$key]['active_pause_seconds']=0;
        }
        $overlap=[];
        foreach($dayIntervals as $person=>$intervals)$overlap[$person]=OfficeInzetActualTime::overlaps($intervals);
        foreach($rows as &$entry)$entry['day_overlap']=$overlap[$entry['person_id']]??false;
        unset($entry);
        if(count($rows)>1000)throw new \RuntimeException('Klokscope onvolledig');
        $names=[];
        $ids=array_values(array_unique(array_column($rows,'person_id')));
        if($ids!==[]) {
            $q=$db->prepare('SELECT id,display_name,personnel_number FROM office_inzet_people WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
            $q->execute($ids);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $p)$names[(int)$p['id']]=(string)$p['display_name'].(!empty($p['personnel_number'])?' · '.$p['personnel_number']:'');
        }
        foreach($rows as &$entry)$entry['name']=$names[$entry['person_id']]??('Medewerker #'.$entry['person_id']);
        unset($entry);
        $rows=array_values($rows);
        usort($rows,static fn($a,$b)=>strcmp($a['name'],$b['name'])?:($a['project_id']<=>$b['project_id']));
        return ['as_of'=>$asOf,'date'=>$now->format('Y-m-d'),'rows'=>$rows,'breaks_available'=>false,'policy'=>OfficeInzetStandardTime::POLICY,'break_windows'=>$windows,'day_window'=>$window];
    }

    /** Same-origin read-only refresh. Never reload or overwrite an editable form. */
    public static function render(string $nonce,?int $project=null): string
    {
        $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $url='/office-test/projecten?view=inzet&live_clock=1'.($project===null?'':'&live_project='.$project);
        $html='<section class="project-panel inzet-live-panel" data-onsite-clock-url="'.$e($url).'"><h3>OnSite</h3>'
            .'<p data-clock-status role="status">Klokbron ophalen…</p>'
            .'<table class="inzet-live-summary"><thead><tr><th scope="col">Project</th><th scope="col">Netto uren</th></tr></thead><tbody data-clock-summary></tbody></table>'
            .'<details class="inzet-live-details"><summary>Details</summary>'
            .'<p>Netto uren zijn voorlopig. Dagvenster wordt server-side begrensd. Standaardpauzes: 09:30–09:45, 12:00–12:30 en 14:30–14:45. De normdag wordt pas bij beoordeling geboekt; originele IN/OUT-registraties blijven intact.</p>'
            .'<p data-clock-updated></p><div class="project-table-scroll"><table><thead><tr>'
            .'<th>Medewerker</th><th>Project</th><th>Status</th><th>Aanwezig sinds</th><th>Lopende bruto klok</th><th>Bruto binnen venster</th><th>Standaardpauze</th><th>Netto vandaag</th><th>Dagvenster</th></tr></thead><tbody data-clock-rows></tbody></table></div><section class="inzet-live-day-bars"><h4>Netto daguren per medewerker</h4><div data-clock-day-bars></div></section></details>'
            .'<noscript>Live weergave vereist JavaScript.</noscript></section>';
        $script=<<<'JS'
(function(){
  const root=document.querySelector('[data-onsite-clock-url]');
  if(!root)return;
  const tbody=root.querySelector('[data-clock-rows]'),note=root.querySelector('[data-clock-status]');
  const summary=root.querySelector('[data-clock-summary]'),updated=root.querySelector('[data-clock-updated]');
  const dayBars=root.querySelector('[data-clock-day-bars]');
  let sample=null,received=0,busy=false;
  const duration=value=>{
    const s=Math.max(0,Math.floor(value));
    return [Math.floor(s/3600),Math.floor(s/60)%60,s%60].map(n=>String(n).padStart(2,'0')).join(':');
  };
  function renderDayBar(target,day,showName=false){
    target.replaceChildren();
    if(!day)return;
    const label=document.createElement('small');
    const prefix=showName?day.name+' · ':'';
    if(day.blocked){
      label.textContent=prefix+'Netto daguren: controle nodig';
      target.append(label);return;
    }
    const seconds=Math.max(0,Math.floor(day.seconds));
    const over=seconds>28800;
    label.textContent=prefix+'Netto daguren (voorlopig, zichtbare projecten): '+duration(seconds)+' · '+(seconds/288).toLocaleString('nl-NL',{maximumFractionDigits:2})+'%'+(over?' · Boven 8 uur':'');
    const bar=document.createElement('progress');
    bar.className='inzet-actual-fill'+(over?' inzet-actual-over':'');
    bar.max=28800;bar.value=Math.min(seconds,28800);
    bar.setAttribute('aria-label','Netto daguren; geen goedkeuring');
    target.append(label,bar);
  }
  function render(){
    if(!sample)return;
    const age=Math.max(0,(performance.now()-received)/1000);
    const stale=age>35;
    const windowLabel=sample.day_window.start_label+'–'+sample.day_window.end_label;
    note.textContent=stale?'Verbinding niet actueel; klok stilgezet.':'';
    note.hidden=!stale;
    updated.textContent='Dagvenster '+windowLabel+' · Gecontroleerd '+new Date(sample.as_of*1000).toLocaleTimeString('nl-NL',{timeZone:'Europe/Brussels'})+' · '+sample.rows.length+' registratieregels';
    const fragment=document.createDocumentFragment(), compact=document.createDocumentFragment(), personRows=new Map(), dayTotals=new Map();
    for(const row of sample.rows){
      const tr=document.createElement('tr');
      const open=['active','waiting','capped'].includes(row.status);
      const running=['active','waiting'].includes(row.status);
      const estimate=sample.as_of+Math.min(age,35);
      const deltaStart=Math.max(sample.as_of,row.tick_from);
      const deltaEnd=Math.min(estimate,row.tick_until);
      const delta=running?Math.max(0,deltaEnd-deltaStart):0;
      const capped=row.status==='capped'||(running&&estimate>=row.tick_until);
      const waiting=running&&!capped&&estimate<row.tick_from;
      const review=row.status==='review'||row.day_overlap===true;
      const clock=review?'Controle nodig':open?duration(row.session_seconds+delta):'—';
      const gross=row.closed_seconds+row.active_today_seconds+delta;
      const windows=sample.break_windows||[];
      const additionalPause=running?windows.reduce((sum,w)=>sum+Math.max(0,Math.min(deltaEnd,w[1])-Math.max(deltaStart,w[0])),0):0;
      const pause=row.closed_pause_seconds+row.active_pause_seconds+additionalPause;
      const total=review?'Onvolledig':duration(gross);
      const net=review?'Onvolledig':duration(gross-pause);
      const inBreak=windows.some(w=>estimate>=w[0]&&estimate<w[1]);
      const state=review?'Controle nodig':capped?'Automatisch gestopt – uitklok ontbreekt':stale&&open?'Laatste stand':waiting?'Wacht op starttijd':open?(inBreak?'Standaardpauze':'Ingeklokt'):row.outside_window?'Buiten werktijd – controle':'Uitgeklokt';
      const endLabel=new Date(row.effective_end*1000).toLocaleTimeString('nl-NL',{timeZone:'Europe/Brussels',hour:'2-digit',minute:'2-digit'});
      const grantLabel=row.overtime?'Overwerk vrijgegeven tot '+endLabel:'Tot '+endLabel;
      const values=[row.name,row.project,state,row.start_label||'—',clock,total,review?'—':duration(pause),net,grantLabel];
      for(const value of values){const td=document.createElement('td');td.textContent=String(value);tr.append(td);}
      fragment.append(tr);
      // Presentation only: use the same validated net duration and status as details.
      const netSeconds=Math.max(0,Math.floor(gross-pause));
      const day=dayTotals.get(row.person_id)||{name:row.name,seconds:0,blocked:false};
      day.seconds+=netSeconds;
      day.blocked=day.blocked||stale||review||capped||waiting||row.outside_window;
      dayTotals.set(row.person_id,day);
      const tone=stale?'neutral':review||capped||waiting||row.outside_window||open&&inBreak?'orange':open?'green':'red';
      const symbol=stale?'○':review||capped||row.outside_window?'!':waiting||open&&inBreak?'Ⅱ':open?'●':'■';
      const compactRow=document.createElement('tr'), projectCell=document.createElement('td'), hoursCell=document.createElement('td');
      projectCell.textContent=row.project;
      const chip=document.createElement('span');
      chip.className='inzet-live-hours inzet-live-'+tone;
      const accessibleState=stale?'Laatste stand; verbinding niet actueel':state;
      chip.title=accessibleState;
      const icon=document.createElement('span');icon.setAttribute('aria-hidden','true');icon.textContent=symbol;
      const label=document.createElement('span');label.className='inzet-live-status-text';label.textContent=accessibleState+': ';
      chip.append(icon,label,document.createTextNode(net));
      hoursCell.append(chip);compactRow.append(projectCell,hoursCell);compact.append(compactRow);
      const list=personRows.get(row.person_id)||[];
      list.push(row.project+': '+state+' · '+net+' netto ('+total+' bruto)');personRows.set(row.person_id,list);
    }
    if(!sample.rows.length){
      const tr=document.createElement('tr'),td=document.createElement('td');td.colSpan=9;td.textContent='Geen zichtbare aanwezigheid vandaag.';tr.append(td);fragment.append(tr);
      const empty=document.createElement('tr'),cell=document.createElement('td');cell.colSpan=2;cell.textContent='Geen registraties vandaag.';empty.append(cell);compact.append(empty);
    }
    tbody.replaceChildren(fragment);
    summary.replaceChildren(compact);
    dayBars.replaceChildren();
    for(const day of dayTotals.values()){
      const item=document.createElement('div');item.className='inzet-day-actual';renderDayBar(item,day,true);dayBars.append(item);
    }
    for(const cell of document.querySelectorAll('[data-onsite-day-person]')){
      if(cell.dataset.onsiteDayDate===sample.date)renderDayBar(cell,dayTotals.get(Number(cell.dataset.onsiteDayPerson)));
    }
    for(const cell of document.querySelectorAll('[data-onsite-live-person]')){
      if(cell.dataset.onsiteLiveDate!==sample.date){cell.textContent='';continue;}
      cell.textContent=(personRows.get(Number(cell.dataset.onsiteLivePerson))||[]).join(' | ');
    }
  }
  async function poll(){
    if(busy||document.hidden)return;
    busy=true;
    try{
      const response=await fetch(root.dataset.onsiteClockUrl,{credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json'}});
      if(!response.ok||!(response.headers.get('content-type')||'').includes('application/json'))throw Error('clock');
      const data=await response.json();
      if(!Number.isFinite(data.as_of)||typeof data.date!=='string'||!Array.isArray(data.rows)||!data.day_window||typeof data.day_window.start_label!=='string'||typeof data.day_window.end_label!=='string')throw Error('clock');
      if(sample&&sample.date!==data.date){
        for(const cell of document.querySelectorAll('[data-onsite-day-person]'))if(cell.dataset.onsiteDayDate===sample.date)cell.textContent='Ververs voor afgesloten daguren';
      }
      sample=data;received=performance.now();render();
    }catch(error){
      const lastDate=sample?.date||new Date().toLocaleDateString('sv-SE',{timeZone:'Europe/Brussels'});
      sample=null;tbody.replaceChildren();summary.replaceChildren();dayBars.replaceChildren();
      for(const cell of document.querySelectorAll('[data-onsite-day-person]'))if(cell.dataset.onsiteDayDate===lastDate)cell.textContent='Netto daguren: bron niet beschikbaar';
      note.hidden=false;updated.textContent='';
      note.textContent='OnSite-klokbron niet beschikbaar. Geen geschatte uren.';
      for(const cell of document.querySelectorAll('[data-onsite-live-person]'))cell.textContent='';
    }finally{busy=false;}
  }
  poll();setInterval(render,1000);setInterval(poll,15000);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll();});
})();
JS;
        return $html.'<script nonce="'.$e($nonce).'">'.$script.'</script>';
    }
}
