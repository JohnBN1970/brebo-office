<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

/** Validate literal AI candidates against only the selected financial source. */
final class OfficeInvoiceSourceFields
{
    public const PDF_PAGE_BREAK='[PDF-paginagrens]';
    private const FIELDS=['supplier','invoice_number','invoice_date','amount_ex_vat','vat_amount','amount_inc_vat','iban'];
    private const MONEY=['amount_ex_vat','vat_amount','amount_inc_vat'];

    public static function review(mixed $candidates,string $source): array
    {
        $fields=[];$warnings=[];
        if (!is_array($candidates)||count($candidates)!==count(self::FIELDS)
            ||array_diff(array_keys($candidates),self::FIELDS)!==[]) {
            return ['fields'=>[],'warnings'=>['Factuurvoorstel niet volledig volgens het broncontract.']];
        }
        $labelledNumber=self::labelledInvoiceNumber($source);
        foreach(self::FIELDS as $key){
            $field=$candidates[$key]??null;
            if($field===null)continue;
            if(!is_array($field)||count($field)!==2||!is_string($field['value']??null)||!is_string($field['evidence']??null))continue;
            $value=$field['value'];$evidence=$field['evidence'];
            if(trim($value)!==$value||$value===''||strlen($value)>480||strlen($evidence)>880
                ||!mb_check_encoding($value,'UTF-8')||!mb_check_encoding($evidence,'UTF-8')
                ||!str_contains($source,$evidence)||!str_contains($evidence,$value)
                ||str_contains($evidence,self::PDF_PAGE_BREAK)||str_contains($evidence,"\f")
                ||preg_match('/[\x00-\x1f\x7f]/u',$value))continue;
            if(in_array($key,self::MONEY,true)||$key==='invoice_number'){
                if(!preg_match('/(?<![\p{L}\d.,+-])'.preg_quote($value,'/').'(?![\p{L}\d.,+-])/u',$evidence)
                    && !($key==='invoice_number' && $labelledNumber!==null
                        && $labelledNumber['value']===$value))continue;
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
        // PDF-to-text providers can concatenate the label and value. Recover only
        // a unique, explicitly labelled number from this same selected source.
        if($labelledNumber!==null){
            if(isset($fields['invoice_number'])&&$fields['invoice_number']['value']!==$labelledNumber['value']){
                unset($fields['invoice_number']);
                $warnings[]='Tegenstrijdige factuurnummers; controleer het origineel.';
            }elseif(!isset($fields['invoice_number'])){
                $fields['invoice_number']=$labelledNumber;
            }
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

    /** A literal label/value pair only; never infer a number from a filename or order reference. */
    public static function labelledInvoiceNumber(string $source): ?array
    {
        $label='(?:factuurnummer|factuur\h+nr\.?|invoice\h+(?:number|no\.?|#)|rechnungsnummer)';
        // Multiple labels are ambiguous, even if only one has a parseable value.
        if(preg_match_all('/'.$label.'/iu',$source)!==1)return null;
        $columnHeader=false;
        $column=self::columnInvoiceNumber($source,$label,$columnHeader);
        // A recognized but ambiguous table must not fall through to a different cell.
        if($columnHeader)return $column;
        return self::adjacentInvoiceNumber($source,$label);
    }

    private static function adjacentInvoiceNumber(string $source,string $label): ?array
    {
        $pattern='/(?:(?<![\p{L}\d._\/-])|(?<=Factuur)|(?<=Invoice))'.$label
            .'(?:(?:\h*[:#|]\h*|\h+|\h*\r?\n\h*)(?<separated>[\p{L}\d][\p{L}\d._\/-]{0,79}?)'
            .'|(?<joined>(?-i:[\p{Lu}\d])[\p{L}\d._\/-]{0,79}?))'
            .'(?=\h*(?:\||\r?\n|\z|(?:factuurdatum|invoice\h+date|rechnungsdatum)\h*[:|]?\h*\d{1,4}[-\/.]\d))/iu';
        if(preg_match_all($pattern,$source,$matches,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL)!==1)return null;
        $match=$matches[0];
        $value=$match['separated']??$match['joined'];
        return self::numberProposal($value,$match[0]);
    }

    /** Preserve column association; do not jump over another row or page to find a number. */
    private static function columnInvoiceNumber(string $source,string $label,bool &$columnHeader): ?array
    {
        $lines=explode("\n",$source);
        $header='(?:'.$label.'|leverancier|supplier|factuurdatum|invoice\h+date|rechnungsdatum|ordernummer|order\h+number|klantnummer|customer\h+number|factuur\h+aan|bill\h+to|vervaldatum|due\h+date)';
        $isHeader=static fn(string $s):bool=>preg_match('/\A'.$header.'\h*:?\z/iu',trim($s))===1;
        $isLabel=static fn(string $s):bool=>preg_match('/\A'.$label.'\h*:?\z/iu',trim($s))===1;
        $table=static function(string $line):array {
            $line=trim($line," \t\r");
            if(!str_starts_with($line,'|')||!str_ends_with($line,'|')||str_contains($line,'\\')||str_contains($line,"\f"))return [];
            return array_map('trim',explode('|',substr($line,1,-1)));
        };
        $columns=static function(string $line):array {
            if(str_contains($line,"\t")||str_contains($line,"\f"))return [];
            $parts=preg_split('/ {2,}/u',rtrim($line," \r"),-1,PREG_SPLIT_NO_EMPTY|PREG_SPLIT_OFFSET_CAPTURE);
            $result=[];
            foreach($parts?:[] as [$cell,$offset]){
                $leading=strlen($cell)-strlen(ltrim($cell,' '));
                if(trim($cell)!=='')$result[]=[trim($cell),mb_strlen(substr($line,0,$offset+$leading),'UTF-8')];
            }
            return $result;
        };
        foreach($lines as $i=>$line){
            if(!preg_match('/'.$label.'/iu',$line))continue;
            $cells=$table($line);
            if(count($cells)>=2&&count($cells)<=8&&count(array_filter($cells,$isHeader))===count($cells)){
                $index=array_search(true,array_map($isLabel,$cells),true);
                if($index===false)continue;
                $columnHeader=true;
                $separator=$table($lines[$i+1]??'');
                $values=$table($lines[$i+2]??'');
                if($index===false||count($separator)!==count($cells)||count($values)!==count($cells)
                    ||count(array_filter($separator,static fn($s)=>preg_match('/\A:?-{3,}:?\z/D',$s)===1))!==count($cells)
                    ||$table($lines[$i+3]??'')!==[])return null;
                return self::numberProposal($values[$index],implode("\n",array_slice($lines,$i,3)));
            }
            $positions=$columns($line);
            $heads=array_column($positions,0);
            if(count($heads)<2||count($heads)>8||count(array_filter($heads,$isHeader))!==count($heads))continue;
            $index=array_search(true,array_map($isLabel,$heads),true);
            if($index===false)continue;
            $columnHeader=true;
            $j=$i+1;
            if(isset($lines[$j])&&trim($lines[$j]," \t\r")==='')++$j;
            $values=$columns($lines[$j]??'');
            if(count($values)!==count($positions)||$values[$index][1]!==$positions[$index][1])return null;
            // Another value at the same column is ambiguous; do not pick the first.
            $next=$columns($lines[$j+1]??'');
            foreach($next as [$value,$offset]){
                if($offset===$positions[$index][1]&&self::numberProposal($value,$value)!==null)return null;
            }
            return self::numberProposal($values[$index][0],implode("\n",array_slice($lines,$i,$j-$i+1)));
        }
        return null;
    }

    private static function numberProposal(mixed $value,string $evidence): ?array
    {
        // Conservative fallback shape: no letters after the first digit.
        // Do not swallow joined next-field names or fabricate complex references.
        if(!is_string($value)||strlen($value)>80||strlen($evidence)>880
            ||!preg_match('/\A(?:[A-Z]+(?:[-._\/][A-Z]+)*[-._\/]?)?[0-9]+(?:[-._\/][0-9]+)*\z/D',$value)
            ||preg_match('/(?:FACTUURDATUM|FACTUURNUMMER|ORDERNUMMER|ORDERNUMBER|BESTELNUMMER|INVOICEDATE|INVOICENUMBER|RECHNUNGSDATUM|RECHNUNGSNUMMER|TOTAAL|TOTAL|BEDRAG|AMOUNT|LEVERANCIER|SUPPLIER|IBAN|BTW|VAT)/',$value))return null;
        return ['value'=>$value,'confidence'=>'review','evidence'=>$evidence];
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
