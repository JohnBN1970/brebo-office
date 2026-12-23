<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

/**
 * Shared tail-cost kernel, moved from RecipeTailCostPreview without a second
 * calculation implementation. Amounts are cents; percentages are basis points.
 */
final class OfficeCalcCommercialCalculator
{
    private static function add(int $left, int $right): int
    {
        if (($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new \InvalidArgumentException('Commercial amount exceeds the supported range.');
        }
        return $left + $right;
    }

    private static function percent(int $cents, int $basisPoints): int
    {
        if ($cents < 0 || $basisPoints < 0 || $basisPoints > 10000
            || ($basisPoints > 0 && $cents > intdiv(PHP_INT_MAX - 5000, $basisPoints))) {
            throw new \InvalidArgumentException('Invalid amount or percentage.');
        }
        return intdiv($cents * $basisPoints + 5000, 10000);
    }

    /** Ordered native tail preview over exact canonical cost components.
     * Each row changes the running sale once, or records a non-additive
     * subtotal/note. No legacy AK/risk/profit or margin is added implicitly.
     * Storage, authorization and quotation snapshot activation are separate.
     */
    public function calculateOrderedTail(array $components, array $rules): array
    {
        $costKinds=['labor','material','equipment','subcontract','other'];
        if(count($components)!==count($costKinds)||!array_is_list($rules)||count($rules)>250)
            throw new \InvalidArgumentException('Ongeldige staartopbouw.');
        $direct=0;
        foreach($costKinds as $kind){
            $amount=$components[$kind]??null;
            if(!is_int($amount)||$amount<0)throw new \InvalidArgumentException('Ongeldige kostensoort.');
            $direct=self::add($direct,$amount);
        }
        $running=$direct;$seen=[];$checkpoints=[];$rows=[];
        foreach($rules as $rule){
            if(!is_array($rule))throw new \InvalidArgumentException('Ongeldige staartregel.');
            $id=$rule['id']??null;$type=$rule['type']??null;$label=$rule['label']??null;
            if(!is_string($id)||!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,39}$/D',$id)||isset($seen[$id])
                ||!is_string($label)||trim($label)===''||strlen($label)>400
                ||!in_array($type,['percentage','fixed','subtotal','note'],true))
                throw new \InvalidArgumentException('Ongeldige of dubbele staartregel.');
            $seen[$id]=true;
            $allowed=['id','type','label'];
            $basis=null;$delta=0;
            if($type==='percentage'){
                $allowed=array_merge($allowed,['basis','basis_points']);
                $rate=$rule['basis_points']??null;
                if(!is_int($rate)||$rate < -10000||$rate > 10000)
                    throw new \InvalidArgumentException('Ongeldig opslagpercentage.');
                if(!is_string($rule['basis']??null))throw new \InvalidArgumentException('Onbekende grondslag.');
                switch($rule['basis']??null){
                    case 'direct':
                        $basis=$direct;break;
                    case 'running':
                        $basis=$running;break;
                    case 'components':
                        $allowed[]='components';
                        $selected=$rule['components']??null;
                        if(!is_array($selected)||!array_is_list($selected)||$selected===[])
                            throw new \InvalidArgumentException('Kies minstens één kostensoort.');
                        $basis=0;$used=[];
                        foreach($selected as $kind){
                            if(!is_string($kind)||!in_array($kind,$costKinds,true)||isset($used[$kind]))
                                throw new \InvalidArgumentException('Ongeldige of dubbele grondslag.');
                            $used[$kind]=true;$basis=self::add($basis,$components[$kind]);
                        }
                        break;
                    case 'subtotal':
                        $allowed[]='subtotal_id';
                        $ref=$rule['subtotal_id']??null;
                        if(!is_string($ref)||!isset($checkpoints[$ref]))
                            throw new \InvalidArgumentException('Kies een eerder subtotaal.');
                        $basis=$checkpoints[$ref];break;
                    default:
                        throw new \InvalidArgumentException('Onbekende grondslag.');
                }
                $delta=self::percent($basis,abs($rate))*($rate<0?-1:1);
            }elseif($type==='fixed'){
                $allowed[]='amount_cents';$delta=$rule['amount_cents']??null;
                if(!is_int($delta))throw new \InvalidArgumentException('Ongeldig vast bedrag.');
            }
            if(array_diff(array_keys($rule),$allowed)!==[])
                throw new \InvalidArgumentException('Onbekende velden in staartregel.');
            $running=self::add($running,$delta);
            if($running<0)throw new \InvalidArgumentException('Verkoopwaarde mag niet negatief worden.');
            if($type==='subtotal')$checkpoints[$id]=$running;
            $rows[]=['rule'=>$rule,'basis_cents'=>$basis,'delta_cents'=>$delta,'running_cents'=>$running];
        }
        return ['components'=>$components,'direct_cents'=>$direct,'rows'=>$rows,'sale_cents'=>$running];
    }

    public function calculate(array $defaults, array $recipes, int $adjustmentCents = 0, string $method = 'tail_costs', int $marginBasisPoints = 0): array
    {
        foreach (['ak', 'risk', 'profit'] as $key) {
            if (!isset($defaults[$key]) || !is_int($defaults[$key]) || $defaults[$key] < 0 || $defaults[$key] > 10000) {
                throw new \InvalidArgumentException('Invalid default percentage: ' . $key);
            }
        }
        if (!in_array($method, ['tail_costs', 'single_margin'], true)
            || $marginBasisPoints < 0 || $marginBasisPoints > 10000) {
            throw new \InvalidArgumentException('Ongeldige commerciële prijsopbouw.');
        }
        $rows = [];
        $totals = ['direct_cents' => 0, 'ak_cents' => 0, 'risk_cents' => 0, 'profit_cents' => 0, 'sale_cents' => 0];
        if ($method === 'single_margin') $totals['margin_cents'] = 0;
        foreach ($recipes as $recipe) {
            $id = (string) ($recipe['id'] ?? '');
            $direct = $recipe['direct_cents'] ?? null;
            if ($id === '' || isset($rows[$id]) || !is_int($direct) || $direct < 0) {
                throw new \InvalidArgumentException('Invalid or duplicate recipe.');
            }
            if ($method === 'single_margin') {
                // In the existing BREBO model a single margin is a single
                // cost-based commercial markup, not gross margin / revenue.
                // Never stack it with AK, risk or profit from the tail model.
                $override = $recipe['overrides']['margin'] ?? null;
                if ($override !== null && (!is_int($override) || $override < 0 || $override > 10000)) {
                    throw new \InvalidArgumentException('Ongeldige marge-afwijking.');
                }
                $rate = $override ?? $marginBasisPoints;
                $margin = self::percent($direct, $rate);
                $row = ['direct_cents'=>$direct, 'ak_cents'=>0, 'risk_cents'=>0,
                    'profit_cents'=>0, 'margin_cents'=>$margin,
                    'sale_cents'=>self::add($direct,$margin),
                    'rates_basis_points'=>['margin'=>$rate],
                    'overrides'=>['margin'=>$override]];
                $rows[$id] = $row;
                foreach ($totals as $key => $_) $totals[$key] = self::add($totals[$key], $row[$key]);
                continue;
            }
            $rates = [];
            foreach (['ak', 'risk', 'profit'] as $key) {
                $override = $recipe['overrides'][$key] ?? null;
                if ($override !== null && (!is_int($override) || $override < 0 || $override > 10000)) {
                    throw new \InvalidArgumentException('Invalid recipe override.');
                }
                $rates[$key] = $override ?? $defaults[$key];
            }
            // Round each layer half up: AK on direct, risk on direct + AK,
            // profit on direct + AK + risk. Never apply another central layer.
            $ak = self::percent($direct, $rates['ak']);
            $afterAk = self::add($direct, $ak);
            $risk = self::percent($afterAk, $rates['risk']);
            $afterRisk = self::add($afterAk, $risk);
            $profit = self::percent($afterRisk, $rates['profit']);
            $row = ['direct_cents' => $direct, 'ak_cents' => $ak, 'risk_cents' => $risk,
                'profit_cents' => $profit, 'sale_cents' => self::add($afterRisk, $profit),
                'rates_basis_points' => $rates, 'overrides' => $recipe['overrides'] ?? []];
            $rows[$id] = $row;
            foreach ($totals as $key => $_) $totals[$key] = self::add($totals[$key], $row[$key]);
        }
        $totals['commercial_adjustment_cents'] = $adjustmentCents;
        $totals['sale_cents'] = self::add($totals['sale_cents'], $adjustmentCents);
        return ['recipes' => $rows, 'totals' => $totals];
    }
}
