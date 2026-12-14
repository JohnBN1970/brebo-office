<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;
require_once __DIR__.'/OfficeCalcUnitCatalog.php';

/** Convert only established physical equivalents without rounding canonical amounts. */
final class OfficeCalcWorksheetUnitConversion
{


    public static function convert(string $from,string $to,string $quantity,array $componentCosts): array
    {
        $source=OfficeCalcUnitCatalog::physical($from);
        $target=OfficeCalcUnitCatalog::physical($to);
        if($source===null||$target===null||$source[0]!==$target[0]){
            throw new DomainException('Voor deze eenheidswisseling is een gecontroleerde maatvoering of conversiefactor nodig.');
        }
        $converted=bcdiv(bcmul($quantity,$source[1],8),$target[1],4);
        if(!preg_match('/^[0-9]{1,6}\.[0-9]{4}$/D',$converted)||bccomp($converted,'0',4)<=0
            ||bccomp(bcmul($converted,$target[1],8),bcmul($quantity,$source[1],8),8)!==0){
            throw new DomainException('De nieuwe hoeveelheid past niet exact binnen de beschikbare precisie.');
        }
        return self::toQuantity($quantity,$converted,$componentCosts);
    }

    /** Reprice only to a separately established physical quantity. */
    public static function toQuantity(string $quantity,string $target,array $componentCosts):array
    {
        if(!preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,4})?$/D',$quantity)||bccomp($quantity,'0',4)<=0
            ||!preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,8})?$/D',$target)||bccomp($target,'0',8)<=0)
            throw new DomainException('Ongeldige exacte hoeveelheid voor eenheidsomzetting.');
        $converted=bcadd($target,'0',4);
        if(bccomp($converted,$target,8)!==0||bccomp($converted,'0',4)<=0)
            throw new DomainException('De nieuwe hoeveelheid past niet exact binnen de beschikbare precisie.');
        $costs=[];
        foreach($componentCosts as $kind=>$value){
            if(!is_string($value)||!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D',$value))throw new DomainException('Ongeldige kostencomponent.');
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
