<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;
use Throwable;
use Brebo\Office\Governance\Infrastructure\PdoOfficeGovernanceStore;

require_once dirname(__DIR__).'/Governance/bootstrap.php';

/**
 * Conservative transition between the two existing procurement sources.
 * The native project row is the shared serialization point. Until legacy
 * records can be classified and reconciled, a project may not create new
 * obligations through both routes. No guessed matches or mirrored orders.
 * Off by default; enable only in an explicitly verified Office-test release.
 */
final class StockPurchaseControl
{
    public static function enabled():bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_STOCK_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED')==='enabled';
    }

    public static function stockReference(string $reference):bool
    {
        return str_starts_with(strtoupper($reference),'STOCK-');
    }

    public static function requiresControl(PDO $db,int $order,string $reference):bool
    {
        return self::stockReference($reference)||(self::enabled()&&self::query($db,
            'SELECT order_id FROM office_stock_procurement_actions WHERE order_id=? FOR UPDATE',[$order])->fetchColumn()!==false);
    }

    private static function query(PDO $db,string $sql,array $args=[]):\PDOStatement
    {
        $q=$db->prepare($sql);$q->execute($args);return $q;
    }

    public static function lockProject(PDO $db,int $project):void
    {
        if(!self::enabled()||!$db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$project<1) {
            throw new DomainException('Verified stock procurement transaction required.');
        }
        if(self::query($db,'SELECT id FROM office_projects WHERE id=? FOR UPDATE',[$project])->fetchColumn()===false) {
            throw new DomainException('Native project unavailable.');
        }
    }

    /** Caller holds the native project lock; legacy write gate uses it too. */
    public static function requireNoLegacyConflict(PDO $db,int $project):void
    {
        if(self::query($db,"SELECT id FROM office_procurement_orders WHERE project_id=? AND status<>'cancelled' LIMIT 1 FOR UPDATE",[$project])->fetchColumn()!==false) {
            throw new DomainException('Existing Inkoop records require reconciliation before stock-generated procurement.');
        }
    }

    /** Keep legacy completion/cancellation possible; block a competing new obligation. */
    public static function guardLegacyWrite(PDO $db,int $project,string $status):void
    {
        if(!self::enabled())return;
        self::lockProject($db,$project);
        if(in_array($status,['cancelled','received'],true))return;
        if(self::query($db,"SELECT o.id FROM office_work_budget_purchase_orders o
            WHERE o.project_id=? AND o.status IN ('draft','issued') AND (UPPER(o.order_ref) LIKE 'STOCK-%' OR EXISTS(SELECT 1 FROM office_stock_procurement_actions a WHERE a.order_id=o.id)) LIMIT 1 FOR UPDATE",[$project])->fetchColumn()!==false) {
            throw new DomainException('Project has a stock-generated material order. Reconcile procurement sources first.');
        }
    }

    /** Explicitly protect the existing manual material-order route in the pilot.
     * Its legacy callers are not yet stock-aware. An existing issued order can
     * still receive deliveries. No restrictions change outside the pilot flag.
     */
    public static function guardDraft(PDO $db,int $project,string $reference):void
    {
        if(!self::enabled())return;
        self::lockProject($db,$project);
        if(self::stockReference($reference)) {
            self::requireNoLegacyConflict($db,$project);
            return;
        }
        if(self::query($db,"SELECT o.id FROM office_work_budget_purchase_orders o
            WHERE o.project_id=? AND o.status IN ('draft','issued') AND (UPPER(o.order_ref) LIKE 'STOCK-%' OR EXISTS(SELECT 1 FROM office_stock_procurement_actions a WHERE a.order_id=o.id)) LIMIT 1 FOR UPDATE",[$project])->fetchColumn()!==false
            ||self::query($db,"SELECT baseline_line_id FROM office_stock_reservations
            WHERE project_id=? AND (held_milli>0 OR issued_milli>0) LIMIT 1 FOR UPDATE",[$project])->fetchColumn()!==false) {
            throw new DomainException('Manual material purchase requires stock reconciliation.');
        }
    }

    private static function label(string $text):string
    {
        $text=trim($text);
        if($text===''||!mb_check_encoding($text,'UTF-8')||mb_strlen($text,'UTF-8')>500||preg_match('/[\x00-\x1f\x7f]/',$text)) {
            throw new DomainException('Reason or order evidence required.');
        }
        return $text;
    }

    /** Use the established Inkoop module mandates, project membership, and
     * linked building scope. An unscoped material order requires all buildings.
     */
    private static function allowed(PDO $db,int $project,int $actor,string $permission):bool
    {
        $store=new PdoOfficeGovernanceStore($db);
        $buildings=self::query($db,'SELECT building_id FROM office_project_buildings WHERE project_id=? ORDER BY building_id FOR UPDATE',[$project])->fetchAll(PDO::FETCH_COLUMN);
        if($actor<1||$buildings===[])return false;
        foreach($buildings as $building) {
            if(($permission!=='read'&&!$store->allowed((string)$actor,'procurement','write',$project,(int)$building))
                ||!$store->allowed((string)$actor,'procurement',$permission,$project,(int)$building))return false;
        }
        return true;
    }

    private static function context(PDO $db,int $project,int $actor,string $permission):void
    {
        if(!self::allowed($db,$project,$actor,$permission))throw new DomainException('Procurement mandate missing.');
    }

    /**
     * Review the actual canonical order and its immutable automatic-origin
     * record. Current locked budget and exact quantity/price/identity must
     * still match. This first adapter supports a single generated line only.
     */
    private static function snapshot(PDO $db,int $project,int $order):array
    {
        $o=self::query($db,'SELECT id,project_id,supplier_relation_id,order_ref,status FROM office_work_budget_purchase_orders WHERE id=? FOR UPDATE',[$order])->fetch(PDO::FETCH_ASSOC);
        if(!$o||(int)$o['project_id']!==$project||!self::stockReference((string)$o['order_ref'])||!in_array($o['status'],['draft','issued'],true)) {
            throw new DomainException('Verified automatic material order unavailable.');
        }
        $origin=self::query($db,'SELECT request_key,project_id,baseline_line_id,actor_id,result_json FROM office_stock_procurement_actions WHERE order_id=? FOR UPDATE',[$order])->fetch(PDO::FETCH_ASSOC);
        if(!$origin||(int)$origin['project_id']!==$project||$o['order_ref']!=='STOCK-'.$origin['request_key']) {
            throw new DomainException('Missing stock-generated order provenance.');
        }
        $data=json_decode($origin['result_json'],true,512,JSON_THROW_ON_ERROR);
        $draft=$data['draft']??null;
        $lines=self::query($db,'SELECT l.id,l.baseline_line_id,l.quantity_milli,l.unit_price_cents,
            b.baseline_id,b.cost_type,bl.locked_at,t.office_project_id,
            m.article_code,m.specification,m.unit,m.building_id,m.zone_id
            FROM office_work_budget_purchase_order_lines l
            JOIN office_calc_work_budget_lines b ON b.id=l.baseline_line_id
            JOIN office_calc_work_budget_baselines bl ON bl.id=b.baseline_id
            JOIN office_calc_crm_acceptance_transfers t ON t.id=bl.acceptance_transfer_id
            JOIN office_work_budget_material_identity m ON m.baseline_line_id=b.id
            WHERE l.order_id=? ORDER BY l.id FOR UPDATE',[$order])->fetchAll(PDO::FETCH_ASSOC);
        if(count($lines)!==1||!is_array($draft))throw new DomainException('Automatic order content requires reconciliation.');
        $l=$lines[0];
        if((int)$l['baseline_line_id']!==(int)$origin['baseline_line_id']||(int)$l['office_project_id']!==$project
            ||$l['cost_type']!=='material'||$l['locked_at']===null
            ||($draft['order_id']??null)!==$order||($draft['supplier_relation_id']??null)!==(int)$o['supplier_relation_id']
            ||($draft['quantity_milli']??null)!==(int)$l['quantity_milli']||($draft['unit_price_cents']??null)!==(int)$l['unit_price_cents']) {
            throw new DomainException('Order no longer matches automatic source.');
        }
        $latest=self::query($db,'SELECT b.id,b.locked_at FROM office_calc_work_budget_baselines b
            JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            WHERE t.office_project_id=? ORDER BY b.version_number DESC,b.id DESC LIMIT 1 FOR UPDATE',[$project])->fetch(PDO::FETCH_ASSOC);
        if(!$latest||$latest['locked_at']===null||(int)$latest['id']!==(int)$l['baseline_id'])throw new DomainException('Budget revision changed; reconcile order.');
        if(!(new PdoOfficeGovernanceStore($db))->supplierExists((int)$o['supplier_relation_id']))throw new DomainException('Active CRM supplier required.');
        // PDO numeric representations differ; compare stable string values.
        $hash=hash('sha256',json_encode([
            'order'=>[$order,$project,(string)$o['supplier_relation_id'],$o['order_ref']],
            'line'=>array_map(static fn($v)=>$v===null?null:(string)$v,$l),
            'origin'=>$origin['result_json'],'maker'=>(string)$origin['actor_id'],
        ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return ['status'=>$o['status'],'hash'=>$hash,'maker'=>(int)$origin['actor_id'],
            'order_id'=>$order,'project_id'=>$project,'order_ref'=>$o['order_ref'],
            'supplier_relation_id'=>(int)$o['supplier_relation_id'],'baseline_id'=>(int)$l['baseline_id'],
            'baseline_line_id'=>(int)$l['baseline_line_id'],'order_line_id'=>(int)$l['id'],'article_code'=>$l['article_code'],
            'specification'=>$l['specification'],'unit'=>$l['unit'],
            'quantity_milli'=>(int)$l['quantity_milli'],'unit_price_cents'=>(int)$l['unit_price_cents'],
            'building_id'=>$l['building_id']===null?null:(int)$l['building_id'],
            'zone_id'=>$l['zone_id']===null?null:(int)$l['zone_id'],
            'source'=>['scope_ref'=>$data['scope_ref']??null,'budget_milli'=>$data['budget_milli']??null,
                'new_reservation_milli'=>$data['new_reservation_milli']??null,
                'existing_order_coverage_milli'=>$data['existing_order_coverage_milli']??null,
                'shortage_milli'=>$data['shortage_before_draft_milli']??null,
                'pack_milli'=>$draft['pack_milli']??null,'rounding_surplus_milli'=>$draft['rounding_surplus_milli']??null,
                'price_source_ref'=>$draft['price_source_ref']??null]];
    }

    /**
     * Read canonical material orders once per project; separate from historical
     * governance records and never counted again as a financial commitment.
     * Visibility requires the existing procurement read mandate over all linked
     * buildings (including orders without an explicit building allocation).
     */
    public static function listing(PDO $db,int $project,int $actor,int $page=0):array
    {
        if($db->inTransaction()||$page<0||$page>10000)throw new DomainException('Invalid stock order listing.');
        $db->beginTransaction();
        try{
            self::lockProject($db,$project);
            self::context($db,$project,$actor,'read');
            $rows=self::query($db,"SELECT o.id,o.order_ref,o.status,o.supplier_relation_id,
                a.approved_by,a.issued_by FROM office_work_budget_purchase_orders o
                LEFT JOIN office_stock_procurement_actions p ON p.order_id=o.id
                LEFT JOIN office_stock_purchase_approvals a ON a.order_id=o.id
                WHERE o.project_id=? AND (p.order_id IS NOT NULL OR UPPER(o.order_ref) LIKE 'STOCK-%')
                ORDER BY o.id DESC LIMIT 51 OFFSET ".($page*50),[$project])->fetchAll(PDO::FETCH_ASSOC);
            $more=count($rows)>50;if($more)array_pop($rows);
            $db->commit();return ['rows'=>$rows,'more'=>$more];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Exact source evidence shown before an independent approval or award. */
    public static function review(PDO $db,int $project,int $order,int $actor):array
    {
        if($order<1||$db->inTransaction())throw new DomainException('Invalid stock order review.');
        $db->beginTransaction();
        try{
            self::lockProject($db,$project);
            self::context($db,$project,$actor,'read');
            $s=self::snapshot($db,$project,$order);
            $s['supplier_name']=self::query($db,'SELECT display_name FROM office_crm_relations WHERE id=?',[$s['supplier_relation_id']])->fetchColumn();
            $s['approval']=self::query($db,'SELECT order_sha256,approved_by,reason,approved_at,issued_by,issue_evidence,issued_at
                FROM office_stock_purchase_approvals WHERE order_id=? FOR UPDATE',[$order])->fetch(PDO::FETCH_ASSOC)?:null;
            $s['conflict']=self::query($db,"SELECT id FROM office_procurement_orders WHERE project_id=? AND status<>'cancelled' LIMIT 1 FOR UPDATE",[$project])->fetchColumn()!==false;
            $s['approval_matches']=$s['approval']!==null&&hash_equals($s['approval']['order_sha256'],$s['hash'])
                &&(int)$s['approval']['approved_by']!==$s['maker'];
            $s['can_approve']=!$s['conflict']&&$s['status']==='draft'&&$s['approval']===null&&$actor!==$s['maker']
                &&self::allowed($db,$project,$actor,'approve');
            $s['can_issue']=!$s['conflict']&&$s['status']==='draft'&&$s['approval_matches']
                &&$s['approval']['issued_by']===null&&self::allowed($db,$project,$actor,'award')
                &&self::allowed($db,$project,(int)$s['approval']['approved_by'],'approve');
            $s['delivery']=null;$s['can_confirm_delivery']=false;
            if($s['status']==='issued'){
                $s['delivery']=self::deliveryState($db,$s);
                $s['can_confirm_delivery']=$s['delivery']['open_milli']>0
                    &&$s['delivery']['issued_verified']&&self::allowed($db,$project,$actor,'write');
            }
            $db->commit();return $s;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    private static function nonNegative(mixed $n):int
    {
        if((!is_int($n)&&!is_string($n))||!preg_match('/^(0|[1-9][0-9]*)$/D',(string)$n)
            ||($v=filter_var($n,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]))===false)
            throw new DomainException('Invalid canonical delivery quantity.');
        return $v;
    }

    private static function openBalance(PDO $db,int $line,int $ordered):int
    {
        $open=$ordered;
        foreach(self::query($db,'SELECT quantity_milli FROM office_work_budget_receipts WHERE order_line_id=? ORDER BY id FOR UPDATE',[$line])->fetchAll(PDO::FETCH_COLUMN) as $raw){
            $q=self::nonNegative($raw);
            if($q===0||$q>$open)throw new DomainException('Canonical receipts do not reconcile.');
            $open-=$q;
        }
        return $open;
    }

    /** Evidence records a supplier promise, not physical receipt. Partial receipt
     * reduces the open quantity through the existing receipt ledger; a reviewed
     * date for the whole remaining balance continues to cover its remainder.
     */
    private static function deliveryState(PDO $db,array $s):array
    {
        $line=$s['order_line_id'];
        $open=self::openBalance($db,$line,$s['quantity_milli']);
        $approval=self::query($db,'SELECT order_sha256,approved_by,issued_by,issue_evidence,issued_at
            FROM office_stock_purchase_approvals WHERE order_id=? FOR UPDATE',[$s['order_id']])->fetch(PDO::FETCH_ASSOC);
        $verified=$s['status']==='issued'&&$approval&&hash_equals($approval['order_sha256'],$s['hash'])
            &&(int)$approval['approved_by']!==$s['maker']&&$approval['issued_by']!==null
            &&$approval['issue_evidence']!==null&&$approval['issued_at']!==null;
        $event=self::query($db,'SELECT revision,order_sha256,open_milli,expected_on,evidence,actor_id,created_at
            FROM office_stock_delivery_confirmations WHERE order_line_id=? ORDER BY revision DESC LIMIT 1 FOR UPDATE',[$line])->fetch(PDO::FETCH_ASSOC)?:null;
        $date=null;$state=$open===0?'complete':'unconfirmed';
        if($open>0&&(!$verified||($event!==null&&(!hash_equals($event['order_sha256'],$s['hash'])
            ||self::nonNegative($event['open_milli'])<$open))))$state='review_required';
        elseif($open>0&&$event!==null&&$event['expected_on']!==null){
            $date=$event['expected_on'];$state='confirmed';
        }
        return ['open_milli'=>$open,'received_milli'=>$s['quantity_milli']-$open,'expected_on'=>$date,
            'state'=>$state,'revision'=>$event===null?0:self::nonNegative($event['revision']),
            'issued_verified'=>(bool)$verified,'last_evidence'=>$event===null?null:$event['evidence'],
            'last_actor'=>$event===null?null:(int)$event['actor_id'],'last_recorded_at'=>$event===null?null:$event['created_at']];
    }

    /** Record/revoke the supplier-confirmed date for the whole outstanding line.
     * No invented supplier promise, no dispatch, no stock or order mutation.
     */
    public static function confirmDelivery(PDO $db,int $project,int $order,int $actor,
        int $expectedOpen,int $expectedRevision,?string $expectedOn,string $evidence,?string $reviewedHash):array
    {
        if($actor<1||$order<1||$expectedOpen<1||$expectedRevision<0||$expectedRevision===PHP_INT_MAX||$db->inTransaction())
            throw new DomainException('Invalid delivery confirmation.');
        $evidence=self::label($evidence);
        if($expectedOn!==null&&(!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$expectedOn,$m)
            ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])))throw new DomainException('Invalid supplier-confirmed date.');
        $db->beginTransaction();
        try{
            self::lockProject($db,$project);self::context($db,$project,$actor,'write');
            $s=self::snapshot($db,$project,$order);self::requireReviewedHash($s,$reviewedHash);
            $state=self::deliveryState($db,$s);
            if(!$state['issued_verified']||$state['open_milli']!==$expectedOpen||$state['revision']!==$expectedRevision)
                throw new DomainException('Delivery balance or confirmation changed; reopen order.');
            if($expectedOn!==null){
                $issued=self::query($db,'SELECT issued_at FROM office_work_budget_purchase_orders WHERE id=?',[$order])->fetchColumn();
                if(!is_string($issued)||$expectedOn<substr($issued,0,10))throw new DomainException('Delivery date precedes order issue.');
            }
            self::query($db,'INSERT INTO office_stock_delivery_confirmations
                (order_line_id,order_sha256,revision,open_milli,expected_on,evidence,actor_id) VALUES(?,?,?,?,?,?,?)',
                [$s['order_line_id'],$s['hash'],$expectedRevision+1,$expectedOpen,$expectedOn,$evidence,$actor]);
            $result=self::deliveryState($db,$s);
            $db->commit();return $result;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Operational dates/quantities only, under existing Resources + native
     * project access. No supplier price or approval evidence leaves Inkoop.
     * Legacy/manual orders remain undated, never assumed confirmed.
     */
    public static function planningDeliveriesWithinTransaction(PDO $db,int $project,int $actor,int $baseline):array
    {
        self::lockProject($db,$project);
        require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
        require_once dirname(__DIR__).'/Resources/OfficeStockWorkspace.php';
        if(!(new \Brebo\Office\Project\OfficeNativeProjectAccess($db))->canRead($actor,$project)
            ||!\Brebo\Office\Resources\OfficeStockWorkspace::allows($db,$actor,'read'))throw new DomainException('Material delivery planning access denied.');
        $rows=self::query($db,"SELECT o.id AS order_id,o.order_ref,o.status,l.id AS order_line_id,l.baseline_line_id,l.quantity_milli,
            a.order_id AS automatic_order FROM office_work_budget_purchase_orders o
            JOIN office_work_budget_purchase_order_lines l ON l.order_id=o.id
            JOIN office_calc_work_budget_lines b ON b.id=l.baseline_line_id
            LEFT JOIN office_stock_procurement_actions a ON a.order_id=o.id
            WHERE o.project_id=? AND b.baseline_id=? AND b.cost_type='material' AND o.status IN ('draft','issued')
            ORDER BY l.id LIMIT 501 FOR UPDATE",[$project,$baseline])->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>500)return ['complete'=>false,'by_line'=>[]];
        $by=[];
        foreach($rows as $r){
            $ordered=self::nonNegative($r['quantity_milli']);
            $open=self::openBalance($db,(int)$r['order_line_id'],$ordered);
            $date=null;$state=$r['status']==='draft'?'draft':($open===0?'complete':'unconfirmed');
            if($r['status']==='issued'&&$open>0&&($r['automatic_order']!==null||self::stockReference($r['order_ref']))){
                try{
                    $s=self::snapshot($db,$project,(int)$r['order_id']);
                    if($s['order_line_id']!==(int)$r['order_line_id'])throw new DomainException('Order line mismatch.');
                    $delivery=self::deliveryState($db,$s);
                    $state=$delivery['state'];$date=$delivery['expected_on'];
                }catch(DomainException){$state='review_required';}
            }
            $by[(int)$r['baseline_line_id']][]=['order_line_id'=>(int)$r['order_line_id'],'order_id'=>(int)$r['order_id'],
                'open_milli'=>$open,'state'=>$state,'expected_on'=>$date];
        }
        return ['complete'=>true,'by_line'=>$by];
    }

    private static function requireReviewedHash(array $snapshot,?string $reviewedHash):void
    {
        if(!is_string($reviewedHash)||!preg_match('/^[a-f0-9]{64}$/D',$reviewedHash)
            ||!hash_equals($snapshot['hash'],$reviewedHash))throw new DomainException('Order changed since review; reopen exact order.');

    }

    /** One immutable approval for the exact generated draft, by a different actor. */
    public static function approve(PDO $db,int $project,int $order,int $actor,string $reason,?string $reviewedHash=null):array
    {
        if($actor<1||$order<1||$db->inTransaction())throw new DomainException('Independent purchase approval transaction required.');
        $reason=self::label($reason);
        $db->beginTransaction();
        try{
            self::lockProject($db,$project);
            self::context($db,$project,$actor,'approve');
            self::requireNoLegacyConflict($db,$project);
            $s=self::snapshot($db,$project,$order);
            self::requireReviewedHash($s,$reviewedHash);
            if($s['maker']===$actor)throw new DomainException('An independent procurement reviewer is required.');
            $prior=self::query($db,'SELECT * FROM office_stock_purchase_approvals WHERE order_id=? FOR UPDATE',[$order])->fetch(PDO::FETCH_ASSOC);
            if($prior){
                if((int)$prior['approved_by']!==$actor||!hash_equals($prior['order_sha256'],$s['hash'])||$prior['reason']!==$reason)throw new DomainException('Existing approval cannot be replaced.');
                $db->commit();return ['order_id'=>$order,'approved'=>false,'order_sha256'=>$s['hash']];
            }
            if($s['status']!=='draft')throw new DomainException('Only a draft can be approved.');
            self::query($db,'INSERT INTO office_stock_purchase_approvals(order_id,order_sha256,approved_by,reason) VALUES(?,?,?,?)',[$order,$s['hash'],$actor,$reason]);
            $db->commit();return ['order_id'=>$order,'approved'=>true,'order_sha256'=>$s['hash']];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Inside the canonical issue transaction; no network or supplier action. */
    public static function authorizeIssue(PDO $db,int $project,int $order,int $actor,?string $evidence,?string $reviewedHash=null):void
    {
        self::lockProject($db,$project);
        self::context($db,$project,$actor,'award');
        self::requireNoLegacyConflict($db,$project);
        $s=self::snapshot($db,$project,$order);
        self::requireReviewedHash($s,$reviewedHash);
        $a=self::query($db,'SELECT * FROM office_stock_purchase_approvals WHERE order_id=? FOR UPDATE',[$order])->fetch(PDO::FETCH_ASSOC);
        if(!$a||$s['maker']===(int)$a['approved_by']||!hash_equals($a['order_sha256'],$s['hash']))throw new DomainException('Independent approval of exact order required.');
        if($s['status']==='issued'){
            if($a['issued_by']===null||$a['issue_evidence']===null||$a['issued_at']===null)throw new DomainException('Issued order evidence missing.');
            if($evidence!==null&&self::label($evidence)!==$a['issue_evidence'])throw new DomainException('Issue evidence cannot be replaced.');
            return;
        }
        // Verify current reviewer mandate at the point of award as well.
        self::context($db,$project,(int)$a['approved_by'],'approve');
        if($a['issued_by']!==null)throw new DomainException('Approval evidence inconsistent.');
        $evidence=self::label($evidence??'');
        $q=self::query($db,'UPDATE office_stock_purchase_approvals SET issued_by=?,issue_evidence=?,issued_at=CURRENT_TIMESTAMP WHERE order_id=? AND issued_by IS NULL',[$actor,$evidence,$order]);
        if($q->rowCount()!==1)throw new DomainException('Issue approval changed.');
    }
}
