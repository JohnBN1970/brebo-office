<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Read-only supply planning for ONE verified article/specification/unit and
 * stocking location. Quantity is in integer thousandths, like the existing
 * MaterialProcurementProjection. The caller must supply an authorized, complete,
 * reconciled snapshot; missing stock is not zero.
 *
 * Demand contains released requirements only, netted here against disjoint
 * issued and physically reserved quantities. Incoming rows are CONFIRMED open
 * order-line balances (ordered less received/cancelled), never drafts or receipts
 * already in physical stock. A null demand_id denotes unallocated supply.
 *
 * This projection makes proposals, not reservations, orders or stock movements.
 * A writer must revalidate and reserve under a transaction before acting.
 */
final class MaterialSupplyPlanner
{
    public static function plan(
        array $stock, array $policy, array $demands, array $incoming,
        string $asOf, string $horizon
    ): array {
        self::date($asOf);
        self::date($horizon);
        if ($horizon < $asOf) throw new InvalidArgumentException('Invalid planning horizon.');
        $key = self::identity($stock);
        $physical = self::qty($stock['physical_milli'] ?? null);
        $reserved = self::qty($stock['reserved_milli'] ?? null);
        if ($reserved > $physical) throw new InvalidArgumentException('Reservations exceed physical stock.');
        $free = $physical - $reserved;
        $openingFree = $free;
        $mode = $policy['mode'] ?? null;
        if (!in_array($mode, ['project', 'min_max'], true)) {
            throw new InvalidArgumentException('Unknown replenishment policy.');
        }
        $min = self::qty($policy['min_milli'] ?? null);
        $max = self::qty($policy['max_milli'] ?? null);
        $pack = self::qty($policy['pack_milli'] ?? null);
        $lead = self::qty($policy['lead_days'] ?? null);
        $safety = array_key_exists('safety_days',$policy) ? self::qty($policy['safety_days']) : 0;
        $review = array_key_exists('review_days',$policy) ? self::qty($policy['review_days']) : 0;
        if ($pack === 0 || $min > $max || max($lead,$safety,$review) > 3650
            || ($mode === 'project' && ($min !== 0 || $max !== 0))) {
            throw new InvalidArgumentException('Invalid stock policy or approved order unit.');
        }

        $requirements = [];
        $claimedReservations = 0;
        foreach ($demands as $row) {
            if (!is_array($row) || self::identity($row) !== $key) {
                throw new InvalidArgumentException('Requirement outside article/location scope.');
            }
            $id = self::ref($row['demand_id'] ?? null);
            if (isset($requirements[$id])) throw new InvalidArgumentException('Duplicate requirement.');
            $project = self::qty($row['project_id'] ?? null);
            $need = self::date($row['needed_on'] ?? null);
            $quantity = self::qty($row['quantity_milli'] ?? null);
            $issued = self::qty($row['issued_milli'] ?? null);
            $held = self::qty($row['reserved_milli'] ?? null);
            if ($project === 0 || $need > $horizon || $issued > $quantity
                || $held > $quantity - $issued) {
                throw new InvalidArgumentException('Invalid requirement balance or scope.');
            }
            $claimedReservations = self::add($claimedReservations, $held);
            $requirements[$id] = [
                'demand_id'=>$id, 'project_id'=>$project, 'needed_on'=>$need,
                'quantity_milli'=>$quantity, 'issued_milli'=>$issued,
                'reserved_milli'=>$held, 'uncovered_milli'=>$quantity - $issued - $held,
                'new_reservation_milli'=>0, 'incoming_milli'=>0,
                'incoming_at_risk_milli'=>0, 'incoming_allocations'=>[],
                'delivery_by'=>self::orderBy($need,$safety), 'incoming_buffer_at_risk_milli'=>0,
                'purchase_shortage_milli'=>0, 'order_by'=>null, 'review_by'=>null,
                'order_late'=>false, 'review_due'=>false, 'need_overdue'=>$need < $asOf,
            ];
        }
        if ($claimedReservations > $reserved) {
            throw new InvalidArgumentException('Requirement reservations exceed reconciled reservations.');
        }
        uasort($requirements, static fn(array $a, array $b): int =>
            [$a['needed_on'], $a['demand_id']] <=> [$b['needed_on'], $b['demand_id']]);

        $supply = [];
        foreach ($incoming as $row) {
            if (!is_array($row) || self::identity($row) !== $key
                || ($row['state'] ?? null) !== 'issued'
                || !array_key_exists('demand_id', $row)
                || !array_key_exists('expected_on', $row)) {
                throw new InvalidArgumentException('Incoming must be an issued open balance in scope.');
            }
            $id = self::ref($row['order_line_ref'] ?? null);
            if (isset($supply[$id])) throw new InvalidArgumentException('Duplicate incoming order line.');
            $assigned = $row['demand_id'] === null ? null : self::ref($row['demand_id']);
            if ($assigned !== null && !isset($requirements[$assigned])) {
                throw new InvalidArgumentException('Assigned incoming outside requirement scope.');
            }
            $date = $row['expected_on'] === null ? null : self::date($row['expected_on']);
            $quantity = self::qty($row['open_milli'] ?? null);
            if ($quantity === 0) throw new InvalidArgumentException('Empty incoming balance.');
            $supply[$id] = [
                'order_line_ref'=>$id, 'demand_id'=>$assigned, 'expected_on'=>$date,
                'remaining_milli'=>$quantity,
            ];
        }
        // Confirmed dates first, overdue/unconfirmed dates last. Never pretend
        // an overdue expected arrival has already been received into stock.
        uasort($supply, static function(array $a, array $b) use ($asOf): int {
            $rank = static fn(array $s): array => [
                $s['expected_on'] === null || $s['expected_on'] < $asOf ? 1 : 0,
                $s['expected_on'] ?? '9999-12-31', $s['order_line_ref'],
            ];
            return $rank($a) <=> $rank($b);
        });

        $shortage = 0;
        $reserveProposal = 0;
        $risk = 0;
        $earliestPurchaseNeed = null;
        foreach ($requirements as $id => &$demand) {
            // Existing project-specific commitments must not be purchased again,
            // even if late: surface a delivery issue for human resolution.
            foreach ($supply as &$order) {
                if ($order['demand_id'] === $demand['demand_id']) {
                    self::allocate($demand, $order, $asOf);
                }
            }
            unset($order);
            $reserve = min($free, $demand['uncovered_milli']);
            $free -= $reserve;
            $demand['uncovered_milli'] -= $reserve;
            $demand['new_reservation_milli'] = $reserve;
            $reserveProposal = self::add($reserveProposal, $reserve);
            // Share only unallocated incoming. A late supply may cover quantity
            // but not the required date; do not silently create a duplicate order.
            foreach ($supply as &$order) {
                if ($order['demand_id'] === null) {
                    self::allocate($demand, $order, $asOf);
                }
            }
            unset($order);
            $demand['purchase_shortage_milli'] = $demand['uncovered_milli'];
            $shortage = self::add($shortage, $demand['purchase_shortage_milli']);
            $risk = self::add($risk, $demand['incoming_at_risk_milli']);
            if ($demand['purchase_shortage_milli'] > 0) {
                $demand['order_by'] = self::orderBy($demand['delivery_by'], $lead);
                $demand['review_by'] = self::orderBy($demand['order_by'],$review);
                $demand['order_late'] = $demand['order_by'] < $asOf;
                $demand['review_due'] = $demand['review_by'] <= $asOf;
                $earliestPurchaseNeed = $earliestPurchaseNeed === null
                    ? $demand['needed_on'] : min($earliestPurchaseNeed, $demand['needed_on']);
            }
        }
        unset($demand);

        $position = $free;
        $byHorizon = $free;
        $dedicatedSurplus = 0;
        foreach ($supply as $order) {
            if ($order['demand_id'] !== null) {
                // A project-specific package surplus is not free company stock
                // until an explicit reviewed release/return has occurred.
                $dedicatedSurplus = self::add($dedicatedSurplus, $order['remaining_milli']);
                continue;
            }
            $position = self::add($position, $order['remaining_milli']);
            if ($order['expected_on'] !== null && $order['expected_on'] >= $asOf
                && $order['expected_on'] <= $horizon) {
                $byHorizon = self::add($byHorizon, $order['remaining_milli']);
            }
        }
        // Top-down replenishment uses the residual stock position AFTER all
        // bottom-up allocations. Committed general supply is included once,
        // even when late; a low date-specific position is a separate warning.
        $replenish = $mode === 'min_max' && $position < $min ? $max - $position : 0;
        // Time-phase only the unallocated physical balance and *remaining*
        // general incoming supply. Demand already covered by its own order or
        // held stock is not deducted again. Future allocations are forecasts,
        // not present-day stock movements. Unknown/late incoming remains an
        // overall commitment, but never a dated stock arrival.
        $dated = [$asOf=>['incoming'=>0,'demand'=>0]];
        foreach($requirements as $demand){
            if($demand['new_reservation_milli']===0)continue;
            $date=max($asOf,$demand['delivery_by']);
            $dated[$date]??=['incoming'=>0,'demand'=>0];
            $dated[$date]['demand']=self::add($dated[$date]['demand'],$demand['new_reservation_milli']);
        }
        foreach($supply as $order){
            $date=$order['expected_on'];
            if($order['demand_id']!==null||$order['remaining_milli']===0||$date===null||$date<$asOf||$date>$horizon)continue;
            $dated[$date]??=['incoming'=>0,'demand'=>0];
            $dated[$date]['incoming']=self::add($dated[$date]['incoming'],$order['remaining_milli']);
        }
        ksort($dated,SORT_STRING);
        $balance=$openingFree;
        $firstPressure=$mode==='min_max'&&$balance<$min?$asOf:null;
        $continuousPressure=$firstPressure;
        $timeline=[];
        foreach($dated as $date=>$events){
            // Day-bucket forecast: known arrivals credited on their day.
            // Avoid arithmetic overflow and refuse an inconsistent projection.
            $balance=self::add($balance,$events['incoming']);
            if($events['demand']>$balance)throw new InvalidArgumentException('Dated physical allocation exceeds stock.');
            $balance-=$events['demand'];
            $below=$mode==='min_max'&&$balance<$min;
            if($below&&$firstPressure===null)$firstPressure=$date;
            if($below){$continuousPressure??=$date;}else{$continuousPressure=null;}
            $timeline[]=['on'=>$date,'incoming_milli'=>$events['incoming'],'planned_allocation_milli'=>$events['demand'],
                'projected_free_milli'=>$balance,'below_minimum'=>$below];
        }
        $replenishNeed=$replenish>0?($continuousPressure??$horizon):null;
        $replenishDelivery=$replenishNeed===null?null:self::orderBy($replenishNeed,$safety);
        $replenishBy=$replenishDelivery===null?null:self::orderBy($replenishDelivery,$lead);
        $replenishReview=$replenishBy===null?null:self::orderBy($replenishBy,$review);
        $net = self::add($shortage, $replenish);
        $remainder = $net % $pack;
        $surplus = $remainder === 0 ? 0 : $pack - $remainder;
        $rounded = self::add($net, $surplus);

        return [
            'mode'=>$mode, 'as_of'=>$asOf, 'horizon'=>$horizon,
            'physical_milli'=>$physical, 'reserved_milli'=>$reserved,
            'opening_free_milli'=>$openingFree, 'new_reservation_milli'=>$reserveProposal,
            'unallocated_physical_milli'=>$free,
            'project_shortage_milli'=>$shortage, 'incoming_at_risk_milli'=>$risk,
            'free_position_milli'=>$position, 'free_by_horizon_milli'=>$byHorizon,
            'dedicated_surplus_milli'=>$dedicatedSurplus,
            'min_max_replenishment_milli'=>$replenish,
            'low_stock_by_horizon'=>$mode === 'min_max' && $byHorizon < $min,
            'first_minimum_pressure_on'=>$firstPressure,'persistent_minimum_pressure_on'=>$continuousPressure,'dated_free_stock'=>$timeline,
            'replenishment_needed_on'=>$replenishNeed,'replenishment_delivery_by'=>$replenishDelivery,
            'replenishment_review_by'=>$replenishReview,'replenishment_review_due'=>$replenishReview!==null&&$replenishReview<=$asOf,
            'replenishment_order_by'=>$replenishBy,
            'lead_days'=>$lead,'safety_days'=>$safety,'review_days'=>$review,'calendar'=>'calendar_days',
            'timing_policy_explicit'=>array_key_exists('safety_days',$policy)&&array_key_exists('review_days',$policy),
            'replenishment_order_late'=>$replenishBy !== null && $replenishBy < $asOf,
            'earliest_project_purchase_need'=>$earliestPurchaseNeed,
            'net_purchase_proposal_milli'=>$net,
            // Combined rounding for this ONE location/approved ordering unit;
            // this is not supplier selection, issue or a persisted order.
            'pack_rounded_proposal_milli'=>$rounded,
            'rounding_surplus_milli'=>$surplus,
            'requirements'=>array_values($requirements),
            'remaining_incoming'=>array_values($supply),
        ];
    }

    private static function allocate(array &$demand, array &$order, string $asOf): void
    {
        $qty = min($demand['uncovered_milli'], $order['remaining_milli']);
        if ($qty === 0) return;
        $demand['uncovered_milli'] -= $qty;
        $order['remaining_milli'] -= $qty;
        $demand['incoming_milli'] = self::add($demand['incoming_milli'], $qty);
        $date = $order['expected_on'];
        $atRisk = $date === null || $date < $asOf || $date > $demand['needed_on'];
        $bufferRisk = $date === null || $date < $asOf || $date > $demand['delivery_by'];
        if($bufferRisk)$demand['incoming_buffer_at_risk_milli']=self::add($demand['incoming_buffer_at_risk_milli'],$qty);
        if ($atRisk) {
            $demand['incoming_at_risk_milli'] = self::add($demand['incoming_at_risk_milli'], $qty);
        }
        $demand['incoming_allocations'][] = [
            'order_line_ref'=>$order['order_line_ref'], 'quantity_milli'=>$qty,
            'expected_on'=>$date, 'at_risk'=>$atRisk,'buffer_at_risk'=>$bufferRisk,
        ];
    }

    private static function identity(array $row): string
    {
        foreach (['article_code','specification','unit','location_id'] as $field) {
            if (!is_string($row[$field] ?? null) || trim($row[$field]) === '') {
                throw new InvalidArgumentException('Missing verified stock identity.');
            }
        }
        return json_encode([
            strtoupper(trim($row['article_code'])), trim($row['specification']),
            trim($row['unit']), trim($row['location_id']),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function qty(mixed $value): int
    {
        if (!is_int($value) || $value < 0) throw new InvalidArgumentException('Unknown or invalid quantity.');
        return $value;
    }

    private static function add(int $a, int $b): int
    {
        if ($b > PHP_INT_MAX - $a) throw new InvalidArgumentException('Quantity overflow.');
        return $a + $b;
    }

    private static function ref(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || trim($value) !== $value) {
            throw new InvalidArgumentException('Missing or invalid source reference.');
        }
        return $value;
    }

    private static function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new InvalidArgumentException('Unknown or invalid planning date.');
        }
        return $value;
    }

    private static function orderBy(string $neededOn, int $days): string
    {
        // Calendar days until a supplier-specific working-day calendar is available.
        return self::date((new DateTimeImmutable($neededOn))->modify('-'.$days.' days')->format('Y-m-d'));
    }
}
