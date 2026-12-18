<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

require_once __DIR__.'/OfficeCalcExternalDisplayNumber.php';

/** Read-only display of reconciled source records; never recalculates a price. */
final class OfficeCalcExternalTailView
{
    private static function decimal(mixed $raw): ?string
    {
        if (!is_string($raw) || strlen($raw)>64 ||
            !preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]{1,3}))?$/D',$raw,$m)) return null;
        $fraction=$m[3]??'';
        $exponent=(int)($m[4]??0);
        if(abs($exponent)>100)return null;
        $digits=$m[2].$fraction;
        $point=strlen($m[2])+$exponent;
        if($point<=0)$number='0.'.str_repeat('0',-$point).$digits;
        elseif($point>=strlen($digits))$number=$digits.str_repeat('0',$point-strlen($digits));
        else $number=substr($digits,0,$point).'.'.substr($digits,$point);
        return ($m[1]==='-'?'-':'').$number;
    }

    public static function render(array $rows): string
    {
        $h=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $labels=['32'=>'Directe kosten','1'=>'Opslag per kostensoort','4'=>'Subtotaal',
            '8'=>'Cumulatieve opslag','64'=>'Verkoop excl. btw','256'=>'Btw hoog',
            '512'=>'Btw laag','128'=>'Verkoop incl. btw'];
        $html='<section class="panel" id="calc-external-tail"><h2>Staartblad · originele bron</h2>'
            .'<p>De vastgelegde bronbedragen en volgorde worden getoond, zonder herberekening. Opslagnamen zoals AK, winst en risico worden niet geraden. Een streep betekent niet ingevuld in de bron.</p>'
            .'<div class="table-wrap"><table><thead><tr><th>Volgorde / type</th><th>Percentage</th><th>Loon</th><th>Materiaal</th><th>Materieel</th><th>Onderaanneming</th><th>Stelpost</th><th>Grondslag / bedrag</th><th>Subtotaal / opslag</th><th>Totaal</th></tr></thead><tbody>';
        foreach($rows as $i=>$row){
            $kind=(string)($row['itemtype']??'');
            $html.='<tr><th scope="row">'.$h((string)($row['volgnr']??($i+1)).' · '.($labels[$kind]??'Onbekend brontype').' ('.$kind.')').'</th>';
            $rate=self::decimal($row['percentage']??null);
            $html.='<td>'.($rate===null?'—':$h(OfficeCalcExternalDisplayNumber::quantity(bcmul($rate,'100',max(0,strlen(strstr($rate,'.')?:'')-1)))).'%').'</td>';
            foreach(['loon','materiaal','materieel','onderaanneming','stelpost','bedrag','subtotaal','totaal'] as $field){
                $raw=self::decimal($row[$field]??null);
                $html.='<td class="numeric">'.$h(OfficeCalcExternalDisplayNumber::money($raw)).'</td>';
            }
            $html.='</tr>';
        }
        return $html.'</tbody></table></div></section>';
    }
}
