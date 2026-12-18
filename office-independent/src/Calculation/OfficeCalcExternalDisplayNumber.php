<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

/** Presentation only: Dutch decimal notation without modifying persisted values. */
final class OfficeCalcExternalDisplayNumber
{
    private static function format(mixed $value,bool $money):string
    {
        if($value===null)return '—';
        $raw=(string)$value;
        if(!preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D',$raw,$parts))return $raw;
        $negative=$parts[1]==='-';
        $unsigned=$parts[2].(isset($parts[3])?'.'.$parts[3]:'');
        // Round currency to cents using exact decimal arithmetic, not float.
        if($money)$unsigned=bcadd($unsigned,'0.005',2);
        [$integer,$fraction]=array_pad(explode('.',$unsigned,2),2,'');
        $integer=ltrim($integer,'0');if($integer==='')$integer='0';
        $fraction=$money?str_pad($fraction,2,'0'):rtrim($fraction,'0');
        $sign=$negative&&($integer!=='0'||trim($fraction,'0')!=='')?'-':'';
        $grouped=preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/','.',$integer);
        return $sign.$grouped.($fraction===''?'':','.$fraction);
    }

    public static function quantity(mixed $value):string{return self::format($value,false);}
    public static function money(mixed $value):string{return self::format($value,true);}
}
