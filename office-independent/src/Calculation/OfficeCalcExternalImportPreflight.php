<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;

require_once __DIR__.'/OfficeCalcLineRules.php';
require_once __DIR__.'/OfficeCalcLaborNorm.php';

/**
 * Read-only gate between a reviewed external .calc mapping and native Calc.
 *
 * The caller must independently verify the private source/reader package and
 * mapping version, and obtain the evidence from the original source, not from
 * the projected native rows. This is not an upload endpoint or an import
 * authorization. It deliberately does not establish a draft, approve a
 * quotation, recalculate historical rates or write to a database.
 */
final class OfficeCalcExternalImportPreflight
{
    private const MAX_LINES = 10000;
    private const SUPPORTED_RULES = ['normal','allowance','option','note'];

    private static function decimal(mixed $value, int $scale, int $whole=18): string
    {
        if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]{0,'.($whole-1).'})(?:\.[0-9]{1,'.$scale.'})?$/D', $value)) {
            throw new DomainException('Externe bron bevat een ontbrekende of onrepresentabele decimale waarde.');
        }
        return bcadd($value, '0', $scale);
    }

    private static function same(mixed $actual, mixed $source, int $scale, string $field): void
    {
        if (self::decimal($actual,$scale) !== self::decimal($source,$scale)) {
            throw new DomainException('Externe calculatie wijkt af: '.$field.'.');
        }
    }

    private static function keys(array $value, array $keys): void
    {
        if (count($value)!==count($keys) || array_diff($keys,array_keys($value))!==[]) {
            throw new DomainException('Externe controlegrondslag onvolledig of niet ondersteund.');
        }
    }

    private static function labor(array $row, array $evidence, array $projection): string
    {
        $hours=self::decimal($evidence['labor_hours'],4,8);
        $fields=['norm','hours','hourly_rate','driver'];
        foreach ($fields as $field) {
            if (!array_key_exists('calc_labor_'.$field,$row)) {
                throw new DomainException('Arbeidsgrondslag ontbreekt.');
            }
        }
        $norm=$evidence['labor_norm'];$rate=$evidence['labor_hourly_rate'];$driver=$evidence['labor_driver'];
        if ($norm===null && $rate===null && $driver===null) {
            if ($hours!=='0.0000' || bccomp($projection['entered_component_totals']['labor'],'0',8)!==0
                || $row['calc_labor_norm']!==null || $row['calc_labor_hours']!==null
                || $row['calc_labor_hourly_rate']!==null || $row['calc_labor_driver']!==null) {
                throw new DomainException('Arbeidskosten of uren zonder volledige bronbasis.');
            }
            return $hours;
        }
        if (!is_string($driver) || !in_array($driver,['norm','hours'],true) || $driver!==$row['calc_labor_driver']) {
            throw new DomainException('Arbeidsberekeningsrichting wijkt af.');
        }
        $norm=self::decimal($norm,4,8);$rate=self::decimal($rate,4,8);
        self::same($row['calc_labor_norm'],$norm,4,'arbeidsnorm');
        self::same($row['calc_labor_hours'],$hours,4,'arbeidsuren');
        self::same($row['calc_labor_hourly_rate'],$rate,4,'arbeidstarief');
        $computed=OfficeCalcLaborNorm::calculate($projection['contract_quantity'],$driver,$driver==='norm'?$norm:$hours,$rate);
        self::same($computed['norm'],$norm,4,'herleide norm');
        self::same($computed['hours'],$hours,4,'herleide uren');
        self::same($computed['labor_unit_cost'],$projection['unit_costs']['labor'],4,'arbeidseenheidsprijs');
        self::same(bcmul($hours,$rate,8),$projection['entered_component_totals']['labor'],8,'exacte arbeidskosten');
        return $hours;
    }

    /**
     * Each pair holds an independently sourced evidence record and the mapped
     * canonical row. A successful result proves only the direct cost/hours
     * subgate, never source authenticity, headings, material identity,
     * commercial totals, VAT on sales, or acceptance.
     *
     * Non-representable distributions, adjustable rows, and unsupported
     * source properties must stay blocked until their actual mapping is proven.
     */
    public static function review(string $sourceSha256, string $mappingVersion, array $pairs, array $sourceTotals): array
    {
        if (!extension_loaded('bcmath') || !preg_match('/^[a-f0-9]{64}$/D',$sourceSha256)
            || !preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$mappingVersion) || !array_is_list($pairs)
            || count($pairs)<1 || count($pairs)>self::MAX_LINES) {
            throw new DomainException('Externe controlegrondslag ongeldig.');
        }
        self::keys($sourceTotals,['component_totals','direct_total','options_total','labor_hours','option_labor_hours']);
        if (!is_array($sourceTotals['component_totals'])) throw new DomainException('Externe kostensoorten ontbreken.');
        self::keys($sourceTotals['component_totals'],array_keys(OfficeCalcLineRules::COSTS));
        $rows=[];$seen=[];$hours='0.0000';$optionHours='0.0000';
        foreach ($pairs as $pair) {
            if (!is_array($pair)) throw new DomainException('Externe bronregel ongeldig.');
            self::keys($pair,['source_key','row','evidence']);
            $key=$pair['source_key'];
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$key) || isset($seen[$key])
                || !is_array($pair['row']) || !is_array($pair['evidence'])) {
                throw new DomainException('Externe bronregelidentiteit ontbreekt of is dubbel.');
            }
            $seen[$key]=true;$row=$pair['row'];$evidence=$pair['evidence'];
            self::keys($evidence,['source_key','quantity','unit','rule_type','vat_percent','entered_component_totals','direct_total','option_total',
                'labor_hours','labor_norm','labor_hourly_rate','labor_driver']);
            if ($evidence['source_key']!==$key || !is_string($row['unit']??null) || trim($row['unit'])==='' || strlen($row['unit'])>32
                || $row['unit']!==$evidence['unit'] || ($row['line_type']??null)!=='item'
                || !is_string($row['description']??null) || trim($row['description'])===''
                || !is_string($row['source_details']??null) || !in_array($evidence['rule_type'],self::SUPPORTED_RULES,true)) {
                throw new DomainException('Externe regelstructuur of eenheid niet ondersteund.');
            }
            $quantity=self::decimal($row['quantity']??null,4,6);
            if (bccomp($quantity,'0',4)<=0) throw new DomainException('Externe hoeveelheid niet positief.');
            self::same($quantity,$evidence['quantity'],4,'hoeveelheid');
            foreach (OfficeCalcLineRules::COSTS as $column) self::decimal($row[$column]??null,4,8);
            try { $details=json_decode($row['source_details'],true,16,JSON_THROW_ON_ERROR); }
            catch (\JsonException $error) { throw new DomainException('Externe regeleigenschappen ongeldig.',0,$error); }
            if (!is_array($details)) throw new DomainException('Externe regeleigenschappen ontbreken.');
            self::keys($details,[OfficeCalcLineRules::KEY]);
            $rule=$details[OfficeCalcLineRules::KEY];
            if (!is_array($rule)) throw new DomainException('Externe regeltype ontbreekt.');
            self::keys($rule,['type','vat_percent']);
            if ($rule['type']!==$evidence['rule_type']) throw new DomainException('Externe regeltype wijkt af.');
            self::same($rule['vat_percent'],$evidence['vat_percent'],2,'btw-percentage');
            $projection=OfficeCalcLineRules::project($row);
            if (!is_array($evidence['entered_component_totals'])) throw new DomainException('Externe kostensoorten ontbreken.');
            self::keys($evidence['entered_component_totals'],array_keys(OfficeCalcLineRules::COSTS));
            foreach ($projection['entered_component_totals'] as $kind=>$amount) {
                self::same($amount,$evidence['entered_component_totals'][$kind],8,'kostensoort '.$kind);
                if ($projection['rule_type']==='note' && bccomp($amount,'0',8)!==0) throw new DomainException('Notitie bevat een kostenbedrag.');
            }
            self::same($projection['direct_total'],$evidence['direct_total'],8,'regeltotaal');
            self::same($projection['option_total'],$evidence['option_total'],8,'optietotaal');
            $lineHours=self::labor($row,$evidence,$projection);
            if ($projection['rule_type']==='note' && bccomp($lineHours,'0',4)!==0) throw new DomainException('Notitie bevat arbeidsuren.');
            if ($projection['included']) $hours=bcadd($hours,$lineHours,4);
            elseif ($projection['rule_type']==='option') $optionHours=bcadd($optionHours,$lineHours,4);
            $rows[]=$row;
        }
        $totals=OfficeCalcLineRules::summarize($rows);
        foreach ($totals['component_totals'] as $kind=>$amount) self::same($amount,$sourceTotals['component_totals'][$kind],8,'totaal '.$kind);
        self::same($totals['direct_total'],$sourceTotals['direct_total'],8,'directe kosten');
        self::same($totals['options_total'],$sourceTotals['options_total'],8,'opties');
        self::same($hours,$sourceTotals['labor_hours'],4,'totaal arbeidsuren');
        self::same($optionHours,$sourceTotals['option_labor_hours'],4,'optie-uren');
        return ['status'=>'direct_costs_hours_reconciled_only','source_sha256'=>$sourceSha256,'mapping_version'=>$mappingVersion,
            'line_count'=>count($rows),'component_totals'=>$totals['component_totals'],'direct_total'=>$totals['direct_total'],
            'options_total'=>$totals['options_total'],'labor_hours'=>$hours,'option_labor_hours'=>$optionHours,
            'source_authenticity_verified'=>false,'commercial_reconciled'=>false,'canonical_import_performed'=>false,'import_approved'=>false];
    }
}
