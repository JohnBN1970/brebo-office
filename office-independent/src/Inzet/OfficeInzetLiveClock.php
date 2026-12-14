<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

require_once __DIR__.'/OfficeInzetOvertimePolicy.php';

/** Provisional presence from the authenticated native OnSite inbox.
 * Standard deduction is a rule-based estimate, not observed break evidence. */
final class OfficeInzetLiveClock
{
    public static function read(PDO $db,string $operator,array $projects,?DateTimeImmutable $now=null): array
    {
        require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
        require_once __DIR__.'/OfficeInzetHoursOverview.php';
        require_once __DIR__.'/OfficeInzetCalendar.php';
        require_once __DIR__.'/OfficeInzetActualTime.php';
        $now=($now??new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('Europe/Brussels'));
        $asOf=$now->getTimestamp();
        $day=$now->setTime(0,0)->getTimestamp();
        $until=$now->setTime(0,0)->modify('+1 day')->getTimestamp();
        $windows=OfficeInzetStandardTime::windows($day,$until);
        // Only explicitly active CompanyControl grants may extend the standard window.
        $windowStart=$now->setTime(6,0)->getTimestamp();
        $windowEnd=$now->setTime(18,0)->getTimestamp();
        $grantAvailable=false;
        $grantCheck=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='office_inzet_overtime_grants'");
        $grantAvailable=(int)$grantCheck->fetchColumn()===1;
        $grantQuery=$grantAvailable?$db->prepare("SELECT MAX(allowed_until) FROM office_inzet_overtime_grants WHERE project_id=? AND person_id=? AND work_date=? AND status='active' AND allowed_until>?"):null;
        if(count($projects)>100)throw new \RuntimeException('Te brede klokscope');
        $check=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='office_onsite_event_inbox'");
        if((int)$check->fetchColumn()!==1)throw new \RuntimeException('OnSite inbox niet beschikbaar');
        $repo=new OfficeInzetHoursOverview($db);
        $rows=[];$seen=[];$opens=[];
        foreach($projects as $project) {
            $id=(int)($project['id']??0);
            if($id<1||isset($seen[$id]))continue;
            $seen[$id]=true;
            $evidence=$repo->forProject($operator,$id);
            if(!$evidence['available']||!array_key_exists('active',$evidence))throw new \RuntimeException('Geen native klokbron');
            $title=(string)($project['title']??('Project #'.$id));
            $row=static fn(int $person):array=>['person_id'=>$person,'project_id'=>$id,'project'=>$title,'closed_seconds'=>0,'active_since'=>null,
                    'active_today_seconds'=>0,'session_seconds'=>0,'closed_pause_seconds'=>0,'active_pause_seconds'=>0,'tick_until'=>0,'status'=>'closed','start_label'=>''];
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
                $measurement=OfficeInzetStandardTime::measure(max($start,$day),min($end,$until));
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
                if($start>$asOf||$asOf-$start>=86400||isset($ambiguous[(string)$entry['arrival_event_id']])||$rows[$key]['status']==='review') {
                    $rows[$key]['status']='review';continue;
                }
                // Yesterday's open IN must never restart today's clock.
                $grantEnd=null;
                if($grantQuery!==null){
                    $grantQuery->execute([$id,$person,$now->format('Y-m-d'),$now->format('Y-m-d').' 18:00:00']);
                    $granted=$grantQuery->fetchColumn();
                    if(is_string($granted)&&$granted!=='') {
                        $grantEnd=(new DateTimeImmutable($granted,new DateTimeZone('Europe/Brussels')));
                    }
                }
                $allowedEnd=OfficeInzetOvertimePolicy::effectiveEnd(
                    (new DateTimeImmutable('@'.$windowEnd))->setTimezone($now->getTimezone()),
                    $grantEnd,
                    (new DateTimeImmutable('@'.$until))->setTimezone($now->getTimezone())
                )->getTimestamp();
                if($start<$day){$rows[$key]['status']='review';continue;}
                // Freeze at the currently effective authorization end. A revoked
                // grant never permits the clock to keep advancing past 18:00.
                $effectiveAsOf=min($asOf,$allowedEnd);
                $effectiveStart=max($start,$windowStart);
                $rows[$key]['status']=$asOf>=$allowedEnd?'review':'active';
                $rows[$key]['active_since']=$effectiveStart;
                $rows[$key]['session_seconds']=max(0,$effectiveAsOf-$effectiveStart);
                $measurement=OfficeInzetStandardTime::measure(min($effectiveStart,$effectiveAsOf),max($effectiveStart,$effectiveAsOf));
                $rows[$key]['active_today_seconds']=$measurement['gross_seconds'];
                $rows[$key]['active_pause_seconds']=$measurement['pause_seconds'];
                $rows[$key]['tick_until']=$allowedEnd;
            }
        }
        // Never add two active clocks for the same person in the visible scope.
        foreach($opens as $keys)if(count($keys)>1)foreach($keys as $key) {
            $rows[$key]['status']='review';$rows[$key]['active_since']=null;
            $rows[$key]['active_today_seconds']=0;$rows[$key]['session_seconds']=0;$rows[$key]['active_pause_seconds']=0;
        }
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
        return ['as_of'=>$asOf,'date'=>$now->format('Y-m-d'),'rows'=>$rows,'breaks_available'=>false,'policy'=>OfficeInzetStandardTime::POLICY,'break_windows'=>$windows];
    }

    /** Same-origin read-only refresh. Never reload or overwrite an editable form. */
    public static function render(string $nonce,?int $project=null): string
    {
        $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $url='/office-test/projecten?view=inzet&live_clock=1'.($project===null?'':'&live_project='.$project);
        $html='<section class="project-panel inzet-live-panel" data-onsite-clock-url="'.$e($url).'"><h3>OnSite · lopende klokregistraties</h3>'
            .'<p>Bruto kloktijd blijft intact. Netto werktijd loopt mee onder aftrek van verstreken standaardpauzes (09:30–09:45, 12:00–12:30, 14:30–14:45). Dit is voorlopig; de normdag wordt pas bij beoordeling geboekt.</p>'
            .'<p data-clock-status role="status">Klokbron ophalen…</p><div class="project-table-scroll"><table><thead><tr>'
            .'<th>Medewerker</th><th>Project</th><th>Status</th><th>Aanwezig sinds</th><th>Lopende bruto klok</th><th>Bruto vandaag</th><th>Standaardpauze</th><th>Netto vandaag</th></tr></thead><tbody data-clock-rows></tbody></table></div>'
            .'<noscript>Live weergave vereist JavaScript.</noscript></section>';
        $script=<<<'JS'
(function(){
  const root=document.querySelector('[data-onsite-clock-url]');
  if(!root)return;
  const tbody=root.querySelector('[data-clock-rows]'),note=root.querySelector('[data-clock-status]');
  let sample=null,received=0,busy=false;
  const duration=value=>{
    const s=Math.max(0,Math.floor(value));
    return [Math.floor(s/3600),Math.floor(s/60)%60,s%60].map(n=>String(n).padStart(2,'0')).join(':');
  };
  function render(){
    if(!sample)return;
    const age=Math.max(0,(performance.now()-received)/1000);
    const stale=age>35;
    note.textContent=stale?'Verbinding niet actueel; klok stilgezet.':'Gecontroleerd '+new Date(sample.as_of*1000).toLocaleTimeString('nl-NL',{timeZone:'Europe/Brussels'})+' · '+sample.rows.length+' medewerker-projectcombinaties';
    const fragment=document.createDocumentFragment(), personRows=new Map();
    for(const row of sample.rows){
      const tr=document.createElement('tr');
      const delta=row.status==='active'&&!stale?Math.min(age,35,Math.max(0,row.tick_until-sample.as_of)):0;
      const review=row.status==='review'||(row.status==='active'&&sample.as_of+delta>=row.tick_until);
      const clock=review?(row.session_seconds>0?duration(row.session_seconds)+' · controle':'Controle nodig'):row.status==='active'?duration(row.session_seconds+delta):'—';
      const gross=row.closed_seconds+row.active_today_seconds+delta;
      const windows=sample.break_windows||[];
      const additionalPause=row.status==='active'?windows.reduce((sum,w)=>sum+Math.max(0,Math.min(sample.as_of+delta,w[1])-Math.max(sample.as_of,w[0])),0):0;
      const pause=row.closed_pause_seconds+row.active_pause_seconds+additionalPause;
      const total=review?duration(gross)+' · voorlopig':duration(gross);
      const net=review?duration(Math.max(0,gross-pause))+' · voorlopig':duration(Math.max(0,gross-pause));
      const inBreak=windows.some(w=>sample.as_of+delta>=w[0]&&sample.as_of+delta<w[1]);
      const state=review?'Controle nodig':row.status==='active'?(stale?'Laatste stand':inBreak?'Standaardpauze':'Ingeklokt'):'Uitgeklokt';
      const values=[row.name,row.project,state,row.start_label||'—',clock,total,review?'—':duration(pause),net];
      for(const value of values){const td=document.createElement('td');td.textContent=String(value);tr.append(td);}
      fragment.append(tr);
      const list=personRows.get(row.person_id)||[];
      list.push(row.project+': '+state+' · '+net+' netto ('+total+' bruto)');personRows.set(row.person_id,list);
    }
    if(!sample.rows.length){const tr=document.createElement('tr'),td=document.createElement('td');td.colSpan=8;td.textContent='Geen zichtbare aanwezigheid vandaag.';tr.append(td);fragment.append(tr);}
    tbody.replaceChildren(fragment);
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
      if(!Number.isFinite(data.as_of)||typeof data.date!=='string'||!Array.isArray(data.rows))throw Error('clock');
      sample=data;received=performance.now();render();
    }catch(error){
      sample=null;tbody.replaceChildren();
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
