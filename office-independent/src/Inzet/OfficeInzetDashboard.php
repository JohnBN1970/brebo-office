<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

/** Compact operations dashboard, exclusively on authorized read-side data. */
final class OfficeInzetDashboard
{
    public static function render(array $projects,?int $visibleSupplierWeeks=null,?array $week=null): string
    {
        require_once __DIR__.'/OfficeInzetWeekSnapshot.php';
        require_once __DIR__.'/OfficeInzetCalendar.php';
        $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $format=static fn(?int $v)=>$v===null?'Niet beschikbaar':number_format($v/60,2,',','.').' u';
        $html='<div class="inzet-dashboard" aria-label="Inzet werkplek">';
        if ($week===null) return $html.'<p>Weekbronnen niet beschikbaar.</p></div>';
        $monday=$week['monday'];
        $link=static fn($tab,$day)=>'/office-test/projecten?'.http_build_query(['view'=>'inzet','tab'=>$tab,'year'=>$day->format('o'),'week'=>$day->format('W')]);
        $html.='<div class="inzet-dash-head"><div><h2>Arbeid &amp; Inzet</h2><p>Week '.$e($monday->format('W / o')).' · '.$e($monday->format('d-m')).' t/m '.$e($monday->modify('+6 days')->format('d-m')).' · zichtbare projecten</p></div><nav aria-label="Weeknavigatie"><a href="'.$e($link('overzicht',$monday->modify('-7 days'))).'">← Vorige</a> <a href="/office-test/projecten?view=inzet&amp;tab=overzicht">Huidige week</a> <a href="'.$e($link('overzicht',$monday->modify('+7 days'))).'">Volgende →</a></nav></div>';
        $people=[];
        foreach(['planned','registered','approved'] as $source) foreach(array_keys($week[$source]??[]) as $id) if((int)$id>0)$people[(int)$id]=true;
        $capacity=null;$rest=null;
        if($week['team']!==null&&$week['availability']!==null&&$week['closed_holidays']!==null) {
            $capacity=0;$rest=$week['planned']===null?null:0;
            foreach($week['team'] as $person) {
                for($i=0;$i<7;$i++) {
                    $day=$monday->modify('+'.$i.' days');
                    $ref=OfficeInzetCalendar::day($day,$week['availability'][$person]??[],$week['closed_holidays'])['capacity'];
                    $capacity+=$ref;
                    if($rest!==null)$rest+=max(0,$ref-($week['planned'][$person][$day->format('Y-m-d')]??0));
                }
            }
        }
        $cards=[
            ['Beschikbare dagreferentie',$format($capacity),'Actieve zichtbare teamleden; geen contracturen'],
            ['Restreferentie team',$format($rest),'Per medewerker en dag; excl. gedeeltelijk verlof'],
            ['Geplande uren',$format(OfficeInzetWeekSnapshot::total($week['planned'])),'Arbeidsplanning'],
            ['Bruto klokuren',$format(OfficeInzetWeekSnapshot::total($week['registered'])),'Oorspronkelijke afgesloten kloktijd'],
            ['Netto klokuren',$format(OfficeInzetWeekSnapshot::total($week['actual_net']??null)),'Standaardpauzes afgetrokken; vóór urencontrole'],
            ['Goedgekeurde normuren',$format(OfficeInzetWeekSnapshot::total($week['approved'])),'Afzonderlijke beslissing; maximaal 8 uur standaard per dag'],
            ['Medewerkers met uren',($week['planned']===null&&$week['registered']===null&&$week['approved']===null)?'Niet beschikbaar':(string)count($people),'Unieke personen in beschikbare weekbronnen'],
        ];
        $html.='<div class="inzet-kpis">';
        foreach($cards as [$title,$value,$note])$html.='<article class="inzet-kpi"><span>'.$e($title).'</span><strong>'.$e($value).'</strong><small>'.$e($note).'</small></article>';
        $html.='</div>';
        if ($week['warnings']!==[]) $html.='<p role="status" class="inzet-source-note">'.$e(implode(' ',$week['warnings'])).'</p>';
        $html.='<div class="inzet-dash-grid"><section class="inzet-dash-panel"><h3>Werkvoorraad</h3>'
            .'<a class="inzet-dash-action" href="'.$e($link('planning',$monday)).'">Arbeidsplanning bekijken en aanpassen</a>'
            .'<a class="inzet-dash-action" href="'.$e('/office-test/projecten?'.http_build_query(['view'=>'inzet','tab'=>'controle','week'=>$monday->format('o-\WW')])).'">OnSite-registraties en urencontrole</a>'
            .'<a class="inzet-dash-action" href="/office-test/projecten?view=inzet&amp;tab=onsite">OnSite-apparaten beheren</a></section>';
        $html.='<section class="inzet-dash-panel"><h3>Agenda · verlof en feestdagen</h3>';
        $shown=false;
        for($i=0;$i<7;$i++) {
            $day=$monday->modify('+'.$i.' days');
            $info=OfficeInzetCalendar::day($day,[],$week['closed_holidays']);
            $parts=[];
            if($info['holiday']!=='')$parts[]=$info['holiday'].($info['closed']===null?' · sluitingsbeleid onbekend':($info['closed']?' · gesloten / weekend':' · feestdag, geen bedrijfssluiting ingesteld'));
            foreach($week['availability']??[] as $person=>$periods) {
                $p=OfficeInzetCalendar::day($day,$periods,$week['closed_holidays']);
                if($p['absence']!=='')$parts[]=($week['names'][$person]??('Medewerker #'.$person)).' · '.$p['absence'].($p['full_absence']?'':' (deel van dag)');
            }
            if($parts!==[]) {
                $shown=true;
                $html.='<div class="inzet-agenda-day"><strong>'.$e($day->format('d-m')).'</strong><span>'.$e(implode(' · ',$parts)).'</span></div>';
            }
        }
        if(!$shown)$html.='<p>Geen zichtbare verlofperioden of feestdagen in deze week.</p>';
        if($week['availability']===null)$html.='<p>Verlofbron niet beschikbaar; geen volledigheidsclaim.</p>';
        $html.='</section></div><section class="inzet-dash-panel"><h3>Uren per werkdag</h3><div class="inzet-dash-charts">';
        $max=1;$daily=[];
        foreach(['planned'=>'Gepland','registered'=>'Geregistreerd','approved'=>'Goedgekeurd'] as $source=>$label) {
            if($week[$source]===null){$daily[$source]=null;continue;}
            $daily[$source]=[];
            for($i=0;$i<7;$i++) {
                $date=$monday->modify('+'.$i.' days')->format('Y-m-d');$value=0;
                foreach($week[$source] as $personDays)$value+=$personDays[$date]??0;
                $daily[$source][$i]=$value;$max=max($max,$value);
            }
        }
        foreach(['planned'=>'Gepland','registered'=>'Geregistreerd','approved'=>'Goedgekeurd'] as $source=>$label) {
            $html.='<div class="inzet-chart"><h4>'.$e($label).'</h4>';
            if($daily[$source]===null)$html.='<p>Bron niet beschikbaar</p>';
            else foreach(['Ma','Di','Wo','Do','Vr','Za','Zo'] as $i=>$day) {
                $value=$daily[$source][$i];
                $html.='<div class="inzet-chart-row"><span>'.$day.'</span><meter min="0" max="'.$max.'" value="'.$value.'" aria-label="'.$e($label.' '.$day).'"></meter><strong>'.$e($format($value)).'</strong></div>';
            }
            $html.='</div>';
        }
        return $html.'</div></section><p class="inzet-source-note">Registratie is geen goedkeuring. Alle totalen zijn beperkt tot de zichtbare projectscope; geen afgeleide loonboekingen.</p></div>';
    }
}
