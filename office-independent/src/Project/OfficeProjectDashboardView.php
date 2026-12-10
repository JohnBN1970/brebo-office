<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/** Compact, read-only dashboard. Unknown source values remain unknown. */
final class OfficeProjectDashboardView
{
    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function money(?int $cents): string
    {
        return $cents===null?'—':'€ '.number_format($cents/100,2,',','.');
    }

    public static function metric(string $label, string $value, string $note=''): string
    {
        return '<article class="project-metric"><span>'.self::e($label).'</span><strong>'.self::e($value).'</strong>'
            .($note!==''?'<small>'.self::e($note).'</small>':'').'</article>';
    }

    /** The top line is cumulative booked invoices. Both filled segments use gross cents. */
    public static function finance(?array $position, ?int $budget, string $base, ?array $costs=null, ?array $labor=null, ?int $total=null): string
    {
        $html='<div class="project-chart-content"><div class="project-chart-title"><div><h3>Betaalpositie inkoopfacturen</h3>'
            .'<p class="project-muted">Cumulatief per maand · inclusief btw · alleen actieve, toegankelijke geboekte facturen die geheel bij dit project horen.</p></div>'
            .'<a href="'.self::e($base.'&tab=inkoop').'">Inkoop openen</a></div>';
        $costSummary=self::costSummary($budget,$costs,$labor,$total);
        if ($position===null) return $html.'<p class="project-chart-empty">Betaalgegevens niet beschikbaar. Er worden geen bedragen geschat.</p>'.$costSummary.'</div>';
        if ($position['mixed_count']>0) $html.='<p role="status" class="project-chart-note">Facturen verdeeld over meerdere projecten zijn niet meegenomen in de betaalverdeling; er is geen bewezen betaaltoerekening per project.</p>';
        if ($position['invoice_count']===0) return $html.'<p class="project-chart-empty">Geen geschikte geboekte inkoopfacturen beschikbaar.</p>'.$costSummary.'</div>';
        $html.='<div class="project-chart-totals">'
            .self::metric('Betaald',self::money($position['paid_cents']),'Inclusief btw')
            .self::metric('Openstaand',self::money($position['open_cents']),'Inclusief btw')
            .self::metric('Totaal geboekt',self::money($position['booked_cents']),'Inclusief btw').'</div>';
        $months=$position['months'];
        $n=count($months);
        if ($n===0) return $html.$costSummary.'</div>';
        $scale=max(1,$position['booked_cents']);
        $chartWidth=620;$left=104;$right=724;$top=26;$bottom=206;$height=$bottom-$top;
        $step=$chartWidth/$n;$bar=min(35,$step*.58);
        $svg='<svg class="project-cost-chart" viewBox="0 0 744 242" role="img" aria-labelledby="project-cost-chart-title project-cost-chart-description">'
            .'<title id="project-cost-chart-title">Betaalde en openstaande inkoopfacturen per maand</title>'
            .'<desc id="project-cost-chart-description">Gestapelde maandkolommen met een lijn voor het geboekte totaal. Exacte bedragen staan ook in de tabel onder de grafiek.</desc>';
        for($tick=0;$tick<=4;$tick++){
            $y=$bottom-$height*$tick/4;
            $value=(int)round($scale*$tick/4);
            $svg.='<line class="project-chart-gridline" x1="'.$left.'" y1="'.$y.'" x2="'.$right.'" y2="'.$y.'"/>'
                .'<text class="project-chart-axis" x="'.($left-8).'" y="'.($y+4).'" text-anchor="end">'.self::e(self::money($value)).'</text>';
        }
        $points=[];$table='';
        foreach($months as $i=>$m){
            $x=$left+$step*($i+.5);
            $paidH=$height*($m['paid_cents']/$scale);
            $openH=$height*($m['open_cents']/$scale);
            $y=$bottom-$paidH-$openH;
            $date=substr($m['month'],5,2).'/'.substr($m['month'],0,4);
            $label=$date.' · betaald '.self::money($m['paid_cents']).' · openstaand '.self::money($m['open_cents']).' · totaal '.self::money($m['booked_cents']);
            $svg.='<g><title>'.self::e($label).'</title><rect class="project-chart-paid" x="'.round($x-$bar/2,2).'" y="'.round($bottom-$paidH,2).'" width="'.round($bar,2).'" height="'.round($paidH,2).'"/>'
                .'<rect class="project-chart-open" x="'.round($x-$bar/2,2).'" y="'.round($y,2).'" width="'.round($bar,2).'" height="'.round($openH,2).'"/></g>';
            $points[]=round($x,2).','.round($y,2);
            if ($n<=6||$i%2===0||$i===$n-1) $svg.='<text class="project-chart-axis" x="'.round($x,2).'" y="226" text-anchor="middle">'.self::e(substr($date,0,3).substr($date,-2)).'</text>';
            $table.='<tr><th scope="row">'.self::e($date).'</th><td>'.self::money($m['paid_cents']).'</td><td>'.self::money($m['open_cents']).'</td><td>'.self::money($m['booked_cents']).'</td></tr>';
        }
        if ($n>1) $svg.='<polyline class="project-chart-total" points="'.implode(' ',$points).'"/>';
        else {
            [$x,$y]=explode(',',$points[0]);$svg.='<circle class="project-chart-total-point" cx="'.$x.'" cy="'.$y.'" r="4"/>';
        }
        $html.='<div class="project-chart-viewport">'.$svg.'</svg></div>'
            .'<div class="project-chart-legend"><span><i class="project-chart-paid"></i>Betaald</span><span><i class="project-chart-open"></i>Openstaand</span><span><i class="project-chart-total-key"></i>Totaal geboekt</span></div>'
            .'<p class="project-muted">Peildatum '.self::e($position['as_of']).'. Gereconstrueerd uit nog actieve boekingen en geregistreerde betalingen; tegenboekingen zijn uitgesloten. Dit is geen volledige projectkostprijs of historische balans.</p>'
            .'<p class="project-muted">Geen begrotingslijn op de bruto betaalgrafiek. Netto kosten en begroting staan afzonderlijk hieronder.</p>'
            .'<details class="project-chart-details"><summary>Bedragen per maand bekijken</summary><div class="project-table-scroll"><table><thead><tr><th scope="col">Maand</th><th scope="col">Betaald</th><th scope="col">Openstaand</th><th scope="col">Totaal</th></tr></thead><tbody>'.$table.'</tbody></table></div></details>';
        return $html.$costSummary.'</div>';
    }

    /** Budget and booked net costs are a separate comparison, not a VAT-inclusive payment balance. */
    private static function costSummary(?int $budget,?array $costs,?array $labor,?int $total): string
    {
        $html='<div class="project-chart-budget"><h3>Kostenbewaking excl. btw</h3>'
            .'<strong>Werkbegroting excl. btw: '.self::money($budget).'</strong>'
            .'<span>Geboekte inkoop (toegankelijk projectaandeel): '.self::money($costs['purchase_cents']??null).'</span>'
            .'<span>Overige rechtstreeks geboekte kosten: '.self::money($costs['manual_cents']??null).'</span>'
            .'<span>Gewaardeerde goedgekeurde arbeidsuren: '.self::money($labor['cents']??null).'</span>';
        if(($costs['manual_labor_entries']??0)>0) $html.='<span>Handmatig geboekte arbeid: '.self::money($costs['manual_labor_cents']).'</span>';
        if(($costs['legacy_hours_entries']??0)>0) $html.='<span>Historische Finance-urenboekingen: '.self::money($costs['legacy_hours_cents']).'</span>';
        $html.='<strong>Zichtbaar geboekt samen: '.self::money($total).'</strong>';
        if($budget!==null && $total!==null){
            $scale=max(1,$budget,$total);
            foreach(['Vastgestelde werkbegroting'=>$budget,'Zichtbaar geboekt'=>$total] as $label=>$amount) {
                $html.='<div class="project-chart-hour-row"><span>'.self::e($label).' · '.self::money($amount).'</span><progress class="project-progress" max="'.$scale.'" value="'.$amount.'" aria-label="'.self::e($label).'"></progress></div>';
            }
        }
        if(($costs['manual_labor_entries']??0)>0||($costs['legacy_hours_entries']??0)>0)
            $html.='<p class="project-chart-note">Arbeidsboekingen uit verschillende bronnen moeten eerst worden gereconcilieerd; geen mogelijk dubbel geteld totaal.</p>';
        return $html.'<small>Actieve, toegankelijke boekingen en gevalideerde arbeidswaarderingen. Geen volledige kostenreconciliatie, geen kostenprognose en geen tijdgefaseerde begroting. Verplichtingen en conceptfacturen tellen hier niet mee.</small></div>';
    }

    /** A single dashboard panel, native links rather than a new JavaScript dependency. */
    public static function chart(string $mode,string $base,string $content): string
    {
        $html='<section class="project-panel project-chart-panel" aria-label="Projectbeheersing"><h2>Projectbeheersing</h2><nav class="project-chart-tabs" aria-label="Grafiekweergave">';
        foreach(['finance'=>'Financieel','hours'=>'Uren','progress'=>'Voortgang'] as $key=>$label) {
            $html.='<a href="'.self::e($base.'&tab=overzicht&chart='.$key).'#project-chart"'.($mode===$key?' aria-current="page"':'').'>'.$label.'</a>';
        }
        return $html.'</nav><div id="project-chart">'.$content.'</div></section>';
    }

    public static function hours(?int $registered,?int $approved,string $base,?string $budget=null,?array $history=null,?int $valued=null): string
    {
        $format=static fn(?int $seconds):string=>$seconds===null?'—':number_format($seconds/3600,2,',','.').' uur';
        $budgetLabel=$budget===null?'—':number_format((float)$budget,2,',','.').' uur';
        $html='<div class="project-chart-content"><h3>Urenbewaking</h3><div class="project-chart-totals">'
            .self::metric('Begrote uren',$budgetLabel,'Vergrendelde geaccepteerde calculatie')
            .self::metric('Goedgekeurde uren',$format($approved),'Canonieke urenregistratie')
            .self::metric('Gewaardeerde uren',$format($valued),'Financiële arbeidswaardering').'</div>';
        $max=max(1,(float)($budget??0),($approved??0)/3600);
        foreach([['Begrote uren',$budget===null?null:(float)$budget,$budgetLabel],['Goedgekeurde uren',$approved===null?null:$approved/3600,$format($approved)]] as [$label,$value,$shown]) {
            if ($value!==null) $html.='<div class="project-chart-hour-row"><span>'.self::e($label).' · '.self::e($shown).'</span><progress class="project-progress" max="'.$max.'" value="'.$value.'" aria-label="'.self::e($label).'"></progress></div>';
        }
        if($history!==null){
            $html.='<p class="project-muted">Peildatum '.self::e($history['as_of']).' · '.(int)$history['entries'].' goedgekeurde urenboekingen.</p>';
            if($history['months']!==[]){
                $html.='<details class="project-chart-details"><summary>Goedgekeurde uren per maand</summary><div class="project-table-scroll"><table><thead><tr><th>Maand</th><th>Goedgekeurd</th><th>Cumulatief</th></tr></thead><tbody>';
                foreach($history['months'] as $m)$html.='<tr><th scope="row">'.self::e($m['period']).'</th><td>'.self::e($format($m['seconds'])).'</td><td>'.self::e($format($m['cumulative_seconds'])).'</td></tr>';
                $html.='</tbody></table></div></details><p class="project-muted">Laatste twaalf maanden met urenboekingen; cumulatief omvat ook eerdere boekingen.</p>';
            }
        }
        if($registered!==null) $html.='<p class="project-muted">OnSite-aanwezigheid uit de zichtbare sessies: '.self::e($format($registered)).'. Aanwezigheid is geen goedkeuring.</p>';
        return $html.'<p class="project-muted">De begrote uren betreffen de volledige vastgestelde projectomvang, niet een tijdgefaseerde planning. Niet-gewaardeerde goedgekeurde uren tellen wel mee in het werkelijke urentotaal.</p><a href="'.self::e($base.'&tab=arbeid-inzet').'">Inzet openen</a></div>';
    }

    public static function progress(string $planHtml,string $base,?array $planning=null): string
    {
        $html='<div class="project-chart-content"><h3>Planning en realisatie</h3>';
        if($planning!==null){
            $counts=$planning['counts'];$active=$planning['active'];
            $html.='<div class="project-chart-totals">'
                .self::metric('Activiteiten afgerond',$counts['done'].' / '.$active,'Status van niet-geannuleerde, niet-conceptactiviteiten')
                .self::metric('Einddatum verstreken',(string)$planning['overdue'],'Nog niet afgerond')
                .self::metric('Conceptactiviteiten',(string)$counts['draft'],'Nog niet in actieve planning').'</div>';
            if($active>0){
                foreach(['Gepland'=>$counts['planned'],'Gereed voor uitvoering'=>$counts['ready'],'In uitvoering'=>$counts['in_progress'],'Afgerond'=>$counts['done']] as $label=>$value){
                    $html.='<div class="project-chart-hour-row"><span>'.self::e($label).' · '.$value.'</span><progress class="project-progress" max="'.$active.'" value="'.$value.'" aria-label="'.self::e($label).'"></progress></div>';
                }
            }
            $html.='<p class="project-muted">'.(int)$planning['undated'].' actieve open activiteiten zonder einddatum · '.(int)$counts['cancelled'].' geannuleerd. Peildatum '.self::e($planning['as_of']).'.</p>';
        } else $html.='<p class="project-chart-empty">WBS-planningsstatus niet beschikbaar.</p>';
        return $html.$planHtml.'<p class="project-muted">Activiteitentellingen zijn geen gewogen fysieke uitvoeringspercentages. Woningverdeling en verstreken tijd tellen niet als uitvoeringsvoortgang.</p><a href="'.self::e($base.'&tab=planning').'">Planning openen</a></div>';
    }

    public static function layout(string $metrics,string $chart,string $plan,string $attention,string $buildings,string $team): string
    {
        return '<div class="project-dashboard project-dashboard-compact"><h2>Project in één oogopslag</h2>'.$metrics.$chart
            .'<div class="project-dashboard-grid">'
            .'<article class="project-panel"><h3>Planning &amp; uitvoering</h3>'.$plan.'</article>'
            .'<article class="project-panel"><h3>Aandachtspunten</h3>'.$attention.'</article>'
            .'<article class="project-panel"><h3>Gebouwen</h3>'.$buildings.'</article>'
            .'<article class="project-panel"><h3>Projectteam</h3>'.$team.'</article>'
            .'</div></div>';
    }
}
