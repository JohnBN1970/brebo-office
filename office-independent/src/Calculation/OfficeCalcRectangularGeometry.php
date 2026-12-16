<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;

/** Discipline-independent rectangular geometry. No invented window type or dwelling identity.
 * An area source, linear source or volume source needs no geometry conversion.
 * Only explicit rectangular dimensions and a whole item count may use this helper.
 */
final class OfficeCalcRectangularGeometry
{
    private static function dimension(mixed $value): string
    {
        if(!is_string($value)||!preg_match('/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,4})?$/D',$value)
            ||bccomp($value,'0',4)<=0)throw new DomainException('Ongeldige afmeting.');
        return bcadd($value,'0',4);
    }

    public static function calculate(mixed $width,mixed $height,string $count): array
    {
        if(!extension_loaded('bcmath'))throw new DomainException('BCMath vereist.');
        if(!preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.0{1,4})?$/D',$count))
            throw new DomainException('Maatvoering vereist een geheel aantal rechthoekige bouwdelen.');
        $width=self::dimension($width);$height=self::dimension($height);
        $count=bcadd($count,'0',4);
        $perimeter=bcadd(bcmul('2',$width,4),bcmul('2',$height,4),4);
        // Keep the full product until the scope total is known.
        $area=bcmul($width,$height,8);
        return ['width_m'=>$width,'height_m'=>$height,'perimeter_per_item_m'=>$perimeter,'area_per_item_m2'=>$area,
            'items_total'=>$count,'perimeter_total_m'=>bcmul($perimeter,$count,4),'area_total_m2'=>bcmul($area,$count,4)];
    }

    /** Source quantities retain their own units; a linear metre is not necessarily a perimeter. */
    public static function sourceBases(string $unit,string $quantity): array
    {
        $unit=mb_strtolower(trim($unit));
        $bases=['source'=>$quantity];
        if(in_array($unit,['st','stuk','stuks','pcs'],true))$bases['item']=$quantity;
        if(in_array($unit,['m2','m²','m^2'],true))$bases['area_m2']=$quantity;
        return $bases;
    }
}
