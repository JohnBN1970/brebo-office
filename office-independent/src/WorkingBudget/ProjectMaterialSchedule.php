<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;
use Throwable;
use DateTimeImmutable;
use DateTimeZone;
use Brebo\Office\Project\OfficeNativeProjectAccess;

require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/MaterialIdentityReadModel.php';
require_once __DIR__.'/StockPurchaseControl.php';

/** Planning owns dates; the locked budget owns quantities; Resources owns stock.
 * A reviewed whole-line assignment is only a planning link, not a technical
 * release, reservation, order, cost or supplier commitment. No duplicate
 * quantities or dates are stored. Partial allocations are deliberately refused.
 */
final class ProjectMaterialSchedule
{
    public function __construct(private readonly PDO $db) {}

    public static function enabled():bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_STOCK_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_TEST_STOCK_PLANNING_ENABLED')==='enabled';
    }

    private static function number(mixed $value,bool $positive=false):int
    {
        if((!is_int($value)&&!is_string($value))
            ||!preg_match('/^(0|[1-9][0-9]*)$/D',(string)$value)
            ||($n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$positive?1:0]]))===false)
            throw new DomainException('Invalid planning source number.');
        return $n;
    }

    private function query(string $sql,array $args=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }

    private function transaction(int $project,int $actor,bool $write,callable $fn):mixed
    {
        if(!self::enabled()||$project<1||$actor<1||$this->db->inTransaction()
            ||$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->db->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)throw new DomainException('Verified planning transaction required.');
        $this->db->beginTransaction();
        try{
            if($this->query('SELECT id FROM office_projects WHERE id=? FOR UPDATE',[$project])->fetchColumn()===false)
                throw new DomainException('Project unavailable.');
            $access=new OfficeNativeProjectAccess($this->db);
            if(!($write?$access->canManage($actor,$project):$access->canRead($actor,$project)))
                throw new DomainException('Project planning access denied.');
            $result=$fn();$this->db->commit();return $result;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    private function baseline(int $project):array
    {
        // Latest revision, not the latest *locked* revision: never fall back
        // to an older accepted basis when a newer revision is not yet locked.
        $row=$this->query('SELECT b.id,b.version_number,b.locked_at FROM office_calc_work_budget_baselines b
            JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            WHERE t.office_project_id=? ORDER BY b.version_number DESC,b.id DESC LIMIT 1 FOR UPDATE',[$project])->fetch(PDO::FETCH_ASSOC);
        if(!$row||$row['locked_at']===null)throw new DomainException('Current locked budget required.');
        return ['id'=>self::number($row['id'],true),'version'=>self::number($row['version_number'],true)];
    }

    private static function identity(array $row,?array $execution):?array
    {
        foreach(['article_code','specification','unit'] as $field){
            if(!is_string($row[$field]??null)||trim($row[$field])==='')return null;
        }
        try{$q=MaterialIdentityReadModel::physicalBasis($row,$execution,$row['unit'])['quantity_milli'];}
        catch(\RuntimeException){return null;}
        if($q===null||$q<=0)return null;
        return ['article_code'=>$row['article_code'],'specification'=>$row['specification'],'unit'=>$row['unit'],'quantity_milli'=>$q];
    }

    private static function dateTime(mixed $value):?DateTimeImmutable
    {
        if(!is_string($value))return null;
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
        return $date&&$date->format('Y-m-d H:i:s')===$value?$date:null;
    }

    private static function activityDate(array $activity):?string
    {
        $start=self::dateTime($activity['starts_at']??null);$end=self::dateTime($activity['ends_at']??null);
        return $start&&$end&&$end>$start?$start->format('Y-m-d'):null;
    }

    /** Exact current planning dates and separate deadline calculations.
     * Lead time and safety/review buffers are calendar days, explicitly
     * supplied from a reviewed supplier/policy source, never guessed.
     */
    public static function deadlines(string $neededOn,int $lead,int $safety,int $review,string $asOf):array
    {
        foreach([$lead,$safety,$review] as $days)if($days<0||$days>3650)throw new DomainException('Invalid planning day count.');
        $need=self::dateTime($neededOn.' 00:00:00');$today=self::dateTime($asOf.' 00:00:00');
        if(!$need||!$today||$need->format('Y')==='0000'||$today->format('Y')==='0000')throw new DomainException('Invalid planning date.');
        $delivery=$need->modify('-'.$safety.' days');
        $order=$delivery->modify('-'.$lead.' days');
        $approval=$order->modify('-'.$review.' days');
        foreach([$delivery,$order,$approval] as $date)if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$date->format('Y-m-d'))||$date->format('Y')==='0000')throw new DomainException('Planning deadline out of range.');
        return ['needed_on'=>$neededOn,'deliver_by'=>$delivery->format('Y-m-d'),'order_by'=>$order->format('Y-m-d'),
            'review_by'=>$approval->format('Y-m-d'),'review_due'=>$approval<=$today,'order_overdue'=>$order<$today,
            'delivery_overdue'=>$delivery<$today,'calendar'=>'calendar_days'];
    }

    /** Assign one complete current material line to one current activity.
     * Project management owns this action, not the stock counting operator.
     * Revision checks and audit preserve the reviewed mapping.
     */
    public function assign(int $project,int $actor,int $line,int $activity,int $activityRevision,int $expectedRevision,string $reason):array
    {
        if(min($line,$activity,$activityRevision)<1||$expectedRevision<0)throw new DomainException('Invalid material assignment.');
        $reason=trim($reason);
        if($reason===''||!mb_check_encoding($reason,'UTF-8')||mb_strlen($reason,'UTF-8')>500||preg_match('/[\x00-\x1f\x7f]/',$reason))
            throw new DomainException('Assignment reason required.');
        return $this->transaction($project,$actor,true,function()use($project,$actor,$line,$activity,$activityRevision,$expectedRevision,$reason):array{
            $baseline=$this->baseline($project);
            $material=$this->query("SELECT l.*,m.article_code,m.specification,m.unit
                FROM office_calc_work_budget_lines l JOIN office_work_budget_material_identity m ON m.baseline_line_id=l.id
                WHERE l.id=? AND l.baseline_id=? AND l.cost_type='material' FOR UPDATE",[$line,$baseline['id']])->fetch(PDO::FETCH_ASSOC);
            $execution=MaterialIdentityReadModel::executionForBaseline($this->db,$baseline['id'],$project);
            if(!$material||self::identity($material,$execution)===null)throw new DomainException('Exact material on current locked budget required.');
            $plan=$this->query('SELECT a.id,a.wbs_node_id,a.revision,a.status,a.starts_at,a.ends_at
                FROM office_project_plan_activities a JOIN office_project_wbs_nodes w ON w.project_id=a.project_id AND w.id=a.wbs_node_id
                WHERE a.id=? AND a.project_id=? FOR UPDATE',[$activity,$project])->fetch(PDO::FETCH_ASSOC);
            if(!$plan||self::number($plan['revision'],true)!==$activityRevision
                ||!in_array($plan['status'],['draft','planned','ready','in_progress'],true))
                throw new DomainException('Current active project activity required.');
            $before=$this->query('SELECT project_id,activity_id,activity_revision,revision,updated_by
                FROM office_stock_material_plan_assignments WHERE baseline_line_id=? FOR UPDATE',[$line])->fetch(PDO::FETCH_ASSOC)?:null;
            if(($before===null?0:self::number($before['revision'],true))!==$expectedRevision||$expectedRevision===PHP_INT_MAX
                ||($before!==null&&self::number($before['project_id'],true)!==$project))throw new DomainException('Material assignment changed; reload.');
            if($before!==null&&self::number($before['activity_id'],true)!==$activity){
                // Moving a covered material line is a separate reconciliation.
                // Reconfirming a date revision of the same activity is allowed.
                if($this->query("SELECT l.id FROM office_work_budget_purchase_order_lines l JOIN office_work_budget_purchase_orders o ON o.id=l.order_id
                    WHERE l.baseline_line_id=? AND o.status<>'cancelled' LIMIT 1 FOR UPDATE",[$line])->fetchColumn()!==false
                    ||$this->query('SELECT position_id FROM office_stock_reservations WHERE baseline_line_id=? AND (held_milli>0 OR issued_milli>0) LIMIT 1 FOR UPDATE',[$line])->fetchColumn()!==false
                    ||$this->query('SELECT receipt_id FROM office_stock_receipt_allocations WHERE baseline_line_id=? LIMIT 1 FOR UPDATE',[$line])->fetchColumn()!==false)
                    throw new DomainException('Material coverage requires reconciliation before changing activity.');
            }
            $after=['project_id'=>$project,'activity_id'=>$activity,'activity_revision'=>$activityRevision,
                'revision'=>$expectedRevision+1,'updated_by'=>$actor];
            $this->query('INSERT INTO office_stock_material_plan_assignments
                (baseline_line_id,project_id,activity_id,activity_revision,revision,updated_by) VALUES(?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE activity_id=VALUES(activity_id),activity_revision=VALUES(activity_revision),
                    revision=VALUES(revision),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP',
                [$line,$project,$activity,$activityRevision,$expectedRevision+1,$actor]);
            $this->query('INSERT INTO office_stock_material_plan_events
                (baseline_line_id,project_id,actor_id,revision,before_json,after_json,reason) VALUES(?,?,?,?,?,?,?)',
                [$line,$project,$actor,$expectedRevision+1,json_encode($before,JSON_THROW_ON_ERROR),json_encode($after,JSON_THROW_ON_ERROR),$reason]);
            return $after+['baseline_line_id'=>$line,'needed_on'=>self::activityDate($plan),'technical_release_verified'=>false];
        });
    }

    /** Project selector uses the same native membership/active-account rule.
     * Access to this view does not imply project write or purchase authority.
     */
    public function projects(int $actor):array
    {
        if(!self::enabled()||$actor<1)throw new DomainException('Planning unavailable.');
        $rows=$this->query("SELECT p.id,p.title,m.permission FROM office_projects p
            JOIN office_project_memberships m ON m.project_id=p.id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.operator_id=? AND m.permission IN ('read','manage')
            ORDER BY p.title,p.id LIMIT 501",[$actor])->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>500;if($more)array_pop($rows);
        return ['rows'=>$rows,'more'=>$more];
    }

    /** All material lines on the current accepted revision, including missing
     * mappings. Never duplicate a project total over all WBS activities.
     * Dates are read live. Changes trigger explicit re-review; a supplier
     * order or physical stock balance is never silently modified.
     */
    public function forProject(int $project,int $actor):array
    {
        return $this->transaction($project,$actor,false,function()use($project,$actor):array{
            $baseline=$this->baseline($project);
            $rows=$this->query("SELECT l.*,m.article_code,m.specification,m.unit,
                s.activity_id,s.project_id AS assignment_project,s.activity_revision AS reviewed_activity_revision,s.revision AS assignment_revision,
                a.code AS activity_code,a.title AS activity_title,a.starts_at,a.ends_at,a.revision AS current_activity_revision,a.status AS activity_status,
                w.id AS verified_wbs_id,
                EXISTS(SELECT 1 FROM office_work_budget_purchase_order_lines pl JOIN office_work_budget_purchase_orders o ON o.id=pl.order_id
                    WHERE pl.baseline_line_id=l.id AND o.status<>'cancelled') AS has_purchase,
                EXISTS(SELECT 1 FROM office_stock_reservations r WHERE r.baseline_line_id=l.id AND (r.held_milli>0 OR r.issued_milli>0)) AS has_stock
                FROM office_calc_work_budget_lines l
                LEFT JOIN office_work_budget_material_identity m ON m.baseline_line_id=l.id
                LEFT JOIN office_stock_material_plan_assignments s ON s.baseline_line_id=l.id
                LEFT JOIN office_project_plan_activities a ON a.id=s.activity_id AND a.project_id=s.project_id
                LEFT JOIN office_project_wbs_nodes w ON w.id=a.wbs_node_id AND w.project_id=a.project_id
                WHERE l.baseline_id=? AND l.cost_type='material' ORDER BY l.id LIMIT 5001",[$baseline['id']])->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)>5000)throw new DomainException('Material schedule exceeds reviewed scope limit.');
            $deliveries=['complete'=>false,'by_line'=>[]];
            if(StockPurchaseControl::enabled()){
                require_once dirname(__DIR__).'/Resources/OfficeStockWorkspace.php';
                if(\Brebo\Office\Resources\OfficeStockWorkspace::allows($this->db,$actor,'read')){
                    $deliveries=StockPurchaseControl::planningDeliveriesWithinTransaction($this->db,$project,$actor,$baseline['id']);
                }
            }
            $asOf=(new DateTimeImmutable('today',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
            $execution=MaterialIdentityReadModel::executionForBaseline($this->db,$baseline['id'],$project);
            $out=[];$complete=true;
            foreach($rows as $row){
                $identity=self::identity($row,$execution);$date=null;$state='missing_assignment';
                $assignment=$row['activity_id']!==null;
                $changed=$assignment&&$row['current_activity_revision']!==null
                    &&self::number($row['current_activity_revision'],true)!==self::number($row['reviewed_activity_revision'],true);
                if($identity===null)$state='invalid_material';
                elseif($assignment){
                    if(self::number($row['assignment_project'],true)!==$project||$row['verified_wbs_id']===null)$state='invalid_assignment';
                    elseif(in_array($row['activity_status'],['done','cancelled'],true))$state='closed_activity';
                    elseif(!in_array($row['activity_status'],['draft','planned','ready','in_progress'],true))$state='invalid_activity';
                    else{
                        $date=self::activityDate($row);
                        $state=$date===null?'missing_dates':($changed?'review_required':($row['activity_status']==='draft'?'draft_planning':'scheduled'));
                    }
                }
                if($state!=='scheduled')$complete=false;
                $supply=$deliveries['by_line'][self::number($row['id'],true)]??[];
                foreach($supply as &$delivery){
                    $delivery['risk']=match(true){
                        $delivery['state']==='draft'=>'draft_not_committed',
                        $delivery['state']==='complete'=>'received',
                        $delivery['state']!=='confirmed'=>'date_unconfirmed',
                        $delivery['expected_on']<$asOf=>'delivery_overdue',
                        $date===null=>'need_date_unknown',
                        $delivery['expected_on']>$date=>'after_needed_date',
                        default=>'expected_by_need'
                    };
                    // Only a current, confirmed open delivery against a dated activity has a usable gap.
                    $delivery['late_days'] = null;
                    if (in_array($state,['scheduled','review_required'],true) && $deliveries['complete'] && $delivery['risk']==='after_needed_date'
                        && $delivery['open_milli']>0) {
                        $calendar = new DateTimeZone('Europe/Amsterdam');
                        $delivery['late_days'] = (new DateTimeImmutable($date,$calendar))
                            ->diff(new DateTimeImmutable($delivery['expected_on'],$calendar))->days;
                    }
                }
                unset($delivery);
                $out[]=['baseline_line_id'=>self::number($row['id'],true),'material'=>$identity,
                    'activity_id'=>$assignment?self::number($row['activity_id'],true):null,
                    'activity_code'=>$row['activity_code'],'activity_title'=>$row['activity_title'],
                    'wbs_node_id'=>$row['verified_wbs_id']===null?null:self::number($row['verified_wbs_id'],true),
                    'activity_status'=>$row['activity_status'],'activity_revision'=>$row['current_activity_revision']===null?null:self::number($row['current_activity_revision'],true),
                    'assignment_revision'=>$assignment?self::number($row['assignment_revision'],true):0,
                    'needed_on'=>$date,'state'=>$state,'revision_changed'=>$changed,
                    'has_existing_purchase'=>self::number($row['has_purchase'])===1,
                    'has_existing_stock_allocation'=>self::number($row['has_stock'])===1,
                    'deliveries'=>$supply,'delivery_scope_complete'=>$deliveries['complete'],
                    'technical_release_verified'=>false,'automatic_purchase_allowed'=>false];
            }
            usort($out,static fn(array $a,array $b):int=>[$a['needed_on']??'9999-12-31',$a['baseline_line_id']]<=>[$b['needed_on']??'9999-12-31',$b['baseline_line_id']]);
            $activities=$this->query("SELECT a.id,a.code,a.title,a.starts_at,a.ends_at,a.revision,a.status
                FROM office_project_plan_activities a JOIN office_project_wbs_nodes w ON w.project_id=a.project_id AND w.id=a.wbs_node_id
                WHERE a.project_id=? AND a.status IN ('draft','planned','ready','in_progress')
                ORDER BY CASE WHEN a.starts_at IS NULL THEN 1 ELSE 0 END,a.starts_at,a.id LIMIT 501",[$project])->fetchAll(PDO::FETCH_ASSOC);
            $activityLimit=count($activities)>500;if($activityLimit)array_pop($activities);
            return ['project_id'=>$project,'baseline_id'=>$baseline['id'],'baseline_version'=>$baseline['version'],
                'schedule_complete'=>$complete&&$out!==[],'automatic_purchase_allowed'=>false,'rows'=>$out,
                'activities'=>$activities,'activity_limit'=>$activityLimit,'delivery_scope_complete'=>$deliveries['complete'],
                'can_assign'=>(new OfficeNativeProjectAccess($this->db))->canManage($actor,$project)];
        });
    }
}
