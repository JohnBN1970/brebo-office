<?php
declare(strict_types=1);
namespace Brebo\Office\Finance\Center;

require_once dirname(__DIR__).'/OfficeInvestmentScenario.php';
use Brebo\Office\Finance\OfficeInvestmentScenario;
use InvalidArgumentException;
require_once __DIR__.'/InvestmentVariance.php';

final class InvestmentPreview
{
    public static function calculate(string $start,string $text): array
    {
        if(strlen($text)>24000)throw new InvalidArgumentException('De invoer is te lang.');
        $rows=[];$allocations=[];$columns=null;
        foreach(preg_split('/\R/',trim($text))?:[] as $line){
            $parts=array_map('trim',explode(';',$line));
            $columns??=count($parts);
            if(!in_array($columns,[4,5],true)||count($parts)!==$columns)throw new InvalidArgumentException('Gebruik consequent vier of vijf velden per maand: JJJJ-MM; investering; opbrengst; externe kosten; optionele interne toerekening.');
            $rows[]=['month'=>$parts[0],'investment'=>$parts[1],'benefit'=>$parts[2],'cost'=>$parts[3]];
            if($columns===5){
                // Validate allocation using the existing monetary parser via the
                // same timeline calculator. It must not be added to cash need.
                $allocations[]=['month'=>$parts[0],'investment'=>'0','benefit'=>'0','cost'=>$parts[4]];
            }
        }
        $r=OfficeInvestmentScenario::calculateTimeline(['start_month'=>$start,'months'=>count($rows),'cash_flows'=>$rows]);
        if($columns!==5)return $r;
        $allocated=OfficeInvestmentScenario::calculateTimeline(['start_month'=>$start,'months'=>count($rows),'cash_flows'=>$allocations]);
        $running=0;
        foreach($r['timeline'] as $i=>&$row){
            $internal=$allocated['timeline'][$i]['cost'];
            $running+=$internal;
            $row['internal_allocation']=$internal;
            $row['economic_net']=$row['net']-$internal;
            $row['economic_cumulative']=$row['cumulative']-$running;
        }
        unset($row);
        $r['internal_allocation']=$allocated['cost'];
        $r['total_planned_cash_outflow']=$r['investment']+$r['cost'];
        $r['total_economic_outlay']=$r['total_planned_cash_outflow']+$r['internal_allocation'];
        $r['economic_net_over_horizon']=$r['net_over_horizon']-$r['internal_allocation'];
        return $r;
    }

    public static function render(array $data,string $csrf): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $money=static fn(int $v):string=>OfficeInvestmentScenario::euros($v);
        $h='<section><h2>Investeringsplanning · conceptberekening</h2><p>Vul elke opeenvolgende maand expliciet in, ook maanden zonder kasstroom. Bedragen in EUR, op maandultimo. Dit is een prognose, geen boeking, betaalopdracht of goedkeuring.</p>'
            .'<p>Gebruik vier velden voor de bestaande kasprognose, of vijf velden om interne toerekening apart te houden. Interne toerekening is alleen voor kosten die elders al in de liquiditeitsplanning zitten of geen extra kasuitgave veroorzaken. Nieuwe loonkosten horen bij externe/extra kasuitgaven. Neem directe projectkosten óf in de kosten óf in de netto-opbrengst op, niet beide.</p>'
            .'<form method="post" action="?tab=investments"><input type="hidden" name="action" value="investment_preview"><input type="hidden" name="csrf" value="'.$e($csrf).'">'
            .'<label>Startmaand<input type="month" name="start_month" required value="'.$e($data['investment_start']??'').'"></label>'
            .'<label>Maand; investering; opbrengst; externe/extra kaskosten; optionele interne toerekening<textarea name="cash_flows" rows="8" maxlength="24000" required placeholder="2027-01; 10000; 0; 500; 200">'.$e($data['investment_rows']??'').'</textarea></label>'
            .'<h3>Verschillenrapport (optioneel)</h3><p>Voer alleen afgeronde maanden in met dezelfde grondslag en kolommen als hierboven. Laat onbekende maanden weg. Vul een echte nul expliciet in. De cijfers worden niet opgeslagen of als boekhoudkundig geverifieerd behandeld.</p>'
            .'<label>Realisatie per maand<textarea name="investment_actual_rows" rows="6" maxlength="24000">'.$e($data['investment_actual_rows']??'').'</textarea></label>'
            .'<label>Bronverwijzing realisatie<input name="investment_actual_source" maxlength="500" value="'.$e($data['investment_actual_source']??'').'"></label>'
            .'<button>Bereken prognose en verschillen</button></form></section>';
        $r=$data['investment_preview']??null;
        if(!is_array($r))return $h;
        $split=array_key_exists('internal_allocation',$r);
        $cards=['Eenmalige / gespreide investering'=>$money($r['investment']),
            'Maximale netto financieringsbehoefte'=>$money($r['peak_funding']),
            'Verwacht break-even kasstroom'=>$r['payback_date']??'Niet binnen horizon / n.v.t.',
            'Cumulatief kassaldo'=>$money($r['net_over_horizon'])];
        if($split)$cards+=['Geplande kasuitgaven inclusief investering'=>$money($r['total_planned_cash_outflow']),
            'Interne kostentoerekening'=>$money($r['internal_allocation']),
            'Totale bedrijfseconomische grondslag'=>$money($r['total_economic_outlay']),
            'Resultaat na interne toerekening'=>$money($r['economic_net_over_horizon'])];
        $h.='<div class="metrics">';
        foreach($cards as $label=>$value){
            $h.='<section><h2>'.$e($label).'</h2><strong>'.$e($value).'</strong></section>';
        }
        $h.='</div><section><h2>Kasstroomtijdlijn</h2><p>Saldo op maandultimo; tussentijdse tekorten binnen een maand worden niet berekend. Niet opgenomen in de bedrijfsliquiditeitsprognose.</p>';
        if($split)$h.='<p>Bedrijfseconomische grondslag = geplande kasuitgaven plus interne kostentoerekening. Dit is een projectscenario, geen fiscale winstberekening of afschrijvingsstaat. Btw, waarborg, financiering en werkkapitaal alleen voor zover expliciet ingevoerd.</p>';
        $h.='<table><thead><tr><th>Maand</th><th>Investering</th><th>Opbrengst</th><th>Kaskosten</th><th>Netto kas</th><th>Cumulatieve kas</th>'
            .($split?'<th>Interne toerekening</th><th>Netto incl. intern</th><th>Cumulatief incl. intern</th>':'').'</tr></thead><tbody>';
        foreach($r['timeline'] as $row){
            $h.='<tr><th scope="row">'.$e($row['month']).($row['month_end']===$r['payback_date']?' · break-even':'').'</th>';
            $keys=['investment','benefit','cost','net','cumulative'];
            if($split)array_push($keys,'internal_allocation','economic_net','economic_cumulative');
            foreach($keys as $k)$h.='<td'.($row[$k]<0?' class="investment-negative"':'').'>'.$e($money($row[$k])).'</td>';
            $h.='</tr>';
        }
        $h.='</tbody></table></section>';
        if(is_array($data['investment_variance']??null))$h.=InvestmentVariance::render($data['investment_variance']);
        return $h;
    }
}
