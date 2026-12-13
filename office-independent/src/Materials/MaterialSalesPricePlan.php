<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use DomainException;

/** DICO SALES005 base price calculation, never a float.
 * A = price units per order unit; B = use units per order unit;
 * N = number of units in the price basis. Price/use = price*A/(B*N).
 * See Ketenstandaard Artikelbericht SALES v1.0.1, eenhedendriehoek.
 * Only explicit, unambiguous fields qualify; price tiers with an unverified
 * quantity basis and additional price constructs stay blocked.
 */
final class MaterialSalesPricePlan
{
    public const STANDARD='SALES005_OFFICE_V1';

    public static function date(?string $value):string
    {
        if($value===null||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value))throw new DomainException('Geldige prijsdatum ontbreekt.');
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$date||$date->format('Y-m-d')!==$value||$value<'1900-01-01')throw new DomainException('Ongeldige prijsdatum.');
        return $value;
    }

    public static function decimal(?string $value,int $scale=6,bool $positive=true):string
    {
        if($value===null||!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,'.$scale.'})?$/D',$value))throw new DomainException('Expliciet decimaal brongetal ontbreekt of is buiten bereik.');
        $v=bcadd($value,'0',$scale);
        if($positive&&bccomp($v,'0',$scale)<=0)throw new DomainException('Prijs en hoeveelheid moeten positief zijn.');
        return $v;
    }

    public static function unit(?string $value):string
    {
        if($value===null||!preg_match('/^[A-Za-z0-9]{1,16}$/D',$value))throw new DomainException('Expliciete eenheid ontbreekt of is onbekend.');
        return match(strtoupper($value)){
            'PCE','PCS','ST','STUK','STUKS'=>'st','MTR','M'=>'m','MTK','M2'=>'m2','MTQ','M3'=>'m3',
            'KGM','KG'=>'kg','LTR','L'=>'l','GRM','G'=>'g','MLT','ML'=>'ml',
            default=>throw new DomainException('Eenheid '.$value.' vereist gecontroleerde veldkoppeling.'),
        };
    }

    public static function gln(?string $value):string
    {
        if($value===null||!preg_match('/^[0-9]{13}$/D',$value))throw new DomainException('Expliciete GLN ontbreekt.');
        $sum=0;for($i=0;$i<12;$i++)$sum+=(int)$value[$i]*($i%2===0?1:3);
        if((10-$sum%10)%10!==(int)$value[12])throw new DomainException('GLN-controlecijfer klopt niet.');
        return $value;
    }

    private static function text(?string $value,int $max,bool $required):?string
    {
        if($value===null){if($required)throw new DomainException('Verplicht artikelveld ontbreekt.');return null;}
        if(!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$max||preg_match('/[\x00-\x1f\x7f]/',$value))throw new DomainException('Artikelveld is ongeldig of te lang.');
        return $value;
    }

    /** Round exact rational price half-up to the existing DECIMAL(18,4) storage scale. */
    public static function perUse(string $price,string $a,string $b,string $basis):string
    {
        $p=bcmul(self::decimal($price),'1000000',0);$a=bcmul(self::decimal($a),'1000000',0);
        $b=bcmul(self::decimal($b),'1000000',0);$n=bcmul(self::decimal($basis),'1000000',0);
        $numerator=bcmul(bcmul($p,$a,0),'10000',0);
        $denominator=bcmul($b,$n,0);
        $units=bcdiv(bcadd(bcmul($numerator,'2',0),$denominator,0),bcmul($denominator,'2',0),0);
        $result=bcdiv($units,'10000',4);
        if(bccomp($result,'0',4)<=0||bccomp($result,'99999999999999.9999',4)>0)throw new DomainException('Prijs per gebruikseenheid valt buiten opslagbereik.');
        return $result;
    }

    /** One source article, possibly multiple explicit effective-date base prices. */
    public function normalize(array $row,?string $catalogueStart,?string $catalogueCurrency=null):array
    {
        if($row['issues']!==[])throw new DomainException(implode('; ',array_slice($row['issues'],0,5)));
        $code=self::text($row['code'],128,true);$description=self::text($row['description'],512,true);
        $gtin=self::text($row['gtin'],32,false);
        if($gtin!==null&&!preg_match('/^(?:[0-9]{8}|[0-9]{12,14})$/D',$gtin))throw new DomainException('GTIN heeft een afwijkend formaat.');
        $order=self::unit($row['order_unit']);$use=self::unit($row['use_unit']);
        $a=self::decimal($row['factor_a']);$b=self::decimal($row['factor_b']);
        $minimum=self::decimal($row['minimum_order'],4);
        $group=self::text($row['product_group'],255,false);
        $url=self::text($row['product_url'],1024,false);
        if($url!==null&&(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true)))throw new DomainException('Productlink vereist controle.');
        $vat=$row['vat_rate']===null?null:self::decimal($row['vat_rate'],2,false);
        if($vat!==null&&bccomp($vat,'100',2)>0)throw new DomainException('Btw-percentage buiten bereik.');
        if($row['prices']===[]||count($row['prices'])>100)throw new DomainException('Ontbrekende of te veel prijsregels.');
        $prices=[];$dates=[];
        foreach($row['prices']as$p){
            if($p['on_request']!==null&&!in_array(strtolower($p['on_request']),['false','0'],true))throw new DomainException('Prijs op aanvraag of onbekende prijsstatus.');
            // The catalogue header is an explicit source currency, not a
            // guessed EUR default. Conflicting line/header currencies fail.
            $currency=$p['currency']??$catalogueCurrency;
            if($currency!=='EUR'||($catalogueCurrency!==null&&$currency!==$catalogueCurrency))
                throw new DomainException('Ontbrekende, afwijkende of niet-EUR-bronvaluta.');
            if($p['minimum_quantity']!==null&&bccomp(self::decimal($p['minimum_quantity'],4),'1',4)!==0)
                throw new DomainException('Staffelprijs: hoeveelheidseenheid vereist een afzonderlijk bewezen koppeling.');
            $priceUnit=self::unit($p['price_unit']);$basis=self::decimal($p['basis']);
            // A set of three pieces can have one price unit and three use
            // units even if all three UoM codes are PCE (DICO example 6).
            $from=self::date($p['from']??$catalogueStart);
            $until=$p['until']===null?null:self::date($p['until']);
            if($until!==null&&$until<$from)throw new DomainException('Einddatum ligt vóór ingangsdatum.');
            if(isset($dates[$from]))throw new DomainException('Meerdere prijzen met dezelfde ingangsdatum.');
            $dates[$from]=true;
            $net=self::perUse(self::decimal($p['net']),$a,$b,$basis);
            $gross=$p['gross']===null?null:self::perUse(self::decimal($p['gross']),$a,$b,$basis);
            $prices[]=['from'=>$from,'until'=>$until,'quantity_from'=>'1.0000','currency'=>'EUR','net_price'=>$net,
                'gross_price'=>$gross,'vat_rate'=>$vat,'raw'=>$p,'price_unit'=>$priceUnit];
        }
        usort($prices,static fn(array $a,array $b):int=>strcmp($a['from'],$b['from']));
        return ['line'=>$row['line'],'code'=>$code,'description'=>$description,'gtin'=>$gtin,'order_unit'=>$order,
            'use_unit'=>$use,'factor_a'=>$a,'factor_b'=>$b,'minimum_order'=>$minimum,'product_group'=>$group,
            'product_url'=>$url,'vat_rate'=>$vat,'prices'=>$prices,'source'=>$row];
    }
}
