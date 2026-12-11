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
    public static function finance(?array $position, ?int $budget, string $base): string
    {
        $html='<div class="project-chart-content"><div class="project-chart-title"><div><h3>Betaalpositie inkoopfacturen</h3>'
            .'<p class="project-muted">Cumulatief per maand · inclusief btw · alleen actieve, toegankelijke geboekte facturen die geheel bij dit project horen.</p></div>'
            .'<a href="'.self::e($base.'&tab=inkoop').'">Inkoop openen</a></div>';
        if ($position===null) return $html.'<p class="project-chart-empty">Betaalgegevens niet beschikbaar. Er worden geen bedragen geschat.</p></div>';
        if ($position['mixed_count']>0) $html.='<p role="status" class="project-chart-note">Facturen verdeeld over meerdere projecten zijn niet meegenomen in de betaalverdeling; er is geen bewezen betaaltoerekening per project.</p>';
        if ($position['invoice_count']===0) return $html.'<p class="project-chart-empty">Geen geschikte geboekte inkoopfacturen beschikbaar.</p></div>';
        $html.='<div class="project-chart-totals">'
            .self::metric('Betaald',self::money($position['paid_cents']),'Inclusief btw')
            .self::metric('Openstaand',self::money($position['open_cents']),'Inclusief btw')
            .self::metric('Totaal geboekt',self::money($position['booked_cents']),'Inclusief btw').'</div>';
        $months=$position['months'];
        $n=count($months);
        if ($n===0) return $html.'</div>';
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
            .'<div class="project-chart-budget"><strong>Werkbegroting excl. btw: '.self::money($budget).'</strong><span>Geboekte inkoop in deze selectie excl. btw: '.self::money($position['net_cents']).'</span>'
            .'<small>Geen begrotingslijn op de bruto betaalgrafiek. Arbeid, overige kosten en nog niet gefactureerde verplichtingen zijn hier niet bijgeteld.</small></div>'
            .'<details class="project-chart-details"><summary>Bedragen per maand bekijken</summary><div class="project-table-scroll"><table><thead><tr><th scope="col">Maand</th><th scope="col">Betaald</th><th scope="col">Openstaand</th><th scope="col">Totaal</th></tr></thead><tbody>'.$table.'</tbody></table></div></details>';
        return $html.'</div>';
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

    public static function hours(?int $registered,?int $approved,string $base): string
    {
        $format=static fn(?int $seconds):string=>$seconds===null?'—':number_format($seconds/3600,1,',','.').' uur';
        $html='<div class="project-chart-content"><h3>Urenregistratie</h3><div class="project-chart-totals">'
            .self::metric('Geregistreerde aanwezigheid',$format($registered),'OnSite · nog te beoordelen')
            .self::metric('Goedgekeurd en gewaardeerd',$format($approved),'Geboekte arbeidskostenketen').'</div>';
        $max=max(1,$registered??0,$approved??0);
        foreach(['Geregistreerde aanwezigheid'=>$registered,'Goedgekeurd en gewaardeerd'=>$approved] as $label=>$value) {
            if ($value!==null) $html.='<div class="project-chart-hour-row"><span>'.self::e($label).' · '.self::e($format($value)).'</span><progress class="project-progress" max="'.$max.'" value="'.$value.'" aria-label="'.self::e($label).'"></progress></div>';
        }
        return $html.'<p class="project-muted">Dit zijn verschillende bronpopulaties, geen begrote versus gerealiseerde uren. Een betrouwbare tijdgefaseerde urenbegroting is nog niet aangesloten.</p><a href="'.self::e($base.'&tab=arbeid-inzet').'">Inzet openen</a></div>';
    }

    public static function progress(string $planHtml,string $base): string
    {
        return '<div class="project-chart-content"><h3>Planning en realisatie</h3>'.$planHtml
            .'<p class="project-muted">Geen geverifieerde uitvoeringspercentages beschikbaar. Woningverdeling en verstreken tijd tellen niet als uitvoeringsvoortgang.</p><a href="'.self::e($base.'&tab=planning').'">Planning openen</a></div>';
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
