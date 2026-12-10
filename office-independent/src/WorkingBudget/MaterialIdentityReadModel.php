<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;
use PDO;
use RuntimeException;

/** Read-only, fail-closed article identity lookup for a verified baseline. */
final class MaterialIdentityReadModel
{
    public function __construct(private readonly PDO $db) {}

    public function forBaseline(int $baselineId): array
    {
        if ($baselineId < 1) throw new \InvalidArgumentException('Invalid baseline.');
        require_once __DIR__.'/LockedBaselineExecutionReader.php';
        $decimals=LockedBaselineExecutionReader::columns($this->db,'office_calc_work_budget_lines',['quantity_decimal']);
        $query = $this->db->prepare(
            'SELECT l.source_line_id, l.activity_ref, l.budget_cents, l.quantity,'.($decimals?'l.quantity_decimal,':'').'
                    m.article_code, m.specification, m.unit, m.building_id, m.zone_id
             FROM office_calc_work_budget_lines l
             LEFT JOIN office_work_budget_material_identity m ON m.baseline_line_id = l.id
             WHERE l.baseline_id = :baseline AND l.cost_type = :material
             ORDER BY l.id'
        );
        $query->execute(['baseline'=>$baselineId, 'material'=>'material']);
        $items = [];$unrepresentable=[];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $quantity = (string)($row['quantity_decimal']??$row['quantity']);
            $amount = (string)$row['budget_cents'];
            foreach ([$amount] as $raw) {
                if (!preg_match('/^(0|[1-9][0-9]*)$/D', $raw)
                    || filter_var($raw, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]) === false) {
                    throw new RuntimeException('Invalid material quantity or amount.');
                }
            }
            $milli=self::exactMilli($quantity);
            if ($milli===null) {
                $unrepresentable[]=['reason'=>'quantity_precision_not_supported','allocation'=>[
                    'source_line_id'=>(string)$row['source_line_id'],'activity_ref'=>$row['activity_ref'],
                    'building_id'=>$row['building_id']===null?null:(int)$row['building_id'],
                    'zone_id'=>$row['zone_id']===null?null:(int)$row['zone_id'],
                    'quantity_decimal'=>$quantity,'quantity_milli'=>null,'budget_cents'=>(int)$amount]];
                continue;
            }
            $items[] = [
                'source_line_id'=>(string)$row['source_line_id'],
                'activity_ref'=>$row['activity_ref'],
                'article_code'=>$row['article_code'],
                'specification'=>$row['specification'],
                'unit'=>$row['unit'],
                'building_id'=>$row['building_id'] === null ? null : (int)$row['building_id'],
                'zone_id'=>$row['zone_id'] === null ? null : (int)$row['zone_id'],
                'quantity_milli'=>$milli,
                'budget_cents'=>(int)$amount,
            ];
        }
        require_once __DIR__ . '/MaterialConsolidation.php';
        $result=MaterialConsolidation::group($items);
        $result['unmatched']=array_merge($result['unmatched'],$unrepresentable);
        return $result;
    }

    /** Existing order/receipt models use thousandths. A fourth decimal is never rounded away. */
    public static function exactMilli(string $quantity): ?int
    {
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,4}))?$/D',$quantity,$match)) throw new RuntimeException('Invalid material quantity.');
        $whole=filter_var($match[1],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if (!is_int($whole)||$whole>intdiv(PHP_INT_MAX,1000)) throw new RuntimeException('Material quantity overflow.');
        $fraction=str_pad($match[2]??'',4,'0');
        if ($fraction[3]!=='0') return null;
        $milli=$whole*1000;$remainder=(int)substr($fraction,0,3);
        if ($remainder>PHP_INT_MAX-$milli) throw new RuntimeException('Material quantity overflow.');
        return $milli+$remainder;
    }
}
