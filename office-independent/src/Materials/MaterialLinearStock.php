<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use DomainException;

/** Optional reviewed attributes, stored in the existing immutable import receipt. */
final class MaterialLinearStock
{
    public const FIELDS=['stock_profile_key','stock_length_mm','stock_pack_size','stock_price_basis'];

    public static function normalize(array $input,array $row): ?array
    {
        $values=[];
        foreach(self::FIELDS as $field){
            $value=$input[$field]??'';
            if(!is_string($value))throw new DomainException('Ongeldige technische materiaalgegevens.');
            $values[$field]=trim($value);
        }
        if(count(array_filter($values,static fn(string $v):bool=>$v!==''))===0)return null;
        $profile=$values['stock_profile_key'];
        $length=$values['stock_length_mm'];
        $pack=$values['stock_pack_size'];
        $basis=match(mb_strtolower($values['stock_price_basis'])){
            'stock','handelslengte','stuk'=>'stock',
            'm','meter','m1','m¹'=>'m',
            'package','verpakking','pak','doos'=>'package',
            default=>null,
        };
        if(!preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D',$profile)
            ||!preg_match('/^[1-9][0-9]{0,5}$/D',$length)||(int)$length>100000
            ||!preg_match('/^[1-9][0-9]{0,3}$/D',$pack)||(int)$pack>1000
            ||$basis===null||!self::isMetre($row['unit']??null))
            throw new DomainException('Vul voor een zaagartikel profielcode, lengte in hele mm, stuks per verpakking, bronprijsbasis en gebruikseenheid meter in.');
        $sourceUnit=mb_strtolower(trim((string)($row['source_price_unit']??'')));
        $factor=(string)($row['use_per_price_unit']??'1');
        $lengthM=bcdiv($length,'1000',3);
        $expected=match($basis){
            'stock'=>$lengthM,
            'package'=>bcmul($lengthM,$pack,3),
            'm'=>'1',
        };
        $sourceMatches=match($basis){
            'stock'=>in_array($sourceUnit,['handelslengte','stock','st','stuk','stuks','pcs'],true),
            'package'=>in_array($sourceUnit,['verpakking','package','pak','doos','pakket','bundel'],true),
            'm'=>$sourceUnit===''||self::isMetre($sourceUnit),
        };
        if(!$sourceMatches||!self::decimal($factor)||bccomp($factor,$expected,6)!==0)
            throw new DomainException('Prijsbasis, gebruikseenheden, handelslengte en verpakking sluiten niet aan. Controleer de oorspronkelijke leveranciersprijs.');
        foreach(['source_price','price_quantity','discount_percentage'] as $field)
            if(!self::decimal($row[$field]??null))throw new DomainException('Herleidbare bronprijs ontbreekt.');
        if(bccomp($row['source_price'],'0',6)<=0||bccomp($row['price_quantity'],'0',6)<=0||bccomp($row['discount_percentage'],'100',6)>=0)
            throw new DomainException('Ongeldige bronprijs of korting.');
        $discounted=bcmul($row['source_price'],bcsub('1',bcdiv($row['discount_percentage'],'100',8),8),14);
        $unitPrice=bcdiv($discounted,$row['price_quantity'],4);
        if(!preg_match('/^[0-9]{1,9}\.[0-9]{4}$/D',$unitPrice)||bccomp($unitPrice,'0',4)<=0
            ||bccomp(bcmul($unitPrice,$row['price_quantity'],14),$discounted,14)!==0)
            throw new DomainException('De exacte prijs per handelslengte, meter of verpakking past niet in vier decimalen. Controleer de bron; geen stille afronding.');
        return ['contract'=>'office-linear-stock-v1','profile_key'=>$profile,'stock_length_mm'=>(int)$length,
            'pack_size'=>(int)$pack,'price_basis'=>$basis,'unit_price'=>$unitPrice];
    }

    /** Recheck receipt against the original reviewed prices, never a browser price. */
    public static function fromReviewedRow(array $row): ?array
    {
        $stored=$row['linear_stock']??null;
        if($stored===null)return null;
        if(!is_array($stored))throw new DomainException('Ongeldige technische materiaalrevisie.');
        $validated=self::normalize([
            'stock_profile_key'=>$stored['profile_key']??'',
            'stock_length_mm'=>(string)($stored['stock_length_mm']??''),
            'stock_pack_size'=>(string)($stored['pack_size']??''),
            'stock_price_basis'=>$stored['price_basis']??'',
        ],$row);
        if($validated===null||$validated!==$stored)throw new DomainException('Technische materiaalrevisie wijkt af van bronprijs.');
        return $validated;
    }

    public static function isMetre(mixed $unit):bool
    {
        return is_string($unit)&&in_array(mb_strtolower(trim($unit)),['m','m1','m¹','mtr','meter'],true);
    }

    private static function decimal(mixed $value):bool
    {
        return is_string($value)&&preg_match('/^[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',$value)===1;
    }
}
