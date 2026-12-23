<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/** Compact, read-only dashboard. Unknown source values remain unknown. */
final class OfficeProjectDashboardView
{
    /** Estimates stay in this browser. Never infer matched orders from invoice totals. */

    public static function costScenario(
        ?int $budget,
        ?int $posted,
        ?int $orders,
        ?int $contract,
        ?array $reconciliation = null
    ): string {
        $html = self::costScenarioOriginal(
            $budget,
            $posted,
            $orders,
            $contract,
            $reconciliation
        );

        if ($reconciliation !== null &&
            isset($reconciliation['receipt_evidence'])) {
            require_once __DIR__.
                '/../WorkingBudget/PurchaseInvoiceReceiptDashboardView.php';

            $html .=
                \Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptDashboardView::render(
                    $reconciliation
                );
        }

        return $html;
    }

private static function costScenarioOriginal(
        ?int $budget,
        ?int $posted,
        ?int $orders,
        ?int $contract,
        ?array $reconciliation = null
    ): string
    {
        $html='<section class="project-panel"><h3>Budgetruimte en resterend werk</h3>'
            .'<p>Bedragen in euro’s, exclusief btw. De geboekte kosten bevatten de zichtbare inkoop, overige boekingen en gewaardeerde arbeid.</p>'
            .'<div class="project-metrics">'
            .self::metric('Werkbegroting',self::money($budget),'Vastgestelde kostprijs')
            .self::metric('Geboekt inclusief arbeid',self::money($posted),'Tot de peildatum')
            .self::metric('Verstrekte inkooporders',self::money($orders),'Kan al gedeeltelijk zijn gefactureerd');

        $projection = null;

        if ($reconciliation !== null) {
            require_once __DIR__.
                '/../WorkingBudget/PurchaseInvoiceReceiptDashboardView.php';

            require_once __DIR__.
                '/../WorkingBudget/PurchaseInvoiceDashboardProjection.php';

            $projection =
                \Brebo\Office\WorkingBudget\PurchaseInvoiceDashboardProjection::project(
                    $budget,
                    $contract,
                    $posted,
                    $reconciliation
                );

            $html.=self::metric(
                'Geboekte inkoopfacturen',
                self::money($projection['posted_purchase_cents']),
                'Onderdeel van de geboekte kosten'
            );

            $html.=self::metric(
                'Aan orders gekoppelde facturen',
                self::money($projection['matched_purchase_cents']),
                'Niet opnieuw als kosten toevoegen'
            );

            $html.=self::metric(
                'Nog niet gekoppelde facturen',
                self::money($projection['unmatched_purchase_cents']),
                'Afzonderlijke factuurcontrole'
            );

            $html.=self::metric(
                $projection['automatic']
                    ? 'Resterende inkooporders'
                    : 'Voorlopig resterende inkooporders',
                self::money(
                    $projection['automatic']
                        ? $projection['open_commitment_cents']
                        : $projection['provisional_open_cents']
                ),
                $projection['automatic']
                    ? 'Automatisch gereconcilieerd'
                    : 'Nog niet definitief geverifieerd'
            );

            $html.=self::metric(
                'Openstaande controles',
                (string)$projection['review_count'],
                'Factuur- en bronverificatie'
            );
        }

        $room=$budget!==null && $posted!==null?$budget-$posted:null;
        $html.=self::metric($room!==null && $room<0?'Boven begroting':'Budget na boekingen',
            self::money($room===null?null:abs($room)),'Vóór resterend werk en open verplichtingen').'</div>';
        if($posted===null || $budget===null){
            return $html.'<p>Voor het rekenscenario zijn een vastgestelde werkbegroting en een controleerbaar totaal van boekingen en arbeid nodig.</p></section>';
        }

        if ($projection !== null) {
            if ($projection['automatic']) {
                $html.='<p>Het resterende orderbedrag is automatisch vastgesteld. Vul uitsluitend resterend werk buiten de orders in.</p>';
            } else {
                $html.='<p><strong>Voorlopige reconciliatie.</strong> De automatische orderbedragen zijn nog niet definitief. Controleer het resterende orderbedrag voordat dit in het rekenscenario wordt gebruikt.</p>';
            }
        }

        $html.='<details data-cost-scenario data-posted="'.$posted.'" data-budget="'.$budget.'" data-contract="'.$contract.'">'
            .'<summary>Verwachte eindkosten berekenen</summary>'
            .($projection !== null && $projection['automatic']
                ? '<p>Het orderbedrag is automatisch ingevuld. Neem resterend werk buiten orders één keer op. Vul 0 in als er niets resteert.</p>'
                : '<p>Vul alleen kosten in die nog niet zijn geboekt. Controleer per order welk deel al op een factuur staat. Neem elk bedrag één keer op. Vul 0 in als er niets resteert.</p>')
            .'<p>Dit scenario blijft in dit scherm en verandert de werkbegroting en de boekhouding niet.</p>'
            .'<fieldset><legend>Nog te boeken, excl. btw</legend>';
        foreach(['Open orderbedrag na factuurcontrole','Resterende arbeid buiten orders','Materiaal buiten orders','Overige kosten buiten orders'] as $label){
            if ($label === 'Open orderbedrag na factuurcontrole'
                && $projection !== null
                && $projection['automatic']) {

                $cents = $projection['open_commitment_cents'];
                $value = intdiv($cents, 100).','.
                    str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);

                $html.='<label>Automatisch resterend orderbedrag (€) '
                    .'<input data-estimate data-automatic-order type="text" '
                    .'readonly value="'.self::e($value).'"></label>';

                continue;
            }

            $html.='<label>'.$label.' (€) <input data-estimate type="text" inputmode="decimal" maxlength="16" autocomplete="off" placeholder="0,00"></label>';
        }
        return $html.'</fieldset><p><button type="button" data-reset-estimate>Invoer wissen</button></p>'
            .'<output aria-live="polite">Vul alle vier bedragen in om het scenario te berekenen.</output></details></section>';
    }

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

    /** Both filled segments use gross cents. Payment status is not a cost-budget comparison. */
    public static function finance(?array $position, ?int $budget, string $base, ?array $costs=null, ?array $labor=null, ?int $total=null,bool $includeCosts=true): string
    {
        $html='<div class="project-chart-content"><div class="project-chart-title"><div><h3>Betaalpositie inkoopfacturen</h3>'
            .'<p class="project-muted">Cumulatief per maand · inclusief btw · alleen actieve, toegankelijke geboekte facturen die geheel bij dit project horen.</p></div>'
            .'<a href="'.self::e($base.'&tab=inkoop').'">Inkoop openen</a></div>';
        $costSummary=$includeCosts?self::costSummary($budget,$costs,$labor,$total):'';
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
            .'<desc id="project-cost-chart-description">Gestapelde maandkolommen voor betaald en openstaand. Exacte bedragen staan ook in de tabel onder de grafiek.</desc>';
        for($tick=0;$tick<=4;$tick++){
            $y=$bottom-$height*$tick/4;
            $value=(int)round($scale*$tick/4);
            $svg.='<line class="project-chart-gridline" x1="'.$left.'" y1="'.$y.'" x2="'.$right.'" y2="'.$y.'"/>'
                .'<text class="project-chart-axis" x="'.($left-8).'" y="'.($y+4).'" text-anchor="end">'.self::e(self::money($value)).'</text>';
        }
        $table='';
        foreach($months as $i=>$m){
            $x=$left+$step*($i+.5);
            $paidH=$height*($m['paid_cents']/$scale);
            $openH=$height*($m['open_cents']/$scale);
            $y=$bottom-$paidH-$openH;
            $date=substr($m['month'],5,2).'/'.substr($m['month'],0,4);
            $label=$date.' · betaald '.self::money($m['paid_cents']).' · openstaand '.self::money($m['open_cents']).' · totaal '.self::money($m['booked_cents']);
            $svg.='<g><title>'.self::e($label).'</title><rect class="project-chart-paid" x="'.round($x-$bar/2,2).'" y="'.round($bottom-$paidH,2).'" width="'.round($bar,2).'" height="'.round($paidH,2).'"/>'
                .'<rect class="project-chart-open" x="'.round($x-$bar/2,2).'" y="'.round($y,2).'" width="'.round($bar,2).'" height="'.round($openH,2).'"/></g>';
            if ($n<=6||$i%2===0||$i===$n-1) $svg.='<text class="project-chart-axis" x="'.round($x,2).'" y="226" text-anchor="middle">'.self::e(substr($date,0,3).substr($date,-2)).'</text>';
            $table.='<tr><th scope="row">'.self::e($date).'</th><td>'.self::money($m['paid_cents']).'</td><td>'.self::money($m['open_cents']).'</td><td>'.self::money($m['booked_cents']).'</td></tr>';
        }
        $html.='<div class="project-chart-viewport">'.$svg.'</svg></div>'
            .'<div class="project-chart-legend"><span><i class="project-chart-paid"></i>Betaald</span><span><i class="project-chart-open"></i>Openstaand</span></div>'
            .'<p class="project-muted">Peildatum '.self::e($position['as_of']).'. Gereconstrueerd uit nog actieve boekingen en geregistreerde betalingen; tegenboekingen zijn uitgesloten. Dit is geen volledige projectkostprijs of historische balans.</p>'
            .'<p class="project-muted">Geen begrotingslijn op de bruto betaalgrafiek; de werkbegroting wordt exclusief btw vergeleken.</p>'
            .'<details class="project-chart-details"><summary>Bedragen per maand bekijken</summary><div class="project-table-scroll"><table><thead><tr><th scope="col">Maand</th><th scope="col">Betaald</th><th scope="col">Openstaand</th><th scope="col">Totaal</th></tr></thead><tbody>'.$table.'</tbody></table></div></details>';
        return $html.$costSummary.'</div>';
    }

    /** Budget and booked net costs are a separate comparison, not a VAT-inclusive payment balance. */
    public static function costSummary(?int $budget,?array $costs,?array $labor,?int $total): string
    {
        $html='<div class="project-chart-budget"><h3>Kostenbewaking excl. btw</h3>'
            .'<strong>Werkbegroting excl. btw: '.self::money($budget).'</strong>'
            .'<span>Geboekte inkoop (toegankelijk projectaandeel): '.self::money($costs['purchase_cents']??null).'</span>'
            .'<span>Overige rechtstreeks geboekte kosten: '.self::money($costs['manual_cents']??null).'</span>'
            .'<span>Gewaardeerde goedgekeurde arbeidsuren: '.self::money($labor['cents']??null).'</span>';
        if(($costs['manual_labor_entries']??0)>0) $html.='<span>Handmatig geboekte arbeid: '.self::money($costs['manual_labor_cents']).'</span>';
        if(($costs['legacy_hours_entries']??0)>0) $html.='<span>Historische Finance-urenboekingen: '.self::money($costs['legacy_hours_cents']).'</span>';
        $html.='<strong>Zichtbaar geboekt samen: '.self::money($total).'</strong>';
        if($total!==null){
            $html.=self::limitColumns('cost','Geboekte kosten versus werkbegroting',[['label'=>'Geboekt','value'=>$total]],$budget,static fn($v)=>self::money((int)round($v)),'Werkbegroting');
        }else $html.='<p class="project-chart-empty">Geen bevestigd kostentotaal beschikbaar voor vergelijking.</p>';
        if(($costs['manual_labor_entries']??0)>0||($costs['legacy_hours_entries']??0)>0)
            $html.='<p class="project-chart-note">Arbeidsboekingen uit verschillende bronnen moeten eerst worden gereconcilieerd; geen mogelijk dubbel geteld totaal.</p>';
        return $html.'<small>Actieve, toegankelijke boekingen en gevalideerde arbeidswaarderingen. Geen volledige kostenreconciliatie, geen kostenprognose en geen tijdgefaseerde begroting. Verplichtingen en conceptfacturen tellen hier niet mee.</small></div>';
    }

    /** Values and limit use the same source units. Red is only the part above a known limit. */
    private static function limitColumns(string $id,string $title,array $values,int|float|null $limit,callable $format,string $limitLabel): string
    {
        if($values===[])return '';
        $known=$limit!==null;
        $maximum=max(0,$limit??0,...array_column($values,'value'));
        $scale=max(1,$maximum*1.12);
        $left=112;$right=580;$top=22;$bottom=192;$height=$bottom-$top;
        $step=($right-$left)/count($values);$bar=min(64,$step*.58);
        $n=static fn(float $v):string=>number_format($v,4,'.','');
        $y=static fn($v):float=>$bottom-$height*$v/$scale;
        $svg='<svg class="project-limit-chart" viewBox="0 0 600 226" role="img" aria-labelledby="project-limit-'.$id.'-title project-limit-'.$id.'-desc">'
            .'<title id="project-limit-'.$id.'-title">'.self::e($title).'</title><desc id="project-limit-'.$id.'-desc">'.($known?'Groen tot het vastgestelde maximum, rood uitsluitend daarboven.':'Geen vastgesteld maximum; neutrale kolommen.').'</desc>';
        for($i=0;$i<=4;$i++){
            $value=$scale*$i/4;$tick=$y($value);
            $svg.='<line class="project-chart-gridline" x1="'.$left.'" x2="'.$right.'" y1="'.$n($tick).'" y2="'.$n($tick).'"/><text class="project-chart-axis" x="'.($left-8).'" y="'.$n($tick+4).'" text-anchor="end">'.self::e($format($value)).'</text>';
        }
        foreach($values as $i=>$row){
            $value=$row['value'];$within=$known?min($value,$limit):$value;$excess=$known?max(0,$value-$limit):0;
            $x=$left+$step*($i+.5);$label=$row['label'];
            $svg.='<g><title>'.self::e($label.' · '.$format($value).($known?' · overschrijding '.$format($excess):'')).'</title>'
                .'<rect class="'.($known?'project-chart-within':'project-chart-neutral').'" x="'.$n($x-$bar/2).'" y="'.$n($y($within)).'" width="'.$n($bar).'" height="'.$n($bottom-$y($within)).'"/>';
            if($excess>0)$svg.='<rect class="project-chart-excess" x="'.$n($x-$bar/2).'" y="'.$n($y($value)).'" width="'.$n($bar).'" height="'.$n($y($within)-$y($value)).'"/>';
            $svg.='</g>';
            if(count($values)<=6||$i%2===0||$i===count($values)-1)$svg.='<text class="project-chart-axis" x="'.$n($x).'" y="213" text-anchor="middle">'.self::e($label).'</text>';
        }
        if($known)$svg.='<line class="project-chart-limit" x1="'.$left.'" x2="'.$right.'" y1="'.$n($y($limit)).'" y2="'.$n($y($limit)).'"/>';
        return '<div class="project-chart-viewport">'.$svg.'</svg></div><div class="project-chart-legend">'.($known?'<span><i class="project-chart-within"></i>Binnen budget</span><span><i class="project-chart-excess"></i>Overschrijding</span><span><i class="project-chart-limit-key"></i>'.self::e($limitLabel.' · '.$format($limit)).'</span>':'<span><i class="project-chart-neutral"></i>Werkelijk · geen vastgestelde norm</span>').'</div>';
    }

    /** All comparisons visible together; preserve gross/net boundaries and source permissions. */
    public static function chartGrid(string $cost,string $hours,string $payments,string $progress): string
    {
        return '<section class="project-panel project-chart-panel" id="project-chart" aria-label="Projectbeheersing"><h2>Projectbeheersing</h2><div class="project-chart-grid">'
            .'<article class="project-chart-card">'.$cost.'</article><article class="project-chart-card">'.$hours.'</article>'
            .'<article class="project-chart-card">'.$payments.'</article><article class="project-chart-card">'.$progress.'</article></div></section>';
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

    public static function hours(?int $registered,?int $approved,string $base,?string $budget=null,?array $history=null,?int $valued=null,?array $actual=null): string
    {
        $format=static fn(?int $seconds):string=>$seconds===null?'—':number_format($seconds/3600,2,',','.').' uur';
        $budgetLabel=$budget===null?'—':number_format((float)$budget,2,',','.').' uur';
        $html='<div class="project-chart-content"><h3>Urenbewaking</h3><div class="project-chart-totals">'
            .self::metric('Begrote uren',$budgetLabel,'Vergrendelde geaccepteerde calculatie')
            .self::metric('Goedgekeurde uren',$format($approved),'Canonieke urenregistratie')
            .self::metric('Gewaardeerde uren',$format($valued),'Financiële arbeidswaardering')
            .self::metric('Nacalculatie netto',$format($actual['net_seconds']??null),'Beoordeelde oorspronkelijke kloktijd minus standaardpauzes').'</div>';
        $values=[];
        foreach(($actual??$history)['months']??[] as $m)$values[]=['label'=>substr($m['period'],5,2).'/'.substr($m['period'],2,2),'value'=>$m['cumulative_seconds']];
        if($values===[]&&$actual!==null)$values[]=['label'=>'Netto','value'=>$actual['net_seconds']];
        elseif($values===[]&&$approved!==null)$values[]=['label'=>'Goedgekeurd','value'=>$approved];
        if($values!==[])$html.=self::limitColumns('hours',$actual!==null?'Nacalculatie netto klokuren versus totaalbudget':'Cumulatief goedgekeurde uren versus totaalbudget',$values,$budget===null?null:(float)$budget*3600,static fn($v)=>number_format($v/3600,2,',','.').' uur','Urenbudget');
        if($values===[])$html.='<p class="project-chart-empty">Geen gecontroleerd urentotaal beschikbaar voor vergelijking.</p>';
        if($actual!==null) {
            $html.='<p class="project-muted">Bruto kloktijd: '.self::e($format($actual['gross_seconds'])).' · standaardpauzes: '.self::e($format($actual['pause_seconds']))
                .' · netto beoordeelde kloktijd: '.self::e($format($actual['net_seconds'])).' · normgoedkeuring: '.self::e($format($actual['approved_seconds']))
                .' · afwijking: '.($actual['variance_seconds']>0?'+':'').self::e($format($actual['variance_seconds'])).'. Bron: oorspronkelijke IN/OUT-paren, '.$actual['entries'].' beoordeelde registraties, vaste beleidsversie '.self::e($actual['policy']).'.</p>';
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
        return $html.'<p class="project-muted">De begrote uren betreffen de volledige vastgestelde projectomvang, niet een tijdgefaseerde planning. Goedgekeurde normuren en financiële waardering blijven afzonderlijk van netto klokuren voor nacalculatie.</p><a href="'.self::e($base.'&tab=arbeid-inzet').'">Inzet openen</a></div>';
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
                $values=[];
                foreach(['Gepland'=>$counts['planned'],'Gereed'=>$counts['ready'],'In uitvoering'=>$counts['in_progress'],'Afgerond'=>$counts['done']] as $label=>$value)$values[]=['label'=>$label,'value'=>$value];
                $html.=self::limitColumns('planning','Aantal activiteiten per planningsstatus',$values,null,static fn($v)=>number_format($v,0,',','.'),'');
            }
            $html.='<p class="project-muted">'.(int)$planning['undated'].' actieve open activiteiten zonder einddatum · '.(int)$counts['cancelled'].' geannuleerd. Peildatum '.self::e($planning['as_of']).'.</p>';
        } else $html.='<p class="project-chart-empty">WBS-planningsstatus niet beschikbaar.</p>';
        return $html.$planHtml.'<p class="project-muted">Activiteitentellingen zijn geen gewogen fysieke uitvoeringspercentages. Woningverdeling en verstreken tijd tellen niet als uitvoeringsvoortgang.</p><a href="'.self::e($base.'&tab=planning').'">Planning openen</a></div>';
    }

    /** Secondary evidence stays available, but does not dominate the first screen. */
    public static function details(string $content,string $summary='Meer projectinformatie'): string
    {
        if (trim($content)==='') return '';
        return '<details class="project-dashboard-details"><summary>'.self::e($summary).'</summary>'
            .'<div class="project-dashboard-details__content">'.$content.'</div></details>';
    }

    public static function layout(string $metrics,string $details,string $plan,string $attention,string $buildings,string $team): string
    {
        return '<div class="project-dashboard project-dashboard-compact"><h2>Project in één oogopslag</h2>'.$metrics
            .'<div class="project-dashboard-grid">'
            .'<article class="project-panel"><h3>Planning &amp; uitvoering</h3>'.$plan.'</article>'
            .'<article class="project-panel"><h3>Aandachtspunten</h3>'.$attention.'</article>'
            .'<article class="project-panel"><h3>Gebouwen</h3>'.$buildings.'</article>'
            .'<article class="project-panel"><h3>Projectteam</h3>'.$team.'</article>'
            .'</div>'.$details.'</div>';
    }
}
