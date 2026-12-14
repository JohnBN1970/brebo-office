<?php
declare(strict_types=1);
namespace Brebo\Office\Finance\Center;

require_once dirname(__DIR__).'/OfficeInvestmentScenario.php';
use Brebo\Office\Finance\OfficeInvestmentScenario;
use InvalidArgumentException;

final class InvestmentPreview
{
    public static function calculate(string $start,string $text): array
    {
        if(strlen($text)>24000)throw new InvalidArgumentException('De invoer is te lang.');
        $rows=[];
        foreach(preg_split('/\R/',trim($text))?:[] as $line){
            $parts=array_map('trim',explode(';',$line));
            if(count($parts)!==4)throw new InvalidArgumentException('Gebruik per maand: JJJJ-MM; investering; opbrengst; kosten.');
            $rows[]=['month'=>$parts[0],'investment'=>$parts[1],'benefit'=>$parts[2],'cost'=>$parts[3]];
        }
        return OfficeInvestmentScenario::calculateTimeline(['start_month'=>$start,'months'=>count($rows),'cash_flows'=>$rows]);
    }

    public static function render(array $data,string $csrf): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $money=static fn(int $v):string=>OfficeInvestmentScenario::euros($v);
        $h='<section><h2>Investeringsplanning · conceptberekening</h2><p>Vul elke opeenvolgende maand expliciet in, ook maanden zonder kasstroom. Bedragen in EUR, op maandultimo. Dit is een prognose, geen boeking, betaalopdracht of goedkeuring.</p>'
            .'<form method="post" action="?tab=investments"><input type="hidden" name="action" value="investment_preview"><input type="hidden" name="csrf" value="'.$e($csrf).'">'
            .'<label>Startmaand<input type="month" name="start_month" required value="'.$e($data['investment_start']??'').'"></label>'
            .'<label>Maand; investering; opbrengst; kosten<textarea name="cash_flows" rows="8" maxlength="24000" required placeholder="2027-01; 10000; 0; 0">'.$e($data['investment_rows']??'').'</textarea></label><button>Bereken prognose</button></form></section>';
        $r=$data['investment_preview']??null;
        if(!is_array($r))return $h;
        $h.='<div class="metrics">';
        foreach(['Investering'=>$money($r['investment']),'Maximale netto financieringsbehoefte'=>$money($r['peak_funding']),'Verwacht break-even'=>$r['payback_date']??'Niet binnen horizon / n.v.t.','Cumulatief saldo'=>$money($r['net_over_horizon'])] as $label=>$value){
            $h.='<section><h2>'.$e($label).'</h2><strong>'.$e($value).'</strong></section>';
        }
        $h.='</div><section><h2>Kasstroomtijdlijn</h2><p>Saldo op maandultimo; tussentijdse tekorten binnen een maand worden niet berekend. Niet opgenomen in de bedrijfsliquiditeitsprognose.</p><table><thead><tr><th>Maand</th><th>Investering</th><th>Opbrengst</th><th>Kosten</th><th>Netto</th><th>Cumulatief</th></tr></thead><tbody>';
        foreach($r['timeline'] as $row){
            $h.='<tr><th scope="row">'.$e($row['month']).($row['month_end']===$r['payback_date']?' · break-even':'').'</th>';
            foreach(['investment','benefit','cost','net','cumulative'] as $k)$h.='<td'.($row[$k]<0?' class="investment-negative"':'').'>'.$e($money($row[$k])).'</td>';
            $h.='</tr>';
        }
        return $h.'</tbody></table></section>';
    }
}
