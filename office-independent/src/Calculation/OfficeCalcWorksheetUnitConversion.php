<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;

/** Convert only established physical equivalents without rounding canonical amounts. */
final class OfficeCalcWorksheetUnitConversion
{
    private const UNITS = [
        'mm'=>['length','1'], 'cm'=>['length','10'], 'm'=>['length','1000'], 'm¹'=>['length','1000'], 'm1'=>['length','1000'],
        'kg'=>['mass','1'], 'ton'=>['mass','1000'], 't'=>['mass','1000'],
        'liter'=>['volume','1'], 'l'=>['volume','1'], 'm³'=>['volume','1000'], 'm3'=>['volume','1000'],
        'm²'=>['area','1'], 'm2'=>['area','1'],
    ];

    public static function convert(string $from,string $to,string $quantity,array $componentCosts): array
    {
        $source=self::UNITS[$from]??null;
        $target=self::UNITS[$to]??null;
        if($source===null||$target===null||$source[0]!==$target[0]){
            throw new DomainException('Voor deze eenheidswisseling is een gecontroleerde maatvoering of conversiefactor nodig.');
        }
        $converted=bcdiv(bcmul($quantity,$source[1],8),$target[1],4);
        if(!preg_match('/^[0-9]{1,6}\.[0-9]{4}$/D',$converted)||bccomp($converted,'0',4)<=0
            ||bccomp(bcmul($converted,$target[1],8),bcmul($quantity,$source[1],8),8)!==0){
            throw new DomainException('De nieuwe hoeveelheid past niet exact binnen de beschikbare precisie.');
        }
        $costs=[];
        foreach($componentCosts as $kind=>$value){
            $total=bcmul($quantity,$value,8);
            $cost=bcdiv($total,$converted,4);
            if(!preg_match('/^[0-9]{1,8}\.[0-9]{4}$/D',$cost)||bccomp(bcmul($converted,$cost,8),$total,8)!==0){
                throw new DomainException('De kosten per soort passen na omzetting niet exact binnen vier decimalen. Er is niets gewijzigd.');
            }
            $costs[$kind]=$cost;
        }
        return ['quantity'=>$converted,'components'=>$costs];
    }
}
