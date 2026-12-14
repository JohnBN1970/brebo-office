<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;
use PDO;
use DomainException;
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
        $execution=self::executionForBaseline($this->db,$baselineId);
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
            $basis=self::physicalBasis($row,$execution,$row['unit']);
            $quantity=$basis['quantity_decimal'];
            $amount = (string)$row['budget_cents'];
            foreach ([$amount] as $raw) {
                if (!preg_match('/^(0|[1-9][0-9]*)$/D', $raw)
                    || filter_var($raw, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]) === false) {
                    throw new RuntimeException('Invalid material quantity or amount.');
                }
            }
            $milli=$basis['quantity_milli'];
            if ($milli===null) {
                $unrepresentable[]=['reason'=>$basis['reason'],'allocation'=>[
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

    /** Resolve all material references through the existing accepted quotation
     * verifier, never from mutable Calc rows or a client-supplied quantity.
     * Null means the historical baseline has no execution snapshot.
     * Callers already own project access and any required transaction locks. */
    public static function executionForBaseline(PDO $db,int $baselineId,?int $projectId=null):?array
    {
        require_once __DIR__.'/LockedBaselineExecutionReader.php';
        if($baselineId<1||($projectId!==null&&$projectId<1))throw new DomainException('Invalid material baseline.');
        $fields=['crm_opportunity_id','accepted_revision','calculation_id'];
        if(!LockedBaselineExecutionReader::columns($db,'office_calc_crm_acceptance_transfers',$fields)){
            // Preserve old installations, but never downgrade a partially
            // available accepted quotation reference into a legacy quantity.
            if(LockedBaselineExecutionReader::columns($db,'office_calc_crm_acceptance_transfers',['accepted_revision']))
                throw new DomainException('Accepted material source schema is incomplete.');
            return null;
        }
        $q=$db->prepare('SELECT t.office_project_id FROM office_calc_work_budget_baselines b
            JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            WHERE b.id=? AND b.locked_at IS NOT NULL');
        $q->execute([$baselineId]);$projects=$q->fetchAll(PDO::FETCH_COLUMN);
        if(count($projects)!==1||(int)$projects[0]<1||($projectId!==null&&(int)$projects[0]!==$projectId))
            throw new DomainException('Verified locked project material baseline unavailable.');
        $decimalFields=['quantity_decimal','unit_cost_decimal','budget_decimal'];
        $decimals=LockedBaselineExecutionReader::columns($db,'office_calc_work_budget_lines',$decimalFields);
        $q=$db->prepare('SELECT source_line_id,cost_type,budget_cents'.($decimals?',quantity_decimal,unit_cost_decimal,budget_decimal':'').
            ' FROM office_calc_work_budget_lines WHERE baseline_id=? ORDER BY id');
        $q->execute([$baselineId]);
        $snapshot=(new LockedBaselineExecutionReader($db))->forBaseline((int)$projects[0],$baselineId,$q->fetchAll(PDO::FETCH_ASSOC));
        if($snapshot===null)return null;
        $rows=\Brebo\Office\Calculation\OfficeCalcExecutionSnapshot::rowsById($snapshot);
        $sources=[];
        foreach($snapshot['financial_line_sources'] as $line=>$id){
            if(!isset($rows[$id]))throw new DomainException('Accepted material source missing.');
            $sources[$line]=$rows[$id];
        }
        return $sources;
    }

    /** Single quantity contract for procurement, material planning and stock.
     * Historical rows retain their existing unit/quantity contract. For a
     * verified execution snapshot, missing or incompatible physical evidence
     * is NOT a reason to fall back to the financial activity quantity. */
    public static function physicalBasis(array $line,?array $execution,mixed $identityUnit):array
    {
        $quantity=(string)($line['quantity_decimal']??$line['quantity']);
        if($execution!==null){
            $source=$execution[(string)($line['source_line_id']??'')]??null;
            if(!is_array($source)||!($source['included']??false)||!in_array('material',$source['cost_types']??[],true))
                throw new DomainException('Accepted material execution reference missing.');
            $quantity=$source['physical_quantity']??null;
            if($quantity===null)return ['quantity_decimal'=>null,'quantity_milli'=>null,'reason'=>'physical_quantity_unknown'];
            if(!is_string($identityUnit)||trim($identityUnit)==='')
                return ['quantity_decimal'=>$quantity,'quantity_milli'=>null,'reason'=>'identity_incomplete'];
            if(trim($identityUnit)!==($source['unit']??null))
                return ['quantity_decimal'=>$quantity,'quantity_milli'=>null,'reason'=>'physical_unit_mismatch'];
        }
        $milli=self::exactMilli($quantity);
        return ['quantity_decimal'=>$quantity,'quantity_milli'=>$milli,
            'reason'=>$milli===null?'quantity_precision_not_supported':null];
    }

    /** Verify a new draft/issue against the physical unit. Do not cap an
     * explicitly reviewed purchase at consumption: package surplus is valid.
     * No reinterpretation of historical orders or existing receipt quantities. */
    public static function requirePhysical(array $line,?array $execution,mixed $identityUnit):void
    {
        if($execution===null)return;
        $basis=self::physicalBasis($line,$execution,$identityUnit);
        if($basis['quantity_milli']===null||$basis['quantity_milli']<=0)
            throw new DomainException('Exact accepted physical material and matching unit required.');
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
