<?php
declare(strict_types=1);
namespace Brebo\Office\Strategy;
use Brebo\Office\Finance\Center\InvestmentPreview;
use Brebo\Office\Finance\Center\InvestmentVariance;
use Brebo\Office\Finance\OfficeInvestmentScenario;
use Brebo\Office\Marketing\OfficeMarketingAnnualPlan;

final class OfficeStrategyView
{
    private static function h(mixed $v): string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function url(array $query=[]): string{return '/office-test/directie'.($query?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):'');}
    private static function money(int $v): string{return OfficeInvestmentScenario::euros($v);}
    private static function field(string $label,string $key,string $value,bool $multi=false,bool $required=false,int $rows=4): string
    {
        $h=self::h(...);return '<label class="office-strategy-field">'.$h($label).($multi?'<textarea name="'.$key.'" rows="'.$rows.'"'.($required?' required':'').'>'.$h($value).'</textarea>':'<input name="'.$key.'" value="'.$h($value).'"'.($required?' required':'').'>').'</label>';
    }
    public static function page(string $title,string $content): string
    {
        return '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.self::h($title).' · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-dashboard.css"><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body><main class="office-dashboard-page office-strategy"><header class="office-dash-heading"><div><h1>'.self::h($title).'</h1><p>Directie &amp; Strategie · afgeschermde bedrijfsregie</p></div></header>'.$content.'</main></body></html>';
    }
    public static function catalogue(OfficeStrategy $store,string $actor,int $year,array $items,array $marketing,string $filter): string
    {
        $h=self::h(...);$tabs=['all'=>'Directieoverzicht','business'=>'Ondernemingsplannen','plans'=>'Jaarplannen','investments'=>'Investeringsdossiers'];
        $out='<nav class="office-dash-tabs" aria-label="Directiewerkplek">';
        foreach($tabs as $k=>$label)$out.='<a href="'.$h(self::url(['year'=>$year,'view'=>$k])).'"'.($filter===$k?' aria-current="page"':'').'>'.$h($label).'</a>';
        $out.='</nav><div class="office-dash-panel"><form method="get" action="/office-test/directie"><label>Planjaar <input type="number" name="year" min="2000" max="2099" value="'.$year.'" required></label><input type="hidden" name="view" value="'.$h($filter).'"><button>Toon jaar</button></form>';
        if($store->allows($actor,'edit'))$out.='<p><a href="'.$h(self::url(['new'=>'1','year'=>$year])).'">Nieuw directiedossier</a></p>';
        $out.='<p><a href="/office-test/mijn-dashboard?view=wallboard&amp;mode=strategy&amp;year='.$year.'">Bekijk vrijgegeven tijdlijn op het KPI Wallboard</a></p><p>Begrotingen, beslissingen en bronnotities blijven privé. Dossiers worden niet automatisch bij elkaar opgeteld: een marketingbegroting kan al onderdeel zijn van een investering.</p></div>';
        $out.='<section class="office-dash-panel"><h2>Bedrijfsdossiers</h2><div class="office-strategy-scroll"><table><thead><tr><th>Plan of investering</th><th>Soort</th><th>Eigenaar</th><th>Status</th></tr></thead><tbody>';
        foreach($items as $r){
            $kind=$r['kind'];if($filter==='business'&&$kind!=='business'||$filter==='plans'&&in_array($kind,['business','investment'],true)||$filter==='investments'&&!in_array($kind,['investment','investment_year'],true))continue;
            $out.='<tr><th scope="row"><a href="'.$h(self::url(['id'=>$r['dossier_id']])).'">'.$h($r['payload']['title']).'</a></th><td>'.$h(OfficeStrategy::KINDS[$kind]).'</td><td>'.$h($r['payload']['owner']).'</td><td>'.$h(OfficeStrategy::STATES[$r['state']]).'</td></tr>';
        }
        $out.='</tbody></table></div></section>';
        if(in_array($filter,['all','plans'],true)){
            $out.='<section class="office-dash-panel"><h2>Bestaande marketingjaarplannen</h2><p>Bron blijft de Marketingredactie. Koppel het bestaande plan aan een directiedossier; geen kopie of tweede budget.</p>';
            foreach($marketing as $m)if((int)$m['draft']['plan_year']===$year){
                $out.='<p><a href="/office-test/marketing/content/bewerken?id='.$h($m['content_id']).'">'.$h($m['draft']['title']).'</a> · '.$h($m['state']).'</p>';
            }
            $out.='</section>';
        }
        return $out;
    }
    public static function editor(OfficeStrategy $store,string $actor,string $csrf,string $id,?array $r,array $p,array $marketing,array $parents,?array $baseline,array $history,string $error,?array $variance): string
    {
        $h=self::h(...);$kind=$p['kind']??'business';$year=(int)($p['year']??date('Y'));$state=$r['state']??'draft';$rev=$r['revision']??0;
        $canEdit=$store->can($actor,'edit',$kind)&&$state!=='review';$action=$h(self::url(['id'=>$id]));
        $hidden='<input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="revision" value="'.$rev.'">';
        $out='<p><a href="'.$h(self::url(['year'=>$year])).'">← Directieoverzicht</a></p>';
        if($error!=='')$out.='<p role="alert">'.$h($error).'</p>';
        $out.='<section class="office-dash-panel"><h2>'.$h($r['payload']['title']??'Nieuw dossier').'</h2><p>'.$h(OfficeStrategy::STATES[$state]).' · revisie '.$rev.'</p>';
        if($r&&$r['marketing_id']!==null)$out.='<p>Marketingbron: '.($store->sourceIsCurrent($r)?'exacte revisie actueel':'Gewijzigd – opnieuw koppelen en beoordelen').'</p>';
        if($canEdit&&$csrf!==''){
            $out.='<form method="post" action="'.$action.'" class="office-strategy-form">'.$hidden.'<input type="hidden" name="action" value="save">';
            if(!$r){
                $out.='<label class="office-strategy-field">Dossiertype<select name="kind">';
                foreach(OfficeStrategy::KINDS as $k=>$label)if($store->can($actor,'edit',$k))$out.='<option value="'.$k.'"'.($k===$kind?' selected':'').'>'.$h($label).'</option>';
                $out.='</select></label>'.self::field('Planjaar','year',(string)$year,false,true);
            }else $out.='<input type="hidden" name="kind" value="'.$h($kind).'"><input type="hidden" name="year" value="'.$year.'"><p>'.$h(OfficeStrategy::KINDS[$kind]).' · '.$year.'</p>';
            $out.=self::field('Titel','title',$p['title']??'',false,true).self::field('Verantwoordelijke','owner',$p['owner']??'',false,true).self::field('Doel en onderbouwing (privé)','goal',$p['goal']??'',true,true).self::field('Aannames en risico’s (privé)','assumptions',$p['assumptions']??'',true);
            $out.='<label class="office-strategy-field">Bestaand marketingjaarplan<select name="marketing_id"><option value="">Geen gekoppeld plan</option>';
            foreach($marketing as $m)if((int)$m['draft']['plan_year']===$year)$out.='<option value="'.$h($m['content_id']).'"'.(($p['marketing_id']??'')===$m['content_id']?' selected':'').'>'.$h($m['draft']['title']).' · revisie '.$m['revision'].'</option>';
            if(($p['marketing_id']??'')!==''&&!in_array($p['marketing_id'],array_column($marketing,'content_id'),true))$out.='<option selected value="'.$h($p['marketing_id']).'">Bron niet toegankelijk – controleer eerst rechten</option>';
            $out.='</select></label>';
            if(!$r||$kind==='investment'){
                $out.='<details'.($kind==='investment'?' open':'').'><summary>Investeringsprognose (alleen investeringsdossier)</summary><p>Gebruik de bestaande Finance-rekenkern. Bedragen zijn scenario-invoer, geen boekingen. Marketingbedragen die al in deze prognose zitten niet opnieuw optellen.</p><label class="office-strategy-field">Investeringsjaarplan<select name="parent_id"><option value="">Zelfstandig dossier</option>';
                foreach($parents as $a)if($a['kind']==='investment_year')$out.='<option value="'.$h($a['dossier_id']).'"'.(($p['parent_id']??'')===$a['dossier_id']?' selected':'').'>'.$h($a['payload']['title']).'</option>';
                $out.='</select></label>'.self::field('Startmaand (JJJJ-MM)','start_month',$p['start_month']??'').self::field('Maand; investering; opbrengst; kaskosten; optionele interne toerekening','cash_flows',$p['cash_flows']??'',true,false,8).'</details>';
            }
            $out.='<h3>Mijlpalen</h3><p>Eén regel per mijlpaal: medewerkerstekst | geplande start | deadline | werkelijk gestart | verwacht gereed | werkelijk gereed | private bewijsverwijzing | ja/nee vrijgeven. Gebruik datums JJJJ-MM-DD. Onbekende werkelijke/verwachte datums leeg laten. De geplande datums vereisen een bewuste beoordeling. Alleen gemarkeerde, goedgekeurde mijlpalen worden na afzonderlijke vrijgave zichtbaar.</p>'.self::field('Tijdlijnregels','milestone_text',$p['milestone_text']??'',true,false,8).'<button type="submit">Dossier opslaan</button></form>';
        }else{
            foreach(['owner'=>'Eigenaar','goal'=>'Doel','assumptions'=>'Aannames en risico’s','milestone_text'=>'Private planning en bewijs'] as $k=>$label)$out.='<h3>'.$h($label).'</h3><p>'.nl2br($h($p[$k]??'')).'</p>';
        }
        $out.='</section>';
        if($r){
            if($kind==='investment_year'){
                $out.='<section class="office-dash-panel"><h2>Gekoppelde investeringen</h2>';
                foreach($parents as $child)if($child['kind']==='investment'&&$child['payload']['parent_id']===$id){
                    $out.='<p><a href="'.$h(self::url(['id'=>$child['dossier_id']])).'">'.$h($child['payload']['title']).'</a> · '.$h(OfficeStrategy::STATES[$child['state']]).'</p>';
                }
                $out.='<p>Losse dossiers kunnen een overlappende grondslag hebben; geen onbewezen jaartotaal.</p></section>';
            }
            if($kind==='investment'&&($p['parent_id']??'')!=='')foreach($parents as $parent)if($parent['dossier_id']===$p['parent_id'])$out.='<p>Investeringsjaarplan: <a href="'.$h(self::url(['id'=>$parent['dossier_id']])).'">'.$h($parent['payload']['title']).'</a></p>';
            foreach($marketing as $m)if($m['content_id']===$r['marketing_id']){
                $out.='<section class="office-dash-panel"><h2>Marketingjaarplan – bronrevisie</h2>';
                if($m['revision']===(int)$r['marketing_revision']&&hash_equals($m['content_hash'],$r['marketing_hash'])){
                    $s=OfficeMarketingAnnualPlan::summary($m['draft']);
                    $out.='<p>Jaarbegroting '.$h(self::money($s['total'])).' · media '.$h(self::money($s['media'])).'. Alleen ter inzage; niet additioneel bij de investeringsprognose.</p><div class="office-strategy-scroll"><table><thead><tr><th>Campagne</th><th>Start</th><th>Einde</th></tr></thead><tbody>';
                    foreach($s['campaigns'] as $row)$out.='<tr><td>'.$h($row['label']).'</td><td>'.$h($row['start']).'</td><td>'.$h($row['end']).'</td></tr>';
                    $out.='</tbody></table></div>';
                }else $out.='<p>Bronrevisie gewijzigd. Geen bedragen uit een andere revisie getoond.</p>';
                $out.='<p><a href="/office-test/marketing/content/bewerken?id='.$h($m['content_id']).'">Open bron in Marketing</a></p></section>';
            }
            if($kind==='investment'){
                $calc=InvestmentPreview::calculate($r['payload']['start_month'],$r['payload']['cash_flows']);
                $total=$calc['total_economic_outlay']??($calc['investment']+$calc['cost']);
                $out.='<section class="office-dash-panel"><h2>Investeringsbegroting en liquiditeit</h2><p>Actuele scenariogrondslag: '.$h(self::money($total)).' · kasuitgaven '.$h(self::money($calc['investment']+$calc['cost'])).' · interne toerekening '.$h(self::money($calc['internal_allocation']??0)).' · maximale netto financieringsbehoefte '.$h(self::money($calc['peak_funding'])).'</p>';
                if($baseline){
                    $b=InvestmentPreview::calculate($baseline['payload']['start_month'],$baseline['payload']['cash_flows']);$original=$b['total_economic_outlay']??($b['investment']+$b['cost']);
                    $out.='<p>Oorspronkelijk goedgekeurd (revisie '.$baseline['revision'].'): '.$h(self::money($original)).' · afwijking actuele scenariogrondslag '.$h(self::money($total-$original)).'.</p>';
                }else $out.='<p>Oorspronkelijke goedgekeurde begroting nog niet vastgesteld.</p>';
                $out.='<div class="office-strategy-scroll"><table><thead><tr><th>Maand</th><th>Investering</th><th>Ontvangst</th><th>Kaskosten</th><th>Intern</th><th>Cumulatieve kas</th></tr></thead><tbody>';
                foreach($calc['timeline'] as $m){$out.='<tr><th>'.$h($m['month']).'</th>';foreach(['investment','benefit','cost','internal_allocation','cumulative'] as $key)$out.='<td>'.$h(self::money($m[$key]??0)).'</td>';$out.='</tr>';}
                $out.='</tbody></table></div>';
                if($csrf!=='')$out.='<form method="post" action="'.$action.'">'.$hidden.'<input type="hidden" name="action" value="variance">'.self::field('Aangeleverde afgesloten maanden (zelfde formaat)','actual','',true).self::field('Herleidbare bron','source','').'<button>Bereken verschillenrapport</button></form>';
                if($variance)$out.=InvestmentVariance::render($variance);
                $out.='<p>Werkelijke boekingen, verplichtingen en eindprognose zijn nog niet automatisch gekoppeld. De vergelijking is niet opgeslagen.</p></section>';
            }
            $buttons=[];
            if($state==='draft'&&$store->can($actor,'edit',$kind))$buttons['submit']='Ter beoordeling';
            if($state==='review'&&$r['author_id']!==$actor&&$store->can($actor,'review',$kind))$buttons+=['approve'=>'Goedkeuren','return'=>'Terugsturen','reject'=>'Afwijzen','defer'=>'Uitstellen'];
            if($state==='approved'&&$store->can($actor,'publish',$kind))$buttons[$r['released']?'withdraw':'release']=$r['released']?'Wallboardvrijgave intrekken':'Mijlpalen vrijgeven op wallboard';
            if($buttons&&$csrf!==''&&$error===''){
                $out.='<section class="office-dash-panel"><h2>Besluit en vrijgave</h2><p>Een besluit betreft de opgeslagen revisie. Vrijgave toont uitsluitend de gemarkeerde medewerkersteksten en datums. Geen financiële goedkeuring, betaling of externe publicatie door een wallboardvrijgave.</p><form method="post" action="'.$action.'">'.$hidden.self::field('Motivering (privé)','reason','',true);
                $out.='<label><input type="checkbox" name="confirmed" value="yes" required> Ik heb de exacte revisie en zichtbaarheid gecontroleerd.</label><div class="office-strategy-actions">';
                foreach($buttons as $k=>$label)$out.='<button name="action" value="'.$k.'">'.$h($label).'</button>';
                $out.='</div></form></section>';
            }
            $out.='<section class="office-dash-panel"><h2>Revisiehistorie en besluiten</h2><div class="office-strategy-scroll"><table><thead><tr><th>Revisie</th><th>Actie</th><th>Status</th><th>Datum</th><th>Motivering</th></tr></thead><tbody>';
            foreach($history as $event)$out.='<tr><td>'.$h($event['revision']).'</td><td>'.$h($event['action']).'</td><td>'.$h(OfficeStrategy::STATES[$event['state']]).'</td><td>'.$h($event['created_at']).'</td><td>'.$h($event['decision_note']).'</td></tr>';
            $out.='</tbody></table></div></section>';
        }
        return $out;
    }
    public static function wallboard(array $data,string $script): string
    {
        $h=self::h(...);$year=$data['year'];$today=$data['today'];
        $out='<section class="office-dash-panel office-strategy-board" data-strategy-board><header><h2>Onze doelstellingen</h2><p>Vrijgegeven planning · geen financiële of individuele prestatiecijfers.</p></header><nav class="office-dash-tabs" aria-label="Planjaar">';
        foreach([$year-1,$year,$year+1] as $y)if($y>=2000&&$y<=2099)$out.='<a href="?view=wallboard&amp;mode=strategy&amp;year='.$y.'"'.($y===$year?' aria-current="page"':'').'>'.$y.'</a>';
        $out.='<a href="?view=wallboard">Operationeel wallboard</a></nav><button type="button" data-strategy-fullscreen>Volledig scherm</button><div class="office-strategy-scroll"><table class="office-strategy-timeline"><thead><tr><th>Mijlpaal</th>';
        $names=['Jan','Feb','Mrt','Apr','Mei','Jun','Jul','Aug','Sep','Okt','Nov','Dec'];
        foreach($names as $i=>$name)$out.='<th'.(substr($today,0,7)===sprintf('%04d-%02d',$year,$i+1)?' data-current-month="yes"':'').'>'.$name.'</th>';
        $out.='<th>Gepland</th><th>Gestart</th><th>Verwacht</th><th>Gereed</th><th>Status</th></tr></thead><tbody data-strategy-rows>';
        foreach($data['rows'] as $m){
            $out.='<tr><th scope="row">'.$h($m['label']).'</th>';
            foreach($m['months'] as $phase)$out.='<td data-phase="'.$h($phase).'">'.($phase==='planned'?'●':'').'</td>';
            $out.='<td>'.$h($m['start'].' – '.$m['end']).'</td>';
            foreach(['actual_start','expected','done'] as $k)$out.='<td>'.$h($m[$k]!==''?$m[$k]:'—').'</td>';
            $out.='<td data-goal-status="'.$h($m['status']).'">'.$h(ucfirst($m['status'])).'</td></tr>';
        }
        $out.='</tbody></table></div><p role="status" data-strategy-status>'.$h(!$data['available']?'Strategische planning niet beschikbaar.':(!$data['rows']?'Nog geen vrijgegeven doelstellingen.':'Peildatum '.$today.(!empty($data['limited'])?' · Weergavelimiet bereikt.':'') )).'</p></section>';
        return str_replace(['Directie &amp; Strategie · afgeschermde bedrijfsregie','</body>'],['Bedrijfsdoelen · medewerkersweergave','<script>'.$script.'</script></body>'],self::page('KPI Wallboard · Strategie',$out));
    }
}
