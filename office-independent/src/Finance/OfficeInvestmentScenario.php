<?php
declare(strict_types=1);

namespace Brebo\Office\Finance;

use InvalidArgumentException;

/** Reusable, local EUR investment scenario, with constant annual net cash flow.
 * This is a calculation only: no financing, accounting write, approval or investment advice.
 */
final class OfficeInvestmentScenario
{
    private static function cents(mixed $raw): int
    {
        if(!is_string($raw)||!preg_match('/\A(0|[1-9][0-9]{0,7})(?:[,.]([0-9]{1,2}))?\z/D',$raw,$m)){
            throw new InvalidArgumentException('Vul alle bedragen in (EUR, maximaal twee decimalen; 0 alleen indien bewust nul).');
        }
        return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    }

    public static function euros(int $cents): string
    {
        return ($cents<0?'-':'').'EUR '.number_format(abs($cents)/100,2,',','.');
    }

    public static function inputAmount(int $cents): string
    {
        return number_format($cents/100,2,',','');
    }

    public static function calculate(array $input): array
    {
        $investment=self::cents($input['investment']??null);
        $benefit=self::cents($input['annual_benefit']??null);
        $cost=self::cents($input['annual_cost']??null);
        $years=$input['horizon']??null;
        $assumptions=array_key_exists('assumptions',$input)?$input['assumptions']:'';
        if(is_string($assumptions))$assumptions=str_replace(["\r\n","\r"],"\n",$assumptions);
        if(!is_string($years)||!preg_match('/\A(?:[1-9]|1[0-9]|20)\z/D',$years)
            ||!is_string($assumptions)||strlen($assumptions)>1000
            ||!preg_match('//u',$assumptions)||preg_match('/[\x00-\x08\x0b-\x1f\x7f]/',$assumptions)){
            throw new InvalidArgumentException('Kies 1 tot 20 jaar. Een eventuele toelichting mag maximaal 1000 bytes bevatten en geen ongeldige tekens.');
        }
        $annual=$benefit-$cost;
        $total=$annual*(int)$years-$investment;
        return ['investment'=>$investment,'annual_benefit'=>$benefit,'annual_cost'=>$cost,'annual_net'=>$annual,
            'horizon'=>(int)$years,'net_over_horizon'=>$total,'assumptions'=>trim($assumptions),
            'payback_years'=>$investment>0&&$annual>0?$investment/$annual:null];
    }


    /**
     * Explicit monthly forecast. Each row is a calendar month; cash is assumed
     * to move at month end. No interpolated day, discounting or actuals.
     */
    public static function calculateTimeline(array $input): array
    {
        $start=$input['start_month']??null;
        $months=$input['months']??null;
        $rows=$input['cash_flows']??null;
        if(!is_string($start)||!preg_match('/\A20[0-9]{2}-(?:0[1-9]|1[0-2])\z/D',$start)
            ||!is_int($months)||$months<1||$months>240||!is_array($rows)||!array_is_list($rows)||count($rows)!==$months){
            throw new InvalidArgumentException('Kies een startmaand en vul alle 1 tot 240 maanden expliciet in.');
        }
        $date=new \DateTimeImmutable($start.'-01',new \DateTimeZone('UTC'));
        $balance=0;$investment=0;$benefit=0;$cost=0;$peakFunding=0;
        $timeline=[];$lastNegative=null;$firstInvestment=null;
        foreach($rows as $i=>$row){
            if(!is_array($row)||($row['month']??null)!==$date->format('Y-m')){
                throw new InvalidArgumentException('Kasstromen moeten exact eenmaal per maand in kalenderorde staan.');
            }
            $outlay=self::cents($row['investment']??null);
            $income=self::cents($row['benefit']??null);
            $expense=self::cents($row['cost']??null);
            if($outlay>0&&$firstInvestment===null)$firstInvestment=$i;
            $investment+=$outlay;$benefit+=$income;$cost+=$expense;
            $net=$income-$expense-$outlay;$balance+=$net;
            $peakFunding=max($peakFunding,-$balance);
            if($balance<0)$lastNegative=$i;
            $timeline[]=['month'=>$date->format('Y-m'),'month_end'=>$date->format('Y-m-t'),
                'investment'=>$outlay,'benefit'=>$income,'cost'=>$expense,'net'=>$net,'cumulative'=>$balance];
            $date=$date->modify('+1 month');
        }
        // Sustained break-even: never report an early crossing followed by a deficit.
        $payback=null;
        if($firstInvestment!==null&&$balance>=0){
            $index=max($firstInvestment,($lastNegative??-1)+1);
            $payback=$timeline[$index]['month_end'];
        }
        return ['start_month'=>$start,'months'=>$months,'investment'=>$investment,'benefit'=>$benefit,
            'cost'=>$cost,'net_over_horizon'=>$balance,'peak_funding'=>$peakFunding,
            'payback_date'=>$payback,'timeline'=>$timeline];
    }

    public static function paybackDetail(array $r): string
    {
        return $r['investment']===0
            ?'Niet van toepassing: geen initiële investering ingevoerd.'
            :($r['annual_net']<=0?'Geen terugverdientijd bij een niet-positieve jaarlijkse kasstroom.'
                :number_format($r['payback_years'],2,',','.').' jaar ('.($r['payback_years']>$r['horizon']?'buiten':'binnen').' de gekozen horizon).');
    }

    /** Display data from the calculated result; tone is about arithmetic, never approval. */
    public static function cards(array $r): array
    {
        $payback=$r['payback_years'];
        return [
            ['key'=>'annual-net','label'=>'Netto kasstroom per jaar','value'=>str_replace('EUR ','€ ',self::euros($r['annual_net'])),
                'detail'=>'Opbrengst minus extra exploitatiekosten','tone'=>$r['annual_net']<0?'negative':'neutral'],
            ['key'=>'payback','label'=>'Eenvoudige terugverdientijd','value'=>$payback===null?($r['investment']===0?'N.v.t.':'Geen'):number_format($payback,2,',','.').' jaar',
                'detail'=>self::paybackDetail($r),'tone'=>$r['investment']>0&&($payback===null||$payback>$r['horizon'])?'negative':'neutral'],
            ['key'=>'cumulative','label'=>'Cumulatief saldo','value'=>str_replace('EUR ','€ ',self::euros($r['net_over_horizon'])),
                'detail'=>'Na '.$r['horizon'].' jaar, inclusief initiële investering','tone'=>$r['net_over_horizon']<0?'negative':'neutral'],
        ];
    }
}
