<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

/** Read-only sum of individual labor hours, never crew days or money. */
final class OfficeCalcProjectLaborTotal
{
    /** Stored labor evidence is independent of the primary cost code and tariff.
     * Explicit zero hours/rates are valid evidence; a completely empty basis is not.
     * Incomplete evidence must stay visible as an unknown labor line. */
    public static function isApplicable(array $line): bool
    {
        if(($line['cost_type']??'')==='labor'
            ||(isset($line['cost_components'])&&bccomp((string)($line['cost_components']['labor']??'0'),'0',4)>0)
            ||is_array($line['component_adjustment']['base_labor']??null))return true;
        foreach(['labor_hours','labor_norm','labor_hourly_rate','labor_driver'] as $field){
            $value=$line[$field]??null;
            if($value!==null&&$value!=='')return true;
        }
        return false;
    }

    /** Roll up each canonical line once per ancestor; use the existing labor
     * inclusion, effective quantity and completeness rules at every level. */
    public static function byHeading(array $lines, array $headings): array
    {
        $known = array_column($headings, null, 'id');
        $buckets = [0 => []];
        foreach ($known as $id => $heading) $buckets[(int)$id] = [];
        foreach ($lines as $line) {
            $id = (int)($line['heading_id'] ?? 0);
            if (!isset($known[$id])) {
                $buckets[0][] = $line;
                continue;
            }
            $path = array_unique(array_map('intval', array_merge($known[$id]['ancestor_ids'] ?? [], [$id])));
            foreach ($path as $ancestor) {
                if ($ancestor > 0 && isset($known[$ancestor])) $buckets[$ancestor][] = $line;
            }
        }
        return array_map(static fn(array $bucket): array => self::summarize($bucket), $buckets);
    }

    public static function summarize(array $lines): array
    {
        $hours='0.0000';
        $unknown=0;
        $count=0;
        foreach($lines as $line){
            if(!is_array($line))throw new \DomainException('Ongeldige calculatieregel.');
            if(($line['included']??true)===false||in_array($line['rule_type']??'normal',['option','note'],true))continue;
            $value=$line['labor_hours']??null;
            if(!self::isApplicable($line))continue;
            ++$count;
            $effective=$line['effective_quantity']??null;
            $contract=$line['quantity_decimal']??null;
            if($effective!==null){
                if(!is_string($effective)||!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,4})?$/D',$effective))
                    throw new \DomainException('Ongeldige effectieve arbeidshoeveelheid.');
                if(bccomp($effective,'0',4)===0)continue;
            }
            if($value===null||$value===''){$unknown++;continue;}
            $value=(string)$value;
            if(!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,4})?$/D',$value))
                throw new \DomainException('Ongeldige arbeidsuren.');
            if($effective!==null&&$contract!==null){
                $contract=(string)$contract;
                if(!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,4})?$/D',$contract))throw new \DomainException('Ongeldige contracthoeveelheid voor arbeid.');
                if(bccomp($contract,'0',4)===0){$unknown++;continue;}
                // The entered hours belong to the contract quantity. Actual
                // quantity changes scale those hours without changing its norm.
                if(bccomp($contract,$effective,4)!==0)$value=bcdiv(bcmul($value,$effective,8),$contract,4);
            }
            $hours=bcadd($hours,$value,4);
        }
        return ['hours'=>$hours,'labor_lines'=>$count,'unknown_lines'=>$unknown,'complete'=>$unknown===0];
    }
}
