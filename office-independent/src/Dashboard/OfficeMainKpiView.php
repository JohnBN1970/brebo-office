<?php
declare(strict_types=1);

namespace Brebo\Office\Dashboard;

require_once __DIR__.'/OfficeLabourWeeks.php';
require_once __DIR__.'/OfficePortfolioFinance.php';
require_once dirname(__DIR__).'/Intake/OfficeMount.php';

/** One shared presentation for the home page, personal cockpit and project detail. */
final class OfficeMainKpiView
{
    private static function e(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function hours(?int $seconds): string {return $seconds===null?'—':number_format($seconds/3600,1,',','.').' u';}
    private static function money(?int $cents): string {return $cents===null?'—':'€ '.number_format($cents/100,2,',','.');}
    private static function card(string $label,string $value,string $note='',string $tone='neutral'):string
    {
        return '<article class="office-main-kpi" data-tone="'.self::e($tone).'"><span>'.self::e($label).'</span><strong>'.self::e($value).'</strong>'.($note!==''?'<small>'.self::e($note).'</small>':'').'</article>';
    }
    private static function weekUrl(array $w,?int $project=null):string
    {
        $base=\Brebo\Office\Intake\OfficeMount::basePath();
        return $project===null?$base.'/projecten?'.http_build_query(['view'=>'inzet','tab'=>'controle','week'=>$w['monday']->format('o-\\WW')]):
            $base.'/projecten/detail?'.http_build_query(['id'=>$project,'tab'=>'arbeid-inzet','year'=>$w['year'],'week'=>$w['week']]);
    }

    private static function ftdUrl(array $w):string
    {
        return \Brebo\Office\Intake\OfficeMount::basePath().'/projecten?'.http_build_query(
            ['view'=>'inzet','tab'=>'planning','year'=>$w['year'],'week'=>$w['week']]);
    }

    /** A link for each week opens the complete week, not a personnel search. */
    public static function labour(array $weeks,?int $project=null,bool $chart=true):string
    {
        $html='<section class="office-main-panel" id="arbeid-kpi" aria-label="Arbeid"><div class="office-main-head"><h2>Arbeid</h2>';
        if($weeks===[])return $html.'</div><p>Geen toegankelijke weekgegevens.</p></section>';
        $last=$weeks[array_key_last($weeks)];
        $html.='<a class="office-main-link" href="'.self::e(self::weekUrl($last,$project)).'">'.($project===null?'Open volledige weekcontrole':'Open Arbeid van dit project').' ↗</a></div>';
        $note='Week '.sprintf('%02d',$last['week']).' / '.$last['year'].($last['ongoing']?' · lopende week':'');
        $html.='<p class="office-main-note">'.self::e($note).'</p><div class="office-main-kpi-grid">'
            .self::card('Geplande uren',self::hours($last['planned']),'Gehele week · dienstduur')
            .self::card('Werkelijke netto klokuren',self::hours($last['actual']),
                ($last['incomplete']??0)>0?'Deelstand · onvolledige dagen uitgesloten':'Afgesloten OnSite · standaardpauzes')
            .self::card('Goedgekeurde uren',self::hours($last['approved']),'Canonieke goedgekeurde uren');
        if($project===null)$html.=self::card('Geschreven uren FTD',self::hours($last['written']),'Alleen geverifieerde FTD-scope');
        $html.='</div>';
        $signals=[];
        foreach($weeks as $w){
            $labels=[];
            if(($w['anomalies']??0)>0)$labels[]=$w['anomalies'].' kloksignalen';
            if(($w['rejected']??0)>0)$labels[]=$w['rejected'].' afgekeurde registraties';
            if($labels)$signals[]=[$w,implode(' · ',$labels),false];
            $ftd=[];
            if(($w['ftd_mismatch']??0)>0)$ftd[]=$w['ftd_mismatch'].' FTD-verschillen buiten ingestelde marge';
            if($w['ftd_review'])$ftd[]='FTD-bronrevisie vereist beoordeling';
            if($ftd)$signals[]=[$w,implode(' · ',$ftd),true];
        }
        if($signals){
            $html.='<div class="office-main-alert" role="status"><strong>Uren vragen aandacht</strong><ul>';
            foreach(array_reverse($signals) as [$w,$label,$ftd])$html.='<li><a href="'.self::e($ftd?self::ftdUrl($w):self::weekUrl($w,$project)).'">Week '.sprintf('%02d',$w['week']).' / '.$w['year'].' — '.self::e($label).' ↗</a></li>';
            $html.='</ul></div>';
        }
        if(($last['pending']??0)>0)$html.='<p class="office-main-wait"><a href="'.self::e(self::weekUrl($last,$project)).'">'.$last['pending'].' afgesloten registraties wachten op beoordeling ↗</a></p>';
        if(($last['active']??0)>0)$html.='<p class="office-main-note">'.$last['active'].' lopende klokregistraties vandaag (nog geen afgesloten uren).</p>';
        if($last['anomalies']===null||$last['pending']===null||$last['actual']===null||$last['planned']===null||$last['approved']===null)
            $html.='<p class="office-main-note">Een of meer urenbronnen zijn niet beschikbaar; geen volledig controleoordeel mogelijk.</p>';
        if(!$chart||count($weeks)===1)return $html.'</section>';
        $series=['planned'=>'Gepland','actual'=>'Netto OnSite','approved'=>'Goedgekeurd'];
        // FTD is a distinct mapped cohort, not a fourth additive category.
        if($project===null)$series['written']='FTD geschreven (gekoppelde scope)';
        $max=1;
        foreach($weeks as $w)foreach($series as $key=>$unused)if(is_int($w[$key]??null))$max=max($max,$w[$key]);
        $left=66;$right=784;$top=20;$bottom=190;$height=$bottom-$top;$step=($right-$left)/count($weeks);
        $svg='<svg class="office-main-week-chart" viewBox="0 0 800 223" role="img" aria-label="Uren per ISO-week, afzonderlijke kolommen voor de beschikbare bronnen">';
        for($i=0;$i<=4;$i++){
            $y=$bottom-$height*$i/4;
            $svg.='<line class="office-main-gridline" x1="'.$left.'" x2="'.$right.'" y1="'.$y.'" y2="'.$y.'"/>'
                .'<text class="office-main-axis" x="'.($left-6).'" y="'.($y+4).'" text-anchor="end">'.self::e(number_format($max/3600*$i/4,0,',','.')).' u</text>';
        }
        $html.='<div class="office-main-chart-scroll">';
        foreach($weeks as $i=>$w){
            $x=$left+$step*($i+.5);$bar=min(22,$step/(count($series)+2));$j=0;
            foreach($series as $key=>$label){
                $value=$w[$key]??null;$xx=$x+(($j++)-(count($series)-1)/2)*($bar+3)-$bar/2;
                if($value===null){$svg.='<text class="office-main-axis" x="'.round($xx+$bar/2,2).'" y="'.($bottom-2).'" text-anchor="middle">—</text>';continue;}
                $h=$height*$value/$max;
                $svg.='<rect class="office-main-series-'.$key.($key==='actual'&&($w['incomplete']??0)>0?' office-main-partial':'').'" x="'.round($xx,2).'" y="'.round($bottom-$h,2).'" width="'.round($bar,2).'" height="'.round($h,2).'"><title>'.self::e($label.' · '.self::hours($value)).'</title></rect>';
            }
            $svg.='<a href="'.self::e(self::weekUrl($w,$project)).'" aria-label="Open week '.$w['week'].' / '.$w['year'].'"><text class="office-main-week-link" x="'.round($x,2).'" y="209" text-anchor="middle">W'.sprintf('%02d',$w['week']).' / '.substr((string)$w['year'],-2).'</text></a>';
        }
        $html.=$svg.'</svg></div><div class="office-main-legend">';
        foreach($series as $key=>$label)$html.='<span><i class="office-main-series-'.$key.'"></i>'.self::e($label).'</span>';
        $html.='</div><div class="office-main-table-scroll"><table class="office-main-table"><thead><tr><th>Week</th>';
        foreach($series as $label)$html.='<th>'.self::e($label).'</th>';
        $html.='<th>Status</th></tr></thead><tbody>';
        foreach(array_reverse($weeks) as $w){
            $html.='<tr><th scope="row"><a href="'.self::e(self::weekUrl($w,$project)).'">'.$w['monday']->format('d-m').' · W'.sprintf('%02d',$w['week']).' / '.$w['year'].'</a></th>';
            foreach($series as $key=>$unused)$html.='<td>'.self::e(self::hours($w[$key]??null)).($key==='actual'&&($w['incomplete']??0)>0?' *':'').'</td>';
            $state=($w['anomalies']??0)>0||($w['rejected']??0)>0||($w['ftd_mismatch']??0)>0||$w['ftd_review']?'Afwijking / controle':
                (($w['pending']??0)>0?'Te beoordelen':($w['ongoing']?'Lopend':($w['anomalies']===null||$w['pending']===null||$w['actual']===null?'Onbekend':'Geen kloksignaal')));
            $html.='<td>'.self::e($state).'</td></tr>';
        }
        return $html.'</tbody></table></div><p class="office-main-note">* Deelstand: onvolledige medewerkdagen niet opgeteld. — betekent onbekend. Bronnen zijn niet optelbaar; huidige week omvat nog geplande toekomstige diensten.</p></section>';
    }

    public static function allocation(array $a):string
    {
        $html='<div class="office-main-allocation"><h3>Werkbegroting · MAMOS</h3>';
        $total=$a['cents'];
        if($total===null||$total<=0)return $html.'<p>Geen positieve vastgestelde werkbegroting beschikbaar.</p></div>';
        $html.='<p class="office-main-note">'.(int)$a['covered'].' van '.(int)$a['projects'].' projecten met vastgestelde werkbegroting · excl. btw'.($a['covered']!==$a['projects']?' · deelportefeuille':'').'</p>';
        $html.='<div class="office-main-pie-layout"><svg class="office-main-pie" viewBox="0 0 220 220" role="img" aria-label="Verdeling van de vastgestelde werkbegroting in vijf MAMOS-kostensoorten">';
        $offset=0.;
        foreach(OfficePortfolioFinance::CATEGORIES as $key=>$label){
            $amount=$a['amounts'][$key];if($amount===0)continue;
            $ratio=$amount/$total;
            $title='<title>'.self::e($label.' · '.self::money($amount).' · '.number_format($ratio*100,1,',','.').'%').'</title>';
            if($amount===$total){$html.='<circle cx="110" cy="110" r="95" class="office-main-cost-'.$key.'">'.$title.'</circle>';continue;}
            $a1=2*M_PI*$offset-M_PI/2;$a2=2*M_PI*($offset+$ratio)-M_PI/2;
            $x1=110+95*cos($a1);$y1=110+95*sin($a1);$x2=110+95*cos($a2);$y2=110+95*sin($a2);
            $d='M 110 110 L '.round($x1,5).' '.round($y1,5).' A 95 95 0 '.($ratio>.5?1:0).' 1 '.round($x2,5).' '.round($y2,5).' Z';
            $html.='<path class="office-main-cost-'.$key.'" d="'.$d.'">'.$title.'</path>';$offset+=$ratio;
        }
        $html.='</svg><div class="office-main-pie-legend"><span>Totaal vastgestelde kosten</span><strong>'.self::e(self::money($total)).'</strong><table class="office-main-table"><thead><tr><th>Kostensoort</th><th>Bedrag</th><th>%</th></tr></thead><tbody>';
        foreach(OfficePortfolioFinance::CATEGORIES as $key=>$label){
            $amount=$a['amounts'][$key];
            $html.='<tr><th><i class="office-main-cost-'.$key.'"></i>'.self::e($label).'</th><td>'.self::e(self::money($amount)).'</td><td>'.number_format($amount/$total*100,1,',','.').'%</td></tr>';
        }
        return $html.'</tbody></table></div></div></div>';
    }

    public static function finance(?array $data,?int $project=null):string
    {
        if($data===null)return '';
        if(!empty($data['too_many']))return '<section class="office-main-panel"><h2>Financiën</h2><p>Portefeuille te omvangrijk voor volledige broncontrole.</p></section>';
        $portfolio=$project===null;
        $budget=$data['allocation']['covered']===$data['allocation']['projects']?$data['allocation']['cents']:null;
        $deviation=$data['purchase_budget']!==null&&$data['commitments']!==null?$data['commitments']-$data['purchase_budget']:null;
        $laborBudget=$budget===null?null:$data['allocation']['amounts']['labor'];
        $laborDelta=$laborBudget!==null&&$data['labour_cost']!==null?$data['labour_cost']-$laborBudget:null;
        $base=\Brebo\Office\Intake\OfficeMount::basePath();
        $href=$portfolio?$base.'/finance':$base.'/projecten/detail?id='.$project.'&tab=werkbegroting';
        $html='<section class="office-main-panel" id="financiele-kpis"><div class="office-main-head"><h2>Geld &amp; verplichtingen</h2><a class="office-main-link" href="'.self::e($href).'">Financieel detail ↗</a></div><div class="office-main-kpi-grid">'
            .self::card('Opdrachtwaarde',self::money($data['contract']),'Geaccepteerde EUR-opdrachten · excl. btw')
            .self::card('Gefactureerde omzet '.$data['year'],self::money($data['revenue']),'Projectgebonden · excl. btw')
            .self::card('Inkoopbegroting',self::money($data['purchase_budget']),'Vastgestelde kosten excl. arbeid')
            .self::card('Verstrekte inkoopverplichtingen',self::money($data['commitments']),'Inkoopopdrachten · niet hetzelfde als geboekte kosten')
            .'</div><div class="office-main-finance-detail">'.self::allocation($data['allocation']).'<div class="office-main-variance"><h3>Afwijkingen &amp; eindprognose</h3>'
            .'<dl class="office-main-facts"><dt>Materiaalbestelbonnen (aparte bron)</dt><dd>'.self::e(self::money($data['material_commitments'])).'</dd>'
            .'<dt>Geboekte inkoop</dt><dd>'.self::e(self::money($data['booked_purchase'])).'</dd>'
            .'<dt>Begrote arbeid</dt><dd>'.self::e(self::money($laborBudget)).'</dd>'
            .'<dt>Gewaardeerde arbeid</dt><dd>'.self::e(self::money($data['labour_cost'])).'</dd></dl>'
            .self::card('Arbeid boven / onder budget',self::money($laborDelta),'Verschil gewaardeerde arbeid t.o.v. totaalbudget · geen eindprognose',$laborDelta!==null&&$laborDelta>0?'red':'neutral')
            .self::card('Inkoopopdrachten t.o.v. budget',self::money($deviation),'Alleen inkoopopdrachten uit deze bron; afzonderlijk van materiaalbestelbonnen',$deviation!==null&&$deviation>0?'red':'neutral')
            .self::card('Open verplichtingen',self::money($data['open_commitments']),'Order–factuurreconciliatie benodigd')
            .self::card('Verwachte eindkosten',self::money($data['eac']),'Vereist volledige kosten en resterend werk')
            .'</div></div><p class="office-main-note">Alle bedragen excl. btw. — betekent geen betrouwbare waarde. Budgetruimte is geen winst of vrijgave; voortgang en resterend werk bepalen de eindprognose.</p></section>';
        return $html;
    }

    public static function projectLabourFinance(?array $data):string
    {
        if($data===null||!isset($data['allocation']))return '';
        $a=$data['allocation'];
        $budget=$a['covered']===$a['projects']?$a['amounts']['labor']:null;
        $actual=$data['labour_cost'];
        $budgetHours=$data['budget_hours']??null;
        return '<section class="office-main-panel"><h3>Arbeid · geld en begrotingsuren</h3><div class="office-main-kpi-grid">'
            .self::card('Begrote uren',$budgetHours===null?'—':$budgetHours.' u','Vastgestelde calculatie')
            .self::card('Begrote arbeidskosten',self::money($budget))
            .self::card('Gewaardeerde arbeid',self::money($actual),'Goedgekeurde en gewaardeerde uren')
            .self::card('Budgetverschil',self::money($budget!==null&&$actual!==null?$actual-$budget:null),'Verbruik versus volledig budget; geen eindprognose',
                $budget!==null&&$actual!==null&&$actual>$budget?'red':'neutral')
            .'</div></section>';
    }

    /** The route already authenticated; optional failures must not break navigation. */
    public static function dashboard(\PDO $db,string $actor,bool $financeVisible,?string $clockNonce=null):string
    {
        $out='';
        try{$out.=self::labour(OfficeLabourWeeks::read($db,$actor));}
        catch(\Throwable){$out.='<section class="office-main-panel"><h2>Arbeid</h2><p>Weekbronnen tijdelijk niet beschikbaar.</p><a href="'.self::e(\Brebo\Office\Intake\OfficeMount::basePath()).'/projecten?view=inzet&amp;tab=controle">Open urencontrole ↗</a></section>';}
        if($clockNonce!==null&&\Brebo\Office\Intake\OfficeMount::isTest()&&getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled'){
            try{
                require_once dirname(__DIR__).'/Inzet/OfficeInzetLiveClock.php';
                $out.='<div class="office-main-panel">'.\Brebo\Office\Inzet\OfficeInzetLiveClock::render($clockNonce).'</div>';
            }catch(\Throwable){}
        }
        try{if($financeVisible)$out.=self::finance(OfficePortfolioFinance::read($db,$actor));}
        catch(\Throwable){/* Do not expose finance presence or data when the gate failed. */}
        return $out;
    }
}
