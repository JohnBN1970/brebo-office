<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

/** Validate literal AI candidates against only the selected financial source. */
final class OfficeInvoiceSourceFields
{
    private const FIELDS=['supplier','invoice_number','invoice_date','amount_ex_vat','vat_amount','amount_inc_vat','iban'];
    private const MONEY=['amount_ex_vat','vat_amount','amount_inc_vat'];

    public static function review(mixed $candidates,string $source): array
    {
        $fields=[];$warnings=[];
        if (!is_array($candidates)||count($candidates)!==count(self::FIELDS)
            ||array_diff(array_keys($candidates),self::FIELDS)!==[]) {
            return ['fields'=>[],'warnings'=>['Factuurvoorstel niet volledig volgens het broncontract.']];
        }
        foreach(self::FIELDS as $key){
            $field=$candidates[$key]??null;
            if($field===null)continue;
            if(!is_array($field)||count($field)!==2||!is_string($field['value']??null)||!is_string($field['evidence']??null))continue;
            $value=$field['value'];$evidence=$field['evidence'];
            if(trim($value)!==$value||$value===''||strlen($value)>480||strlen($evidence)>880
                ||!mb_check_encoding($value,'UTF-8')||!mb_check_encoding($evidence,'UTF-8')
                ||!str_contains($source,$evidence)||!str_contains($evidence,$value)
                ||preg_match('/[\x00-\x1f\x7f]/u',$value))continue;
            if(in_array($key,self::MONEY,true)||$key==='invoice_number'){
                if(!preg_match('/(?<![\p{L}\d.,+-])'.preg_quote($value,'/').'(?![\p{L}\d.,+-])/u',$evidence))continue;
            }
            $normalized=match($key){
                'supplier'=>mb_strlen($value)<=120&&preg_match('/\p{L}/u',$value)?$value:null,
                'invoice_number'=>preg_match('/^[\p{L}\d][\p{L}\d ._\/-]{0,79}$/uD',$value)&&preg_match('/\d/u',$value)?$value:null,
                'invoice_date'=>self::date($value),
                'iban'=>self::iban($value),
                default=>self::amount($value),
            };
            if($normalized!==null)$fields[$key]=['value'=>$normalized,'confidence'=>'review','evidence'=>$evidence];
        }
        if(isset($fields['amount_ex_vat'],$fields['vat_amount'],$fields['amount_inc_vat'])){
            $net=self::cents($fields['amount_ex_vat']['value']);
            $vat=self::cents($fields['vat_amount']['value']);
            $gross=self::cents($fields['amount_inc_vat']['value']);
            if($net+$vat!==$gross){
                foreach(self::MONEY as $key)unset($fields[$key]);
                $warnings[]='Bedragen sluiten niet aan (netto + btw ≠ bruto); controleer alle totalen in het origineel.';
            }
        }else{
            $warnings[]='Netto, btw en bruto zijn niet alle drie vastgesteld; de totalen zijn niet volledig gecontroleerd.';
        }
        return ['fields'=>$fields,'warnings'=>$warnings];
    }

    private static function amount(string $raw): ?string
    {
        if(preg_match('/^(?:\d{1,10}|\d{1,3}(?:\.\d{3}){1,3}),\d{2}$/D',$raw)){
            $raw=str_replace(',','.',str_replace('.','',$raw));
        }elseif(preg_match('/^\d{1,3}(?:,\d{3}){1,3}\.\d{2}$/D',$raw)){
            $raw=str_replace(',','',$raw);
        }
        if(!preg_match('/^\d{1,10}\.\d{2}$/D',$raw))return null;
        [$whole,$fraction]=explode('.',$raw);
        return (ltrim($whole,'0')?:'0').'.'.$fraction;
    }

    private static function cents(string $value): int
    {
        return (int)str_replace('.','',$value);
    }

    private static function date(string $value): ?string
    {
        if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)){
            [$year,$month,$day]=[(int)$m[1],(int)$m[2],(int)$m[3]];
        }elseif(preg_match('/^(\d{1,2})([-\/.])(\d{1,2})\2(\d{4})$/D',$value,$m)){
            [$year,$month,$day]=[(int)$m[4],(int)$m[3],(int)$m[1]];
        }else return null;
        return $year>=1900&&$year<=2200&&checkdate($month,$day,$year)?sprintf('%04d-%02d-%02d',$year,$month,$day):null;
    }

    private static function iban(string $value): ?string
    {
        $value=strtoupper(str_replace(' ','',$value));
        if(!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/D',$value))return null;
        $tail=substr($value,4).substr($value,0,4);$mod=0;
        foreach(str_split($tail) as $ch){
            $digits=ctype_digit($ch)?$ch:(string)(ord($ch)-55);
            foreach(str_split($digits) as $digit)$mod=($mod*10+(int)$digit)%97;
        }
        return $mod===1?$value:null;
    }
}
