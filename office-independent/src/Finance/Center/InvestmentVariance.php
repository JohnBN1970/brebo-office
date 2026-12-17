<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

require_once dirname(__DIR__).'/OfficeInvestmentScenario.php';
use Brebo\Office\Finance\OfficeInvestmentScenario;
use InvalidArgumentException;

/** Non-persistent comparison of a budget and explicitly supplied monthly figures.
 * Never treats a missing month as zero, never books or fetches transactions.
 */
final class InvestmentVariance
{
    private const LABELS=[
        'investment'=>'Investeringen / inrichting',
        'benefit'=>'Netto-opbrengsten / ontvangsten',
        'cost'=>'Externe / extra kaskosten',
        'net'=>'Netto kasstroom',
        'internal_allocation'=>'Interne kostentoerekening',
        'economic_net'=>'Saldo inclusief interne kosten',
    ];

    public static function compare(array $budget,string $text,string $source,string $asOf): array
    {
        if(strlen($text)>24000 || strlen($source)>500 || !preg_match('//u',$source)
            || preg_match('/[\x00-\x1f\x7f]/',$source)) throw new InvalidArgumentException('Ongeldige of te lange realisatiebron/invoer.');
        $source=trim($source);
        $split=array_key_exists('internal_allocation',$budget);
        $keys=['investment','benefit','cost','net'];
        if($split)array_push($keys,'internal_allocation','economic_net');
        $plan=array_column($budget['timeline'],null,'month');
        $actual=[];
        if(trim($text)!==''){
            if($source==='')throw new InvalidArgumentException('Vermeld de herleidbare bron van de ingevoerde realisatie.');
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$asOf,new \DateTimeZone('Europe/Amsterdam'));
            if(!$date || $date->format('Y-m-d')!==$asOf)throw new InvalidArgumentException('Ongeldige peildatum.');
            $currentMonth=$date->format('Y-m');
            foreach(preg_split('/\R/',trim($text))?:[] as $line){
                $parts=array_map('trim',explode(';',$line));
                if(count($parts)!==($split?5:4))throw new InvalidArgumentException('Gebruik voor realisatie hetzelfde vier- of vijfkoloms formaat als de begroting.');
                $month=$parts[0];
                if(!isset($plan[$month]) || isset($actual[$month]) || $month>=$currentMonth)
                    throw new InvalidArgumentException('Realisatie: gebruik elke afgesloten begrotingsmaand maximaal eenmaal. Huidige en toekomstige maanden zijn nog niet afgesloten.');
                $actual[$month]=InvestmentPreview::calculate($month,implode(';',$parts))['timeline'][0];
            }
        }
        $summary=[];$months=[];
        foreach($keys as $key)$summary[$key]=['annual_budget'=>0,'comparable_budget'=>0,'actual'=>null,'variance'=>null,'percent'=>null];
        foreach($plan as $month=>$row){
            $values=[];$observed=$actual[$month]??null;
            foreach($keys as $key){
                $planned=$row[$key];$real=$observed[$key]??null;
                $summary[$key]['annual_budget']+=$planned;
                if($real!==null){
                    $summary[$key]['comparable_budget']+=$planned;
                    $summary[$key]['actual']=($summary[$key]['actual']??0)+$real;
                }
                $values[$key]=self::difference($planned,$real,$key);
            }
            $months[]=['month'=>$month,'available'=>$observed!==null,'values'=>$values];
        }
        foreach($summary as $key=>&$line){
            if($line['actual']!==null){
                $diff=self::difference($line['comparable_budget'],$line['actual'],$key);
                $line['variance']=$diff['variance'];$line['percent']=$diff['percent'];$line['tone']=$diff['tone'];
            }else{$line['comparable_budget']=null;$line['tone']='unknown';}
        }
        unset($line);
        return ['source'=>$source,'as_of'=>$asOf,'observed_months'=>count($actual),'planned_months'=>count($plan),
            'summary'=>$summary,'months'=>$months,'labels'=>array_intersect_key(self::LABELS,array_flip($keys))];
    }

    private static function difference(int $budget,?int $actual,string $key): array
    {
        $variance=$actual===null?null:$actual-$budget;
        $cost=in_array($key,['investment','cost','internal_allocation'],true);
        return ['budget'=>$budget,'actual'=>$actual,'variance'=>$variance,
            'percent'=>$variance!==null && $budget!==0 ? round($variance/abs($budget)*100,2):null,
            'tone'=>$variance===null?'unknown':($variance===0?'neutral':(($cost?$variance>0:$variance<0)?'unfavorable':'favorable'))];
    }

    public static function render(array $report): string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $money=static fn(?int $v):string=>$v===null?'Niet bekend':OfficeInvestmentScenario::euros($v);
        $pct=static fn(?float $v):string=>$v===null?'n.v.t.':number_format($v,2,',','.').' %';
        $status=['unknown'=>'Niet bekend','neutral'=>'Volgens begroting','favorable'=>'Gunstig','unfavorable'=>'Ongunstig'];
        $html='<section aria-label="Verschillenrapport"><h2>Verschillenrapport · begroting versus realisatie</h2>'
            .'<p>Peildatum '.$h($report['as_of']).'. '.$h($report['observed_months']).' van '.$h($report['planned_months']).' maanden aangeleverd. Alleen afgesloten maanden. Realisatie is handmatig aangeleverd en niet tegen de boekhouding geverifieerd. Geen vastgelegd of goedgekeurd investeringsdossier.</p>';
        if($report['source']!=='')$html.='<p>Bronverwijzing: '.$h($report['source']).'</p>';
        $html.='<p>Verschil = realisatie minus begroting. Positieve kostenverschillen zijn ongunstig; positieve opbrengst- of saldoverschillen gunstig. Vergelijk alleen dezelfde aangeleverde maanden. Een begroting van nul heeft geen percentage. Niet-aangeleverde cijfers zijn onbekend, geen nul.</p>'
            .'<table><thead><tr><th>Onderdeel</th><th>Totale begroting</th><th>Begroting vergelijkbare maanden</th><th>Aangeleverde realisatie</th><th>Verschil</th><th>Verschil %</th><th>Beoordeling</th></tr></thead><tbody>';
        foreach($report['summary'] as $key=>$row){
            $html.='<tr><th scope="row">'.$h($report['labels'][$key]).'</th>';
            foreach(['annual_budget','comparable_budget','actual','variance'] as $col)$html.='<td>'.$h($money($row[$col])).'</td>';
            $html.='<td>'.$h($pct($row['percent'])).'</td><td'.($row['tone']==='unfavorable'?' class="investment-negative"':'').'>'.$h($status[$row['tone']]).'</td></tr>';
        }
        $html.='</tbody></table><h3>Verschillen per maand</h3>';
        foreach($report['months'] as $month){
            $html.='<details><summary>'.$h($month['month']).' · '.($month['available']?'Realisatie aangeleverd':'Realisatie onbekend').'</summary><table><thead><tr><th>Onderdeel</th><th>Begroting</th><th>Realisatie</th><th>Verschil</th><th>Verschil %</th><th>Beoordeling</th></tr></thead><tbody>';
            foreach($month['values'] as $key=>$row){
                $html.='<tr><th scope="row">'.$h($report['labels'][$key]).'</th><td>'.$h($money($row['budget'])).'</td><td>'.$h($money($row['actual'])).'</td><td>'.$h($money($row['variance'])).'</td><td>'.$h($pct($row['percent'])).'</td><td'.($row['tone']==='unfavorable'?' class="investment-negative"':'').'>'.$h($status[$row['tone']]).'</td></tr>';
            }
            $html.='</tbody></table></details>';
        }
        return $html.'</section>';
    }
}
