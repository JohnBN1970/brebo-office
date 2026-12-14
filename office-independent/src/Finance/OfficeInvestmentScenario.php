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
