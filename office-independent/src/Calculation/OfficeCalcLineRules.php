<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/**
 * Exact native projection of the existing RuleType / CalculationRow /
 * CalculationTotals contract. Options are separate, notes have no financial
 * effect, actual quantity applies only to adjustable rows, and distributed
 * costs remain included exactly once. No alternative cost storage is created.
 */
final class OfficeCalcLineRules
{
    public const KEY = '_office_rule_v1';
    public const TYPES = ['normal','allowance','option','note','distributed','adjustable'];
    public const LABELS = ['normal'=>'Normaal','allowance'=>'Stelpost','option'=>'Optie','note'=>'Notitie','distributed'=>'Verdisconterend','adjustable'=>'Verrekenbaar'];
    public const COSTS = ['labor'=>'labour_unit_cost','material'=>'material_unit_cost','equipment'=>'equipment_unit_cost','subcontract'=>'subcontracting_unit_cost','other'=>'other_unit_cost'];
    /** Defaults for authorized internal print previews; never a customer quotation permission. */
    public const PRINT_VISIBILITY = ['profile'=>'Volgens afdruksjabloon','show'=>'Detail standaard tonen','hide'=>'Detail standaard verbergen'];
    public const BASES = ['direct_cost','labour','material','quantity','equal','manual'];

    private static function decimal(mixed $value, string $label, int $scale = 4): string
    {
        if (!is_string($value) && !is_int($value)) throw new DomainException('Ongeldige '.$label.'.');
        $text = str_replace(',', '.', trim((string)$value));
        if (!preg_match('/^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,'.$scale.'})?$/D', $text))
            throw new DomainException('Ongeldige '.$label.'.');
        return bcadd($text, '0', $scale);
    }

    public static function metadata(array $row): array
    {
        $raw = $row['source_details'] ?? '';
        $details = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        $stored = is_array($details) ? ($details[self::KEY] ?? []) : [];
        if (!is_array($stored)) throw new DomainException('Ongeldige opgeslagen regeleigenschappen.');
        return self::normalize($stored);
    }

    /** Blank actual quantity restores the original contract quantity. */
    public static function normalize(array $input): array
    {
        if (!extension_loaded('bcmath')) throw new DomainException('BCMath vereist.');
        $type = $input['type'] ?? $input['rule_type'] ?? 'normal';
        if (!is_string($type) || !in_array($type, self::TYPES, true)) throw new DomainException('Onbekend regeltype.');
        $actualRaw = $input['actual_quantity'] ?? '';
        if (!is_string($actualRaw) && !is_int($actualRaw) && $actualRaw !== null) throw new DomainException('Ongeldige werkelijke hoeveelheid.');
        $actual = trim((string)$actualRaw) === '' ? null : self::decimal($actualRaw, 'werkelijke hoeveelheid');
        if ($type !== 'adjustable') $actual = null;
        if ($actual !== null && bccomp($actual, '1000000', 4) >= 0) throw new DomainException('Werkelijke hoeveelheid buiten bereik.');
        $vat = self::decimal($input['vat_percent'] ?? '21', 'btw-percentage', 2);
        if (bccomp($vat, '100', 2) > 0) throw new DomainException('Btw-percentage buiten bereik.');
        $reviewed = $input['reviewed'] ?? false;
        if (!in_array($reviewed, [false,true,'0','1',0,1], true)) throw new DomainException('Ongeldige controlestatus.');
        $visibility = $input['print_visibility'] ?? 'profile';
        if (!is_string($visibility) || !isset(self::PRINT_VISIBILITY[$visibility])) throw new DomainException('Ongeldige afdrukzichtbaarheid.');
        $distribution = null;
        if ($type === 'distributed') {
            $raw = $input['distribution'] ?? [];
            if (!is_array($raw)) throw new DomainException('Ongeldige verdeelsleutel.');
            $basis = $raw['basis'] ?? $input['distribution_basis'] ?? 'direct_cost';
            $targets = $raw['targets'] ?? $input['distribution_targets'] ?? [];
            $weights = $raw['weights'] ?? $input['distribution_weights'] ?? [];
            if (!is_string($basis) || !in_array($basis, self::BASES, true) || !is_array($targets) || !is_array($weights)
                || count($targets) > 100) throw new DomainException('Ongeldige verdeelsleutel.');
            $ids = [];
            foreach ($targets as $id) {
                if ((!is_string($id) && !is_int($id)) || !ctype_digit((string)$id) || (int)$id < 1 || isset($ids[(int)$id]))
                    throw new DomainException('Kies unieke geldige doelparagrafen.');
                $ids[(int)$id] = (int)$id;
            }
            $normalizedWeights = [];
            if ($basis === 'manual') foreach ($ids as $id) $normalizedWeights[(string)$id] = self::decimal($weights[$id] ?? '', 'handmatig verdeelgewicht');
            $distribution = ['basis'=>$basis,'targets'=>array_values($ids),'weights'=>$normalizedWeights];
        }
        return ['type'=>$type,'actual_quantity'=>$actual,'vat_percent'=>$vat,
            'reviewed'=>in_array($reviewed,[true,'1',1],true),'distribution'=>$distribution,'print_visibility'=>$visibility];
    }

    public static function project(array $row): array
    {
        $meta = self::metadata($row);
        require_once __DIR__.'/OfficeCalcComponentAdjustments.php';
        OfficeCalcComponentAdjustments::read($row);
        $quantity = self::decimal((string)($row['quantity'] ?? ''), 'contracthoeveelheid');
        $effective = $meta['type'] === 'adjustable' && $meta['actual_quantity'] !== null ? $meta['actual_quantity'] : $quantity;
        $included = !in_array($meta['type'], ['option','note'], true);
        $costs = [];$entered = [];$totals = [];$direct = '0.00000000';$priced = '0.00000000';
        foreach (self::COSTS as $type => $column) {
            $costs[$type] = self::decimal((string)($row[$column] ?? '0'), 'eenheidsprijs');
            $entered[$type] = bcmul($effective, $costs[$type], 8);
            $totals[$type] = $included ? $entered[$type] : '0.00000000';
            $direct = bcadd($direct, $totals[$type], 8);
            $priced = bcadd($priced, $entered[$type], 8);
        }
        return ['rule_type'=>$meta['type'],'rule_label'=>self::LABELS[$meta['type']],
            'contract_quantity'=>$quantity,'actual_quantity'=>$meta['actual_quantity'],'effective_quantity'=>$effective,
            'included'=>$included,'unit_costs'=>$costs,'entered_component_totals'=>$entered,'component_totals'=>$totals,
            'direct_total'=>$direct,'option_total'=>$meta['type']==='option'?$priced:'0.00000000',
            'vat_percent'=>$meta['vat_percent'],'vat_total'=>bcdiv(bcmul($direct,$meta['vat_percent'],10),'100',8),
            'reviewed'=>$meta['reviewed'],'distribution'=>$meta['distribution'],'print_visibility'=>$meta['print_visibility']];
    }

    public static function summarize(array $rows): array
    {
        $buckets = array_fill_keys(self::TYPES, '0.00000000');
        $components = array_fill_keys(array_keys(self::COSTS), '0.00000000');
        $total = '0.00000000';$vat = '0.00000000';$reviewed = 0;
        foreach ($rows as $row) {
            $line = self::project($row);
            $buckets[$line['rule_type']] = bcadd($buckets[$line['rule_type']], $line['rule_type']==='option'?$line['option_total']:$line['direct_total'], 8);
            $total = bcadd($total,$line['direct_total'],8);
            $vat = bcadd($vat,$line['vat_total'],8);
            foreach($line['component_totals'] as $type=>$amount)$components[$type]=bcadd($components[$type],$amount,8);
            if($line['reviewed'])$reviewed++;
        }
        return ['direct_total'=>$total,'options_total'=>$buckets['option'],'including_options'=>bcadd($total,$buckets['option'],8),
            'component_totals'=>$components,'rule_totals'=>$buckets,'vat_total'=>$vat,'reviewed_lines'=>$reviewed,'line_count'=>count($rows)];
    }

    /** Distribution is presentation/allocation evidence; its source cost is never added a second time. */
    public static function allocations(array $rows, array $headings, array $links): array
    {
        $headingIds=[];$nonLeaf=[];
        foreach($headings as $heading){
            $headingIds[(int)$heading['id']]=true;
            if(($heading['parent_heading_id']??null)!==null)$nonLeaf[(int)$heading['parent_heading_id']]=true;
            if(isset($heading['depth']) && (int)$heading['depth']===0)$nonLeaf[(int)$heading['id']]=true;
        }
        $lineHeadings=[];
        foreach($links as $link)$lineHeadings[(int)$link['calculation_line_id']]=(int)$link['heading_id'];
        $basisValues=[];
        foreach($rows as $row){
            $line=self::project($row);$heading=$lineHeadings[(int)$row['id']]??null;
            if($heading===null||!$line['included']||$line['rule_type']==='distributed')continue;
            if(!isset($basisValues[$heading]))$basisValues[$heading]=array_fill_keys(self::BASES,'0.00000000');
            $basisValues[$heading]['direct_cost']=bcadd($basisValues[$heading]['direct_cost'],$line['direct_total'],8);
            $basisValues[$heading]['labour']=bcadd($basisValues[$heading]['labour'],$line['component_totals']['labor'],8);
            $basisValues[$heading]['material']=bcadd($basisValues[$heading]['material'],$line['component_totals']['material'],8);
            $basisValues[$heading]['quantity']=bcadd($basisValues[$heading]['quantity'],$line['effective_quantity'],8);
        }
        $result=[];
        foreach($rows as $row){
            $line=self::project($row);if($line['rule_type']!=='distributed')continue;
            $rule=$line['distribution'];$targets=$rule['targets'];$basis=$rule['basis'];
            if($targets===[])throw new DomainException('Kies ten minste één doelparagraaf voor de verdisconterende regel.');
            $weights=[];$sum='0.00000000';
            foreach($targets as $target){
                if(!isset($headingIds[$target])||isset($nonLeaf[$target]))throw new DomainException('Verdeling vereist eindparagrafen van deze calculatieversie.');
                $weight=$basis==='equal'?'1.00000000':($basis==='manual'?($rule['weights'][$target]??'0'):($basisValues[$target][$basis]??'0'));
                $weights[$target]=$weight;$sum=bcadd($sum,$weight,8);
            }
            if(bccomp($sum,'0',8)<=0)throw new DomainException('De gekozen verdeelsleutel heeft geen positieve grondslag.');
            $allocated='0.00000000';$last=$targets[count($targets)-1];
            foreach($targets as $target){
                $amount=$target===$last?bcsub($line['direct_total'],$allocated,8):bcdiv(bcmul($line['direct_total'],$weights[$target],16),$sum,8);
                $allocated=bcadd($allocated,$amount,8);
                $result[]=['source_line_id'=>(int)$row['id'],'source_code'=>(string)($row['code']??''),'heading_id'=>$target,'basis'=>$basis,'amount'=>$amount];
            }
        }
        return $result;
    }
}
