<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/LockedBaselineLines.php';
require_once __DIR__.'/MaterialIdentityReadModel.php';
require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';

/**
 * Explicit project disposition of received material in the existing procurement
 * chain. Append-only evidence; correction reverses exactly one prior event.
 * Never equates deliveries with use, changes budget, credits a supplier,
 * writes inventory balances or posts costs. Quantity uses the receipt's unit.
 */
final class ProjectMaterialMovements
{
    public function __construct(private readonly PDO $db){}

    public static function enabled():bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_WORK_BUDGET_PANEL_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_MATERIAL_PROCUREMENT_PANEL_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_MATERIAL_MOVEMENTS_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_MATERIAL_MOVEMENTS_SCHEMA_VERIFIED')==='enabled';
    }

    private function authorize(int $actor,int $project,bool $write):void
    {
        $access=new \Brebo\Office\Project\OfficeNativeProjectAccess($this->db);
        if(!self::enabled()||min($actor,$project)<1
            ||!(new \Brebo\Office\Finance\OfficeFinanceAccess($this->db,(string)$actor))->allows()
            ||($write?!$access->canManage($actor,$project):!$access->canRead($actor,$project)))
            throw new DomainException('material_movement_access_denied');
    }

    private function lock():string{return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';}

    private static function integer(mixed $value,bool $positive=false):int
    {
        if(!is_int($value)&&!is_string($value))throw new DomainException('material_movement_invalid_number');
        if(!preg_match('/^(0|[1-9][0-9]*)$/D',(string)$value)
            ||($n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$positive?1:0]]))===false)
            throw new DomainException('material_movement_invalid_number');
        return $n;
    }

    private static function add(int $a,int $b):int
    {
        if($a>PHP_INT_MAX-$b)throw new DomainException('material_movement_overflow');
        return $a+$b;
    }

    public static function quantity(string $value):int
    {
        $value=str_replace(',','.',trim($value));
        if(!preg_match('/^(0|[1-9][0-9]{0,11})(?:\.[0-9]{1,3})?$/D',$value))
            throw new DomainException('material_movement_invalid_quantity');
        $q=MaterialIdentityReadModel::exactMilli($value);
        if($q===null||$q<1)throw new DomainException('material_movement_invalid_quantity');
        return $q;
    }

    private function sources(int $project,?int $receipt=null,bool $lock=false):array
    {
        $sql="SELECT r.id AS receipt_id,r.order_line_id,r.quantity_milli AS received_milli,r.received_at,
            r.building_id,r.zone_id,l.quantity_milli AS ordered_milli,b.id AS baseline_line_id,
            b.source_line_id,bl.id AS baseline_id,m.id AS material_id,m.article_code,m.specification,m.unit,
            m.building_id AS allocated_building,m.zone_id AS allocated_zone
            FROM office_work_budget_receipts r
            JOIN office_work_budget_purchase_order_lines l ON l.id=r.order_line_id
            JOIN office_work_budget_purchase_orders o ON o.id=l.order_id
            JOIN office_calc_work_budget_lines b ON b.id=l.baseline_line_id
            JOIN office_calc_work_budget_baselines bl ON bl.id=b.baseline_id
            JOIN office_calc_crm_acceptance_transfers t ON t.id=bl.acceptance_transfer_id
            JOIN office_work_budget_material_identity m ON m.baseline_line_id=b.id
            WHERE o.project_id=? AND t.office_project_id=? AND o.status='issued'
              AND bl.locked_at IS NOT NULL AND b.cost_type='material'";
        $params=[$project,$project];
        if($receipt!==null){$sql.=' AND r.id=?';$params[]=$receipt;}
        $sql.=' ORDER BY r.id LIMIT 1001'.($lock?$this->lock():'');
        $q=$this->db->prepare($sql);$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1000)throw new DomainException('material_movement_scope_too_large');
        foreach($rows as &$row){
            foreach(['receipt_id','order_line_id','received_milli','ordered_milli','baseline_line_id','baseline_id','material_id'] as $field)
                $row[$field]=self::integer($row[$field],true);
            foreach(['building_id','zone_id','allocated_building','allocated_zone'] as $field)
                $row[$field]=$row[$field]===null?null:self::integer($row[$field],true);
            foreach(['source_line_id','article_code','specification','unit','received_at'] as $field){
                if(!is_scalar($row[$field])||trim((string)$row[$field])==='')throw new DomainException('material_movement_source_invalid');
                $row[$field]=(string)$row[$field];
            }
            // Respect the original allocation and the exact receipt scope;
            // this first contract does not redistribute materials to zones.
            if($row['received_milli']>$row['ordered_milli']
                ||($row['allocated_building']!==null&&$row['building_id']!==$row['allocated_building'])
                ||($row['allocated_zone']!==null&&$row['zone_id']!==$row['allocated_zone'])
                ||($row['zone_id']!==null&&($row['building_id']===null||$row['zone_id']!==$row['allocated_zone'])))
                throw new DomainException('material_movement_source_scope_invalid');
            if($row['building_id']!==null){
                $b=$this->db->prepare('SELECT 1 FROM office_project_buildings WHERE project_id=? AND building_id=? LIMIT 1');
                $b->execute([$project,$row['building_id']]);
                if($b->fetchColumn()===false)throw new DomainException('material_movement_source_scope_invalid');
            }
            // Check existing delivery ledger even if the order was created by
            // an older service. Never allow more dispositions than deliveries.
            $sum=$this->db->prepare('SELECT quantity_milli FROM office_work_budget_receipts WHERE order_line_id=?'.($lock?$this->lock():''));
            $sum->execute([$row['order_line_id']]);$total=0;
            foreach($sum->fetchAll(PDO::FETCH_COLUMN) as $qty)$total=self::add($total,self::integer($qty,true));
            if($total>$row['ordered_milli'])throw new DomainException('material_movement_source_invalid');
            $row['source_sha256']=hash('sha256',json_encode([$project,$row],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        }
        unset($row);return $rows;
    }

    private function state(array $source,bool $lock=false):array
    {
        $q=$this->db->prepare('SELECT id,request_key,source_sha256,kind,quantity_milli,reverses_id,note,created_by,recorded_at
            FROM office_work_budget_material_movements WHERE receipt_id=? ORDER BY id LIMIT 1001'.($lock?$this->lock():''));
        $q->execute([$source['receipt_id']]);$events=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($events)>1000)throw new DomainException('material_movement_history_too_large');
        $active=[];$consumed=0;$returned=0;$consumeCount=0;$returnCount=0;
        foreach($events as &$event){
            $event['id']=self::integer($event['id'],true);
            $event['quantity_milli']=self::integer($event['quantity_milli'],true);
            $event['created_by']=self::integer($event['created_by'],true);
            $event['reverses_id']=$event['reverses_id']===null?null:self::integer($event['reverses_id'],true);
            if(!is_string($event['source_sha256'])||!hash_equals($source['source_sha256'],$event['source_sha256']))
                throw new DomainException('material_movement_source_changed');
            $kind=$event['kind'];$n=$event['quantity_milli'];
            if($kind==='reverse'){
                $target=$active[$event['reverses_id']]??null;
                if($target===null||$target['quantity_milli']!==$n)throw new DomainException('material_movement_invalid_reversal');
                if($target['kind']==='consume'){$consumed-=$n;$consumeCount--;}else{$returned-=$n;$returnCount--;}
                unset($active[$event['reverses_id']]);
            }elseif(in_array($kind,['consume','return'],true)&&$event['reverses_id']===null){
                if($kind==='consume'){$consumed=self::add($consumed,$n);$consumeCount++;}
                else{$returned=self::add($returned,$n);$returnCount++;}
                $active[$event['id']]=$event;
            }else throw new DomainException('material_movement_invalid_event');
            if($consumed<0||$returned<0||self::add($consumed,$returned)>$source['received_milli'])
                throw new DomainException('material_movement_over_receipt');
        }
        unset($event);
        return ['consumed_milli'=>$consumeCount>0?$consumed:null,'returned_milli'=>$returnCount>0?$returned:null,
            'unaccounted_milli'=>$source['received_milli']-$consumed-$returned,
            'active'=>$active,'events'=>$events];
    }

    public function forProject(int $actor,int $project):array
    {
        $this->authorize($actor,$project,false);
        $baseline=(new LockedBaselineLines($this->db))->forProject($project);
        $budgetRows=[];
        foreach($baseline['lines']??[] as $line)$budgetRows[$line['code']]=$line;
        $sources=$this->sources($project);$rows=[];$groups=[];
        foreach($sources as $source){
            $state=$this->state($source);
            $rows[]=$source+$state;
            $key=(string)$source['baseline_line_id'];
            if(!isset($groups[$key])){
                $line=($baseline['baseline_id']??null)===$source['baseline_id']?($budgetRows[$source['source_line_id']]??null):null;
                $execution=$line['execution']??null;
                $physical=null;
                if(is_array($execution)&&($line['cost_type']??null)==='material'&&($execution['included']??false)===true
                    &&($execution['unit']??null)===$source['unit']
                    &&($execution['price_source']['article_code']??null)===$source['article_code']
                    &&is_string($execution['physical_quantity']??null)
                    &&preg_match('/^(0|[1-9][0-9]{0,17})\.[0-9]{4}$/D',$execution['physical_quantity']))
                    $physical=$execution['physical_quantity'];
                $groups[$key]=['baseline_id'=>$source['baseline_id'],'source_line_id'=>$source['source_line_id'],
                    'article_code'=>$source['article_code'],'unit'=>$source['unit'],'budget_quantity'=>$physical,
                    'consumed_milli'=>null,'receipt_count'=>0,'receipts_with_consumption'=>0];
            }
            $groups[$key]['receipt_count']++;
            if($state['consumed_milli']!==null){
                $groups[$key]['consumed_milli']=self::add($groups[$key]['consumed_milli']??0,$state['consumed_milli']);
                $groups[$key]['receipts_with_consumption']++;
            }
        }
        foreach($groups as &$group){
            $group['difference_quantity']=$group['budget_quantity']!==null&&$group['consumed_milli']!==null
                ?bcsub(bcdiv((string)$group['consumed_milli'],'1000',4),$group['budget_quantity'],4):null;
        }unset($group);
        return ['project_id'=>$project,'current_baseline_id'=>$baseline['baseline_id']??null,'rows'=>$rows,'groups'=>array_values($groups),
            'actual_cost_cents'=>null,'complete_consumption_proven'=>false];
    }

    public function record(int $actor,int $project,int $receipt,string $sourceHash,string $key,string $kind,
        ?int $quantity,?int $reverses,string $note):int
    {
        $this->authorize($actor,$project,true);
        $note=trim($note);
        if($receipt<1||!preg_match('/^[a-f0-9]{64}$/D',$sourceHash)||!preg_match('/^[a-f0-9]{64}$/D',$key)
            ||$note===''||strlen($note)>500||!mb_check_encoding($note,'UTF-8')
            ||!in_array($kind,['consume','return','reverse'],true)
            ||($kind==='reverse'?($reverses===null||$reverses<1||$quantity!==null):($reverses!==null||$quantity===null||$quantity<1)))
            throw new DomainException('material_movement_invalid_event');
        if($this->db->inTransaction())throw new \LogicException('material_movement_outer_transaction');
        $this->db->beginTransaction();
        try{
            $projectLock=$this->db->prepare('SELECT id FROM office_projects WHERE id=?'.$this->lock());$projectLock->execute([$project]);
            if($projectLock->fetchColumn()===false)throw new DomainException('material_movement_access_denied');
            $this->authorize($actor,$project,true);
            $sources=$this->sources($project,$receipt,true);
            if(count($sources)!==1||!hash_equals($sources[0]['source_sha256'],$sourceHash))
                throw new DomainException('material_movement_source_changed');
            $source=$sources[0];
            $state=$this->state($source,true);
            // Exact retry is checked before remaining quantity or reversal state.
            $q=$this->db->prepare('SELECT id,receipt_id,source_sha256,kind,quantity_milli,reverses_id,note,created_by FROM office_work_budget_material_movements WHERE request_key=?'.$this->lock());
            $q->execute([$key]);$prior=$q->fetch(PDO::FETCH_ASSOC);
            if($prior!==false){
                if((int)$prior['receipt_id']!==$receipt||(int)$prior['created_by']!==$actor
                    ||!hash_equals($prior['source_sha256'],$sourceHash)||$prior['kind']!==$kind||$prior['note']!==$note
                    ||($prior['reverses_id']===null?null:(int)$prior['reverses_id'])!==$reverses
                    ||($kind!=='reverse'&&(int)$prior['quantity_milli']!==$quantity))
                    throw new DomainException('material_movement_request_conflict');
                $this->db->commit();return (int)$prior['id'];
            }
            if(count($state['events'])>=1000)throw new DomainException('material_movement_history_too_large');
            if($kind==='reverse'){
                $target=$state['active'][$reverses]??null;
                if($target===null)throw new DomainException('material_movement_invalid_reversal');
                $quantity=$target['quantity_milli'];
            }elseif($quantity>$state['unaccounted_milli'])throw new DomainException('material_movement_over_receipt');
            $q=$this->db->prepare('INSERT INTO office_work_budget_material_movements
                (receipt_id,request_key,source_sha256,kind,quantity_milli,reverses_id,note,created_by) VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$receipt,$key,$sourceHash,$kind,$quantity,$reverses,$note,$actor]);
            $id=(int)$this->db->lastInsertId();$this->db->commit();return $id;
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }
}
