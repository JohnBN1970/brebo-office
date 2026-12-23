<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use Closure;
use DomainException;
use PDO;
use Throwable;

require_once __DIR__.'/MaterialIdentityReadModel.php';
require_once __DIR__.'/PurchaseOrderService.php';
require_once __DIR__.'/PurchaseReceiptService.php';
require_once __DIR__.'/StockLotPickPlanner.php';

/**
 * Resources owns the single central physical stock/reservation ledger. Quantities are exact thousandths.
 * Inkoop owns orders; no external purchase transmission, consumption or accounting entries here.
 *
 * Server-only boundary: the caller must supply the authenticated actor and
 * authoritative callbacks for stock permissions, released project material
 * and reviewed catalogue identity. A browser must never supply these callbacks
 * or an arbitrary material mapping. Runtime wiring is a separate release gate.
 *
 * The position row serializes all mutations. A project reservation also locks
 * its existing immutable budget source before the position, so one line cannot
 * reserve its full requirement at two different locations.
 */
final class StockLedgerService
{
    private readonly bool $quarantineSchemaAvailable;

    public function __construct(
        private readonly PDO $db,
        private readonly Closure $authorizeStock,
        private readonly Closure $authorizeProject,
        private readonly Closure $resolveCatalogueArticle
    ) {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            || $db->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) {
            throw new DomainException('Stock ledger requires transactional MySQL/MariaDB with exception mode.');
        }
        $column=$db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_positions' AND COLUMN_NAME='quarantined_milli'");
        $column->execute();
        $event=$db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_events' AND COLUMN_NAME='event_type'");
        $event->execute();$eventType=$event->fetchColumn();
        $constraint=$db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='office_stock_positions'
              AND CONSTRAINT_NAME='chk_stock_quarantine_balance' AND CONSTRAINT_TYPE='CHECK'");
        $constraint->execute();
        $this->quarantineSchemaAvailable=(int)$column->fetchColumn()===1
            &&is_string($eventType)&&str_contains($eventType,'quarantine_return')
            &&str_contains($eventType,'quarantine_receipt_return')
            &&str_contains($eventType,'quarantine_release')
            &&str_contains($eventType,'quarantine_dispose')
            &&(int)$constraint->fetchColumn()===1;
    }

    private function requireQuarantineSchema():void
    {
        if(!$this->quarantineSchemaAvailable||getenv('OFFICE_TEST_STOCK_QUARANTINE_ENABLED')!=='enabled')
            throw new DomainException('Quarantainevoorraad is niet geïnstalleerd of niet vrijgegeven.');
    }

    private static function evidenceReference(?string $reference,bool $required):?string
    {
        if($reference===null||trim($reference)===''){
            if($required)throw new DomainException('Bewijsreferentie voor retourbeoordeling verplicht.');
            return null;
        }
        return self::label($reference,500);
    }

    public function registerLocation(int $actor, string $code, string $name): int
    {
        $this->stockAcl($actor,null,'manage_locations');
        if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/D',$code)) {
            throw new DomainException('Invalid stock location code.');
        }
        $name=self::label($name,190);
        return $this->transaction(function() use ($actor,$code,$name): int {
            $row=$this->one('SELECT id,name,active FROM office_stock_locations WHERE code=? FOR UPDATE',[$code]);
            if ($row!==null) {
                if ($row['name']!==$name || self::num($row['active'])!==1) {
                    throw new DomainException('Location code already exists with different details.');
                }
                return self::positive($row['id']);
            }
            $this->query('INSERT INTO office_stock_locations(code,name,created_by) VALUES(?,?,?)',[$code,$name,$actor]);
            return self::positive($this->db->lastInsertId());
        });
    }

    /** Register a reviewed catalogue article at a real location, with UNKNOWN stock until counted. */
    public function registerPosition(int $actor, int $location, int $article): int
    {
        self::positive($location);self::positive($article);
        $this->stockAcl($actor,$location,'manage_positions');
        return $this->transaction(function() use ($actor,$location,$article): int {
            $site=$this->one('SELECT id,active FROM office_stock_locations WHERE id=? FOR UPDATE',[$location]);
            if ($site===null || self::num($site['active'])!==1) throw new DomainException('Stock location unavailable.');
            $resolved=($this->resolveCatalogueArticle)($article,$actor);
            if (!is_array($resolved) || ($resolved['catalogue_article_id']??null)!==$article) {
                throw new DomainException('Reviewed catalogue article unavailable.');
            }
            $identity=self::identity($resolved);
            $key=self::digest($identity);
            $rows=$this->query('SELECT id,catalogue_article_id,article_key FROM office_stock_positions
                WHERE location_id=? AND (article_key=? OR catalogue_article_id=?) FOR UPDATE',
                [$location,$key,$article])->fetchAll(PDO::FETCH_ASSOC);
            if ($rows!==[]) {
                if (count($rows)!==1 || self::positive($rows[0]['catalogue_article_id'])!==$article
                    || !hash_equals($key,(string)$rows[0]['article_key'])) {
                    throw new DomainException('Conflicting catalogue or technical stock identity requires review.');
                }
                return self::positive($rows[0]['id']);
            }
            $this->query('INSERT INTO office_stock_positions
                (location_id,catalogue_article_id,article_key,article_code,specification,unit,created_by)
                VALUES(?,?,?,?,?,?,?)',[$location,$article,$key,...$identity,$actor]);
            return self::positive($this->db->lastInsertId());
        });
    }

    public function snapshot(int $actor, int $position): array
    {
        return $this->transaction(function() use ($actor,$position): array {
            return self::state($this->lockPosition($actor,$position,'read'));
        });
    }

    /** Existing receipt-held stock only. Policy and physical lot evidence must
     * be resolved by trusted local server adapters, never supplied by a browser.
     * Released/returned/general stock cannot be reconstructed as dated lots. */
    public function previewReceiptPick(int $actor,int $project,int $line,int $position,int $quantity,string $neededOn,
        Closure $resolvePolicy,Closure $resolveEvidence):array
    {
        self::positive($quantity);
        return $this->transaction(function()use($actor,$project,$line,$position,$quantity,$neededOn,$resolvePolicy,$resolveEvidence):array{
            $source=$this->lockLine($actor,$project,$line,'issue_material');
            $row=$this->lockPosition($actor,$position,'issue');
            $this->matchLine($row,$source);
            return $this->receiptPickPlan($actor,$project,$line,$row,$quantity,$neededOn,$resolvePolicy,$resolveEvidence);
        });
    }

    private function receiptPickPlan(int $actor,int $project,int $line,array $row,int $quantity,string $neededOn,
        Closure $resolvePolicy,Closure $resolveEvidence):array
    {
        $state=self::state($row);
        if($state['physical_milli']===null)throw new DomainException('Count warehouse before lot selection.');
        $position=$state['position_id'];$article=$state['catalogue_article_id'];
        $method=$resolvePolicy($article,$position,$actor);
        if(!is_string($method)||!in_array($method,['FIFO','FEFO'],true))throw new DomainException('Verified article picking policy unavailable.');
        $scope=['position_id'=>$position,'project_id'=>$project,'baseline_line_id'=>$line,
            'catalogue_article_id'=>$article,'revision'=>$state['revision'],'held_milli'=>0,'article_key'=>(string)$row['article_key']];
        $lots=[];
        $rows=$this->query('SELECT a.*,r.quantity_milli AS source_quantity,r.received_at,l.baseline_line_id AS source_line,
            o.project_id AS source_project,o.status FROM office_stock_receipt_allocations a
            JOIN office_work_budget_receipts r ON r.id=a.receipt_id
            JOIN office_work_budget_purchase_order_lines l ON l.id=r.order_line_id
            JOIN office_work_budget_purchase_orders o ON o.id=l.order_id
            WHERE a.position_id=? AND a.baseline_line_id=? AND a.held_milli>0 ORDER BY a.receipt_id LIMIT 1001 FOR UPDATE',[$position,$line])->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1000)throw new DomainException('Too many receipt lots for a single controlled pick.');
        foreach($rows as$lot){
            $id=self::positive($lot['receipt_id']);$held=self::positive($lot['held_milli']);
            $issued=self::num($lot['issued_milli']);$released=self::num($lot['released_milli']);
            if(self::positive($lot['project_id'])!==$project||self::positive($lot['source_project'])!==$project
                ||self::positive($lot['source_line'])!==$line||$lot['status']!=='issued'
                ||self::positive($lot['source_quantity'])!==self::positive($lot['received_milli'])
                ||self::add(self::add($held,$issued),$released)!==self::positive($lot['received_milli'])
                ||self::num($lot['returned_milli'])>$issued)throw new DomainException('Receipt lot does not reconcile to canonical purchase.');
            $scope['held_milli']=self::add($scope['held_milli'],$held);
            $evidence=$resolveEvidence($id,$position,$actor);
            if($evidence===null)$evidence=['expiry_kind'=>'unknown','expires_on'=>null,'quality_state'=>'unknown','evidence_ref'=>null];
            if(!is_array($evidence))throw new DomainException('Invalid verified lot evidence.');
            foreach(['expiry_kind','expires_on','quality_state','evidence_ref']as$field){
                if(!array_key_exists($field,$evidence))throw new DomainException('Incomplete lot evidence.');
            }
            $lots[]=['position_id'=>$position,'project_id'=>$project,'baseline_line_id'=>$line,'catalogue_article_id'=>$article,
                'article_key'=>$scope['article_key'],'lot_id'=>$id,'held_milli'=>$held,'received_at'=>$lot['received_at'],
                'expiry_kind'=>$evidence['expiry_kind'],'expires_on'=>$evidence['expires_on'],
                'quality_state'=>$evidence['quality_state'],'evidence_ref'=>$evidence['evidence_ref']];
        }
        // Verify even a missing/corrupt canonical join cannot disappear from the pick.
        $heldCheck=0;
        foreach($this->query('SELECT held_milli FROM office_stock_receipt_allocations WHERE position_id=? AND baseline_line_id=? FOR UPDATE',[$position,$line])->fetchAll(PDO::FETCH_COLUMN)as$n){
            $heldCheck=self::add($heldCheck,self::num($n));
        }
        if($heldCheck!==$scope['held_milli']||$heldCheck>$state['reserved_milli'])throw new DomainException('Receipt pick coverage is not reconciled.');
        $today=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
        return StockLotPickPlanner::plan($scope,$lots,$quantity,$method,$today,$neededOn);
    }

    /** Atomic approved multi-receipt pick; same canonical movements and audit as
     * issueReceipt. No partial posting on a shortage or stale proposal. An
     * exact retry returns all original movement results, not a second issue. */
    public function issueReceiptPick(int $actor,int $project,int $line,int $position,array $plan,string $key,string $reason,
        Closure $resolvePolicy,Closure $resolveEvidence):array
    {
        self::key($key);$reason=self::label($reason,500);
        $hash=$plan['plan_sha256']??null;$scope=$plan['scope']??null;$allocations=$plan['allocations']??null;
        if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!hash_equals($hash,StockLotPickPlanner::digest($plan))
            ||($plan['status']??null)!=='ready'||($plan['shortage_milli']??null)!==0
            ||!is_array($scope)||($scope['position_id']??null)!==$position||($scope['project_id']??null)!==$project
            ||($scope['baseline_line_id']??null)!==$line||!is_array($allocations)||!array_is_list($allocations)
            ||$allocations===[]||count($allocations)>1000||!is_string($plan['needed_on']??null)
            ||!in_array($plan['method']??null,['FIFO','FEFO'],true))throw new DomainException('Complete approved pick proposal required.');
        $quantity=$plan['requested_milli']??null;
        if(!is_int($quantity)||$quantity<1)throw new DomainException('Invalid pick quantity.');
        $total=0;$seen=[];$steps=[];
        $batch=self::digest(['receipt-pick-v1',$actor,$project,$line,$position,$hash,$reason]);
        foreach($allocations as$i=>$allocation){
            if(!is_array($allocation)||!is_int($allocation['lot_id']??null)||!is_int($allocation['quantity_milli']??null))
                throw new DomainException('Invalid pick allocation.');
            $id=self::positive($allocation['lot_id']);$qty=self::positive($allocation['quantity_milli']);
            if(isset($seen[$id]))throw new DomainException('Duplicate pick allocation.');
            $seen[$id]=true;$total=self::add($total,$qty);
            $steps[]=['receipt'=>$id,'quantity'=>$qty,'key'=>$i===0?$key:hash('sha256','office-stock-receipt-pick-v1:'.$key.':'.$i),
                'request'=>self::digest([$batch,$i,$id,$qty])];
        }
        if($total!==$quantity)throw new DomainException('Pick quantities do not reconcile.');
        return $this->transaction(function()use($actor,$project,$line,$position,$plan,$hash,$key,$reason,$quantity,$steps,$resolvePolicy,$resolveEvidence):array{
            $source=$this->lockLine($actor,$project,$line,'issue_material');
            $row=$this->lockPosition($actor,$position,'issue');$this->matchLine($row,$source);
            $prior=[];
            foreach($steps as$step){$old=$this->replay($step['key'],$step['request']);if($old!==null)$prior[]=$old;}
            if($prior!==[]){
                if(count($prior)!==count($steps))throw new DomainException('Incomplete historical pick; reconcile before retry.');
                return ['plan_sha256'=>$hash,'method'=>$plan['method'],'movements'=>$prior];
            }
            $fresh=$this->receiptPickPlan($actor,$project,$line,$row,$quantity,$plan['needed_on'],$resolvePolicy,$resolveEvidence);
            if($fresh['status']!=='ready'||!hash_equals($fresh['plan_sha256'],$hash))throw new DomainException('Lot proposal changed; review again.');
            $movements=[];
            foreach($steps as$i=>$step){
                $a=$fresh['allocations'][$i];
                $evidence=['batch_key'=>$key,'plan_sha256'=>$hash,'method'=>$fresh['method'],'step'=>$i+1,'steps'=>count($steps),
                    'issue_on'=>$fresh['issue_on'],'needed_on'=>$fresh['needed_on'],'received_at'=>$a['received_at'],
                    'expires_on'=>$a['expires_on'],'evidence_ref'=>$a['evidence_ref']];
                $movements[]=$this->moveReceiptWithinTransaction($actor,$project,$line,$position,$step['receipt'],$step['quantity'],
                    $step['key'],$reason,'issue_receipt','issue',$step['request'],$evidence);
            }
            return ['plan_sha256'=>$hash,'method'=>$fresh['method'],'movements'=>$movements];
        });
    }

    /** A physical count is an explicit event with reason, actor and expected revision. */
    public function recordCount(int $actor,int $position,int $physical,int $revision,string $key,string $reason): array
    {
        self::num($physical);self::num($revision);
        $reason=self::label($reason,500);
        $request=self::digest(['count',$actor,$position,$physical,$revision,$reason]);
        self::key($key);
        return $this->transaction(function() use ($actor,$position,$physical,$revision,$key,$reason,$request): array {
            $row=$this->lockPosition($actor,$position,'count');
            $prior=$this->replay($key,$request);
            if ($prior!==null) return $prior;
            $before=self::state($row);
            if ($before['revision']!==$revision) throw new DomainException('Stock count revision changed.');
            if ($physical<$before['reserved_milli']) throw new DomainException('Count is below active reservations; reconcile first.');
            $after=$this->saveBalance($row,$physical,$before['reserved_milli']);
            return $this->event($position,null,null,$actor,'count',$key,$request,$reason,
                ['before'=>$before,'after'=>$after]);
        });
    }

    /**
     * Reserve only currently free physical stock against a verified released
     * material line. Non-cancelled order quantities (draft AND issued, including
     * already received quantities) remain coverage, so they cannot trigger a
     * second physical allocation. Net ordinary issues remain coverage until returned.
     * Receipt-backed allocations are covered by their order less released/returned stock.
     * Prior budget commitments require reconciliation.
     */
    public function reserveAvailable(int $actor,int $project,int $line,int $position,string $key): array
    {
        return $this->transaction(function()use($actor,$project,$line,$position,$key):array{
            if (StockPurchaseControl::enabled()) StockPurchaseControl::lockProject($this->db,$project);
            return $this->reserveWithinTransaction($actor,$project,$line,$position,$key);
        });
    }

    private function reserveWithinTransaction(int $actor,int $project,int $line,int $position,string $key): array
    {
        if (!$this->db->inTransaction()) throw new DomainException('Stock transaction required.');
        self::key($key);
        $request=self::digest(['reserve',$actor,$project,$line,$position]);
        $source=$this->lockLine($actor,$project,$line,'reserve_material');
        $row=$this->lockPosition($actor,$position,'reserve');
        $this->matchLine($row,$source);
        $prior=$this->replay($key,$request);
        if ($prior!==null) return $prior;
        $before=self::state($row);
        if ($before['physical_milli']===null) throw new DomainException('Stock has not been physically counted.');
        $baseline=self::positive($source['baseline_id']);
        // Select the latest revision first. An unlocked successor must block
        // new allocation against the superseded locked revision.
        $latest=$this->one('SELECT b.id,b.locked_at FROM office_calc_work_budget_baselines b
            JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            WHERE t.office_project_id=?
            ORDER BY b.version_number DESC,b.id DESC LIMIT 1 FOR UPDATE',[$project]);
        if ($latest===null || $latest['locked_at']===null || self::positive($latest['id'])!==$baseline) {
            throw new DomainException('Only the current locked budget can reserve stock.');
        }
        $this->rejectPreviousCoverage($project,$baseline);
        $execution=MaterialIdentityReadModel::executionForBaseline($this->db,$baseline,$project);
        $physical=MaterialIdentityReadModel::physicalBasis($source,$execution,$source['stock_unit']);
        $quantity=$physical['quantity_milli'];
        if ($quantity===null) throw new DomainException('Accepted physical material quantity or unit cannot be represented exactly.');
        $existing=$this->query('SELECT position_id,project_id,held_milli,issued_milli FROM office_stock_reservations
            WHERE baseline_line_id=? FOR UPDATE',[$line])->fetchAll(PDO::FETCH_ASSOC);
        $held=0;$issued=0;$atPosition=0;
        foreach ($existing as $reservation) {
            if (self::positive($reservation['project_id'])!==$project) throw new DomainException('Reservation project mismatch.');
            $n=self::num($reservation['held_milli']);
            $held=self::add($held,$n);
            $issued=self::add($issued,self::num($reservation['issued_milli']));
            if (self::positive($reservation['position_id'])===$position) $atPosition=$n;
        }
        $orders=$this->query('SELECT l.id,l.quantity_milli,o.project_id FROM office_work_budget_purchase_order_lines l
            JOIN office_work_budget_purchase_orders o ON o.id=l.order_id
            WHERE l.baseline_line_id=? AND o.status IN (\'draft\',\'issued\') FOR UPDATE',[$line])->fetchAll(PDO::FETCH_ASSOC);
        $ordered=0;
        foreach ($orders as $order) {
            if (self::positive($order['project_id'])!==$project) throw new DomainException('Purchase coverage project mismatch.');
            $gross=self::num($order['quantity_milli']);
            $freed=0;
            foreach ($this->query('SELECT a.released_milli,a.returned_milli FROM office_stock_receipt_allocations a
                JOIN office_work_budget_receipts r ON r.id=a.receipt_id WHERE r.order_line_id=? FOR UPDATE',[self::positive($order['id'])])->fetchAll(PDO::FETCH_ASSOC) as $lot) {
                $freed=self::add($freed,self::add(self::num($lot['released_milli']),self::num($lot['returned_milli'])));
            }
            if ($freed>$gross) throw new DomainException('Freed receipt coverage exceeds order.');
            $ordered=self::add($ordered,$gross-$freed);
        }
        $covered=self::add($ordered,self::add($held,$issued));
        $uncovered=max(0,$quantity-$covered);
        $add=min($before['available_milli'],$uncovered);
        if ($add>0) $this->setReservation($position,$line,$project,self::add($atPosition,$add));
        $after=$this->saveBalance($row,$before['physical_milli'],self::add($before['reserved_milli'],$add));
        return $this->event($position,$line,$project,$actor,'reserve',$key,$request,'Vrijgegeven materiaalbehoefte',
            ['before'=>$before,'after'=>$after,'budget_milli'=>$quantity,
            'existing_order_coverage_milli'=>$ordered,'previous_reservation_milli'=>$held,'previous_issued_milli'=>$issued,
            'new_reservation_milli'=>$add,'uncovered_milli'=>$uncovered-$add,
            'overcovered_milli'=>max(0,$covered-$quantity)]);
    }

    /**
     * Atomic single released budget-line procurement, using every location
     * in the reviewed complete eligible stock scope. No browser-supplied
     * catalogue, location, price or supplier data is trusted.
     *
     * resolveScope(project,line,actor,identity) must return the server-reviewed
     * canonical catalogue_article_id, complete=true, nonempty location_ids
     * and scope_ref. An unknown position/count is NOT proof of no stock.
     * resolveOffer(article,project,line,actor,shortage) must return a reviewed
     * supplier relation, exact base-unit price, approved package and price ref.
     * Neither callback may commit or mutate business data.
     * Runtime adapters, general replenishment and grouping are separate gates.
     */
    public function reserveAndDraftForLine(
        int $actor,int $project,int $line,string $key,
        Closure $resolveScope,Closure $resolveOffer
    ): array {
        self::key($key);
        $request=self::digest(['stock-procurement',$actor,$project,$line]);
        return $this->transaction(function() use ($actor,$project,$line,$key,$request,$resolveScope,$resolveOffer): array {
            // Acquire the same project lock as the guarded legacy procurement writer.
            if (StockPurchaseControl::enabled()) StockPurchaseControl::lockProject($this->db,$project);
            $source=$this->lockLine($actor,$project,$line,'reserve_material');
            if (($this->authorizeProject)($project,$actor,'create_purchase_order',$line)!==true) {
                throw new DomainException('Purchase order access denied.');
            }
            $prior=$this->one('SELECT request_sha256,result_json FROM office_stock_procurement_actions WHERE request_key=? FOR UPDATE',[$key]);
            if ($prior!==null) {
                if (!hash_equals((string)$prior['request_sha256'],$request)) throw new DomainException('Procurement request key already used.');
                $result=json_decode((string)$prior['result_json'],true,512,JSON_THROW_ON_ERROR);
                if (!is_array($result)||!is_array($result['allocations']??null)) throw new DomainException('Invalid procurement action history.');
                foreach ($result['allocations'] as $allocation) $this->stockAcl($actor,self::positive($allocation['location_id']??null),'reserve');
                return $result;
            }
            $identity=self::identity(['article_code'=>$source['stock_code'],'specification'=>$source['stock_spec'],'unit'=>$source['stock_unit']]);
            $articleKey=self::digest($identity);
            $scope=$resolveScope($project,$line,$actor,array_combine(['article_code','specification','unit'],$identity));
            if (!is_array($scope)||($scope['complete']??null)!==true||!is_array($scope['location_ids']??null)
                ||!array_is_list($scope['location_ids'])||$scope['location_ids']===[]||!is_string($scope['scope_ref']??null)) {
                throw new DomainException('Complete reviewed eligible stock scope required.');
            }
            $scopeRef=self::label($scope['scope_ref'],190);
            $article=self::positive($scope['catalogue_article_id']??null);
            $resolved=($this->resolveCatalogueArticle)($article,$actor);
            if (!is_array($resolved)||($resolved['catalogue_article_id']??null)!==$article
                ||!hash_equals($articleKey,self::digest(self::identity($resolved)))) {
                throw new DomainException('Reviewed catalogue article does not match project material.');
            }
            $locations=[];
            foreach ($scope['location_ids'] as $location) {
                if (!is_int($location)||$location<1||isset($locations[$location])) throw new DomainException('Invalid or duplicate stock scope location.');
                $locations[$location]=$location;
            }
            ksort($locations,SORT_NUMERIC);
            $positions=[];
            // Lock each eligible location before looking up its exact position.
            // Registration of a position uses the same location lock.
            foreach ($locations as $location) {
                $this->stockAcl($actor,$location,'reserve');
                $site=$this->one('SELECT active FROM office_stock_locations WHERE id=? FOR UPDATE',[$location]);
                if ($site===null||self::num($site['active'])!==1) throw new DomainException('Eligible stock location unavailable.');
                $position=$this->one('SELECT id FROM office_stock_positions WHERE location_id=? AND catalogue_article_id=? AND article_key=? FOR UPDATE',
                    [$location,$article,$articleKey]);
                if ($position===null) throw new DomainException('Eligible location has no verified stock position.');
                $positionId=self::positive($position['id']);
                $row=$this->lockPosition($actor,$positionId,'reserve');
                if ($row['physical_milli']===null) throw new DomainException('Eligible location has not been physically counted.');
                $positions[$location]=$positionId;
            }

            $allocations=[];$newReserved=0;$last=null;
            foreach ($positions as $location=>$position) {
                $last=$this->reserveWithinTransaction($actor,$project,$line,$position,
                    self::digest(['stock-procurement-location',$key,$position]));
                $allocated=self::num($last['new_reservation_milli']);
                $newReserved=self::add($newReserved,$allocated);
                $allocations[]=['location_id'=>$location,'position_id'=>$position,'new_reservation_milli'=>$allocated];
            }
            if ($last===null) throw new DomainException('No verified stock position.');
            $shortage=self::num($last['uncovered_milli']);
            $draft=null;$orderId=null;
            if ($shortage>0) {
                $offer=$resolveOffer($article,$project,$line,$actor,$shortage);
                if (!is_array($offer)||($offer['reviewed']??null)!==true
                    ||($offer['catalogue_article_id']??null)!==$article||($offer['price_basis']??null)!=='base_unit'
                    ||!is_string($offer['price_source_ref']??null)) {
                    throw new DomainException('Reviewed exact supplier and price mapping required.');
                }
                $supplier=self::positive($offer['supplier_relation_id']??null);
                $price=self::positive($offer['unit_price_cents']??null);
                $pack=self::positive($offer['pack_milli']??null);
                $priceRef=self::label($offer['price_source_ref'],190);
                $remainder=$shortage%$pack;
                $surplus=$remainder===0?0:$pack-$remainder;
                $purchase=self::add($shortage,$surplus);
                $orders=new PurchaseOrderService($this->db,
                    fn(int $p,int $a,string $action): bool=>($this->authorizeProject)($p,$a,$action,$line)===true);
                $orderId=$orders->createDraftWithinTransaction($project,$actor,$supplier,'STOCK-'.$key,[
                    ['baseline_line_id'=>$line,'quantity_milli'=>$purchase,'unit_price_cents'=>$price],
                ]);
                $draft=['order_id'=>$orderId,'status'=>'draft','supplier_relation_id'=>$supplier,'quantity_milli'=>$purchase,
                    'rounding_surplus_milli'=>$surplus,'pack_milli'=>$pack,'unit_price_cents'=>$price,'price_source_ref'=>$priceRef];
            }
            $result=[
                'project_id'=>$project,'baseline_line_id'=>$line,'catalogue_article_id'=>$article,
                'scope_ref'=>$scopeRef,'allocations'=>$allocations,'new_reservation_milli'=>$newReserved,
                'budget_milli'=>$last['budget_milli'],'existing_order_coverage_milli'=>$last['existing_order_coverage_milli'],
                'shortage_before_draft_milli'=>$shortage,'overcovered_before_draft_milli'=>$last['overcovered_milli'],'draft'=>$draft,
            ];
            $this->query('INSERT INTO office_stock_procurement_actions
                (request_key,request_sha256,project_id,baseline_line_id,actor_id,order_id,result_json)
                VALUES(?,?,?,?,?,?,?)',[$key,$request,$project,$line,$actor,$orderId,
                    json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            return $result;
        });
    }

    /** Explicitly release an unused reservation; a release never increases physical stock. */
    public function release(int $actor,int $project,int $line,int $position,int $quantity,string $key,string $reason): array
    {
        self::positive($quantity);self::key($key);$reason=self::label($reason,500);
        $request=self::digest(['release',$actor,$project,$line,$position,$quantity,$reason]);
        return $this->transaction(function() use ($actor,$project,$line,$position,$quantity,$key,$reason,$request): array {
            $source=$this->lockLine($actor,$project,$line,'release_material');
            $row=$this->lockPosition($actor,$position,'release');
            $this->matchLine($row,$source);
            $prior=$this->replay($key,$request);
            if ($prior!==null) return $prior;
            $before=self::state($row);
            $held=$this->one('SELECT project_id,held_milli FROM office_stock_reservations
                WHERE position_id=? AND baseline_line_id=? FOR UPDATE',[$position,$line]);
            if ($held===null || self::positive($held['project_id'])!==$project
                || self::num($held['held_milli'])<$quantity || $before['reserved_milli']<$quantity
                || $before['physical_milli']===null) throw new DomainException('Release exceeds existing reservation.');
            $this->setReservation($position,$line,$project,self::num($held['held_milli'])-$quantity);
            $after=$this->saveBalance($row,$before['physical_milli'],$before['reserved_milli']-$quantity);
            return $this->event($position,$line,$project,$actor,'release',$key,$request,$reason,
                ['before'=>$before,'after'=>$after,'released_milli'=>$quantity]);
        });
    }

    /** Issue reserved material to its project; issue is not material consumption. */
    public function issueReserved(int $actor,int $project,int $line,int $position,int $quantity,string $key,string $reason): array
    {
        return $this->moveOrdinary($actor,$project,$line,$position,$quantity,$key,$reason,false);
    }

    /** Return verified reusable material to its original position, up to net issued. */
    /** Return reusable material to free stock, or damaged material to quarantine. */
    public function returnIssued(int $actor,int $project,int $line,int $position,int $quantity,string $key,string $reason,bool $reusable,?string $evidenceRef=null): array
    {
        if(!$reusable)$this->requireQuarantineSchema();
        $evidenceRef=self::evidenceReference($evidenceRef,!$reusable);
        return $this->moveOrdinary($actor,$project,$line,$position,$quantity,$key,$reason,true,!$reusable,$evidenceRef);
    }

    private function moveOrdinary(int $actor,int $project,int $line,int $position,int $quantity,string $key,string $reason,bool $return,bool $quarantine=false,?string $evidenceRef=null): array
    {
        self::positive($quantity);self::key($key);$reason=self::label($reason,500);
        $type=$return?($quarantine?'quarantine_return':'return'):'issue';
        $request=self::digest([$type,$actor,$project,$line,$position,$quantity,$reason,$evidenceRef]);
        return $this->transaction(function() use ($actor,$project,$line,$position,$quantity,$key,$reason,$type,$request,$return,$quarantine,$evidenceRef): array {
            $source=$this->lockLine($actor,$project,$line,$return?'return_material':'issue_material');
            $row=$this->lockPosition($actor,$position,$quarantine?'quarantine_return':$type);
            $this->matchLine($row,$source);
            $prior=$this->replay($key,$request);
            if ($prior!==null) return $prior;
            $before=self::state($row);
            $allocation=$this->one('SELECT project_id,held_milli,issued_milli FROM office_stock_reservations
                WHERE position_id=? AND baseline_line_id=? FOR UPDATE',[$position,$line]);
            if ($allocation===null||self::positive($allocation['project_id'])!==$project||$before['physical_milli']===null) {
                throw new DomainException('Verified stock allocation unavailable.');
            }
            $held=self::num($allocation['held_milli']);$issued=self::num($allocation['issued_milli']);
            if ($return) {
                if ($quantity>$issued) throw new DomainException('Return exceeds net issued stock.');
                $issued-=$quantity;
                $physical=self::add($before['physical_milli'],$quantity);
                $reserved=$before['reserved_milli'];
                if($quarantine)$row['quarantined_milli']=self::add(self::num($row['quarantined_milli']??0),$quantity);
            } else {
                if ($quantity>$held||$quantity>$before['reserved_milli']||$quantity>$before['physical_milli']) {
                    throw new DomainException('Issue exceeds reserved physical stock.');
                }
                $held-=$quantity;$issued=self::add($issued,$quantity);
                $physical=$before['physical_milli']-$quantity;$reserved=$before['reserved_milli']-$quantity;
            }
            $this->query('UPDATE office_stock_reservations SET held_milli=?,issued_milli=? WHERE position_id=? AND baseline_line_id=?',
                [$held,$issued,$position,$line]);
            $after=$this->saveBalance($row,$physical,$reserved);
            return $this->event($position,$line,$project,$actor,$type,$key,$request,$reason,
                ['before'=>$before,'after'=>$after,'quantity_milli'=>$quantity,'held_milli'=>$held,'net_issued_milli'=>$issued,
                    'disposition'=>$quarantine?'quarantine':'reusable','evidence_ref'=>$evidenceRef]);
        });
    }

    /** Release repaired material to free stock, or dispose of damaged material.
     * The source project/line and optional receipt lot are reconciled to the
     * append-only quarantine movements before the balance is changed. */
    public function resolveQuarantine(int $actor,int $project,int $line,int $position,int $quantity,string $key,string $reason,string $disposition,string $evidenceRef,?int $receipt=null):array
    {
        $this->requireQuarantineSchema();
        self::positive($quantity);self::key($key);$reason=self::label($reason,500);
        $evidenceRef=self::evidenceReference($evidenceRef,true);
        if(!in_array($disposition,['release','dispose'],true)||($receipt!==null&&$receipt<1))
            throw new DomainException('Invalid quarantine disposition.');
        $type=$disposition==='release'?'quarantine_release':'quarantine_dispose';
        $request=self::digest([$type,$actor,$project,$line,$position,$quantity,$reason,$evidenceRef,$receipt]);
        return $this->transaction(function()use($actor,$project,$line,$position,$quantity,$key,$reason,$disposition,$evidenceRef,$receipt,$type,$request):array{
            $source=$this->lockLine($actor,$project,$line,'return_material');
            $row=$this->lockPosition($actor,$position,$type);
            $this->matchLine($row,$source);
            $prior=$this->replay($key,$request);
            if($prior!==null)return $prior;
            $before=self::state($row);
            if($before['physical_milli']===null||$quantity>$before['quarantined_milli'])
                throw new DomainException('Quarantine quantity unavailable.');
            $sourceQuarantine=$this->quarantineSourceBalance($position,$project,$line,$receipt);
            if($quantity>$sourceQuarantine)throw new DomainException('Disposition exceeds this project/source quarantine.');
            $physical=$before['physical_milli'];
            if($disposition==='dispose')$physical-=$quantity;
            $row['quarantined_milli']=$before['quarantined_milli']-$quantity;
            $after=$this->saveBalance($row,$physical,$before['reserved_milli']);
            return $this->event($position,$line,$project,$actor,$type,$key,$request,$reason,[
                'before'=>$before,'after'=>$after,'quantity_milli'=>$quantity,
                'receipt_id'=>$receipt,'disposition'=>$disposition,'evidence_ref'=>$evidenceRef,
                'quarantined_milli'=>$after['quarantined_milli']
            ]);
        });
    }

    private function quarantineSourceBalance(int $position,int $project,int $line,?int $receipt):int
    {
        $row=$this->one("SELECT
            COALESCE(SUM(CASE WHEN event_type IN ('quarantine_return','quarantine_receipt_return')
                THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.quantity_milli')) AS UNSIGNED) ELSE 0 END),0)
            - COALESCE(SUM(CASE WHEN event_type IN ('quarantine_release','quarantine_dispose')
                THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.quantity_milli')) AS UNSIGNED) ELSE 0 END),0) AS quantity
            FROM office_stock_events
            WHERE position_id=? AND project_id=? AND baseline_line_id=?
              AND ((? IS NULL AND (JSON_EXTRACT(result_json,'$.receipt_id') IS NULL
                    OR JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.receipt_id'))='null'))
                OR (? IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.receipt_id'))=CAST(? AS CHAR)))",
            [$position,$project,$line,$receipt,$receipt,$receipt]);
        if($row===null)return 0;
        return self::num($row['quantity']);
    }

    /**
     * Resources receives an issued project purchase into a counted warehouse,
     * dedicated to its project. Inkoop retains the single canonical receipt.
     * The server callback verifies delivery evidence, eligible location and
     * request key. Direct project deliveries do not call this method.
     * Do not activate alongside receipt disposition #2435 until its source
     * reader accounts for warehouse custody rather than treating it as onsite.
     */
    public function receiveToStock(int $actor,int $project,int $line,int $orderLine,int $position,int $quantity,string $key,string $reason,Closure $authorizeDelivery): array
    {
        self::positive($quantity);self::positive($orderLine);self::key($key);$reason=self::label($reason,500);
        $request=self::digest(['receive',$actor,$project,$line,$orderLine,$position,$quantity,$reason]);
        return $this->transaction(function() use ($actor,$project,$line,$orderLine,$position,$quantity,$key,$reason,$request,$authorizeDelivery): array {
            $source=$this->lockLine($actor,$project,$line,'receive_material');
            $row=$this->lockPosition($actor,$position,'receive');
            $this->matchLine($row,$source);
            if ($authorizeDelivery($project,$line,$orderLine,$actor,self::positive($row['location_id']),$quantity,$key)!==true) {
                throw new DomainException('Verified warehouse delivery evidence required.');
            }
            $prior=$this->replay($key,$request);
            if ($prior!==null) return $prior;
            $before=self::state($row);
            if ($before['physical_milli']===null) throw new DomainException('Count warehouse before recording deliveries.');
            $order=$this->one('SELECT l.baseline_line_id,o.project_id,o.status FROM office_work_budget_purchase_order_lines l
                JOIN office_work_budget_purchase_orders o ON o.id=l.order_id WHERE l.id=? FOR UPDATE',[$orderLine]);
            if ($order===null||self::positive($order['baseline_line_id'])!==$line||self::positive($order['project_id'])!==$project||$order['status']!=='issued') {
                throw new DomainException('Receipt order line does not match released project material.');
            }
            $receipt=new PurchaseReceiptService($this->db,
                fn(int $p,int $a,string $action): bool=>($this->authorizeProject)($p,$a,$action,$line)===true);
            // Existing receipt building/zone fields preserve budget allocation,
            // not the physical warehouse location (recorded in receipt allocation).
            $result=$receipt->receiveWithinTransaction($project,$orderLine,$actor,$quantity,$key,
                $source['stock_building_id']===null?null:self::positive($source['stock_building_id']),
                $source['stock_zone_id']===null?null:self::positive($source['stock_zone_id']));
            if ($result['created']!==true) throw new DomainException('Existing receipt cannot be silently reclassified into stock.');
            $id=self::positive($result['receipt_id']);
            $this->query('INSERT INTO office_stock_receipt_allocations
                (receipt_id,position_id,baseline_line_id,project_id,received_milli,held_milli) VALUES(?,?,?,?,?,?)',
                [$id,$position,$line,$project,$quantity,$quantity]);
            $after=$this->saveBalance($row,self::add($before['physical_milli'],$quantity),self::add($before['reserved_milli'],$quantity));
            return $this->event($position,$line,$project,$actor,'receive',$key,$request,$reason,
                ['before'=>$before,'after'=>$after,'receipt_id'=>$id,'order_line_id'=>$orderLine,
                    'quantity_milli'=>$quantity,'held_milli'=>$quantity]);
        });
    }

    public function issueReceipt(int $actor,int $project,int $line,int $position,int $receipt,int $quantity,string $key,string $reason): array
    {
        return $this->moveReceipt($actor,$project,$line,$position,$receipt,$quantity,$key,$reason,'issue_receipt');
    }

    public function releaseReceipt(int $actor,int $project,int $line,int $position,int $receipt,int $quantity,string $key,string $reason): array
    {
        return $this->moveReceipt($actor,$project,$line,$position,$receipt,$quantity,$key,$reason,'release_receipt');
    }

    /** Return reusable receipt material to stock, or damaged material to quarantine. */
    public function returnReceipt(int $actor,int $project,int $line,int $position,int $receipt,int $quantity,string $key,string $reason,bool $reusable,?string $evidenceRef=null): array
    {
        if(!$reusable)$this->requireQuarantineSchema();
        $evidenceRef=self::evidenceReference($evidenceRef,!$reusable);
        return $this->moveReceipt($actor,$project,$line,$position,$receipt,$quantity,$key,$reason,
            $reusable?'return_receipt':'quarantine_receipt_return',$evidenceRef);
    }

    private function moveReceipt(int $actor,int $project,int $line,int $position,int $receipt,int $quantity,string $key,string $reason,string $type,?string $evidenceRef=null): array
    {
        self::positive($receipt);self::positive($quantity);self::key($key);$reason=self::label($reason,500);
        $evidenceRef=self::evidenceReference($evidenceRef,$type==='quarantine_receipt_return');
        $action=match($type){'issue_receipt'=>'issue','release_receipt'=>'release','return_receipt','quarantine_receipt_return'=>'return',default=>throw new DomainException('Invalid receipt movement.')};
        $request=self::digest([$type,$actor,$project,$line,$position,$receipt,$quantity,$reason,$evidenceRef]);
        return $this->transaction(fn():array=>$this->moveReceiptWithinTransaction($actor,$project,$line,$position,$receipt,$quantity,$key,$reason,$type,$action,$request,null,$evidenceRef));
    }

    private function moveReceiptWithinTransaction(int $actor,int $project,int $line,int $position,int $receipt,int $quantity,
        string $key,string $reason,string $type,string $action,string $request,?array $pick=null,?string $evidenceRef=null):array
    {
        if(!$this->db->inTransaction())throw new DomainException('Existing stock transaction required.');
            $source=$this->lockLine($actor,$project,$line,$action.'_material');
            $row=$this->lockPosition($actor,$position,$type==='quarantine_receipt_return'?'quarantine_return':$action);
            $this->matchLine($row,$source);
            $prior=$this->replay($key,$request);
            if ($prior!==null) return $prior;
            $before=self::state($row);
            $lot=$this->one('SELECT a.*,r.quantity_milli AS source_quantity,l.baseline_line_id AS source_line,o.project_id AS source_project,o.status
                FROM office_stock_receipt_allocations a JOIN office_work_budget_receipts r ON r.id=a.receipt_id
                JOIN office_work_budget_purchase_order_lines l ON l.id=r.order_line_id JOIN office_work_budget_purchase_orders o ON o.id=l.order_id
                WHERE a.receipt_id=? FOR UPDATE',[$receipt]);
            if ($lot===null||self::positive($lot['position_id'])!==$position||self::positive($lot['baseline_line_id'])!==$line
                ||self::positive($lot['project_id'])!==$project||self::positive($lot['source_project'])!==$project
                ||self::positive($lot['source_line'])!==$line||$lot['status']!=='issued'||$before['physical_milli']===null
                ||self::positive($lot['source_quantity'])!==self::positive($lot['received_milli'])) {
                throw new DomainException('Verified project warehouse receipt unavailable.');
            }
            $held=self::num($lot['held_milli']);$issued=self::num($lot['issued_milli']);
            $released=self::num($lot['released_milli']);$returned=self::num($lot['returned_milli']);
            if (self::add(self::add($held,$issued),$released)!==self::positive($lot['received_milli'])||$returned>$issued) {
                throw new DomainException('Receipt allocation does not reconcile.');
            }
            $physical=$before['physical_milli'];$reserved=$before['reserved_milli'];
            if ($action==='return') {
                if ($quantity>$issued-$returned) throw new DomainException('Return exceeds receipt stock issued to project.');
                $returned=self::add($returned,$quantity);$physical=self::add($physical,$quantity);
                if($type==='quarantine_receipt_return')
                    $row['quarantined_milli']=self::add(self::num($row['quarantined_milli']??0),$quantity);
            } else {
                if ($quantity>$held||$quantity>$reserved||$quantity>$physical) throw new DomainException('Movement exceeds receipt stock held.');
                $held-=$quantity;$reserved-=$quantity;
                if ($action==='issue') {$issued=self::add($issued,$quantity);$physical-=$quantity;}
                else $released=self::add($released,$quantity);
            }
            $this->query('UPDATE office_stock_receipt_allocations SET held_milli=?,issued_milli=?,released_milli=?,returned_milli=? WHERE receipt_id=?',
                [$held,$issued,$released,$returned,$receipt]);
            $after=$this->saveBalance($row,$physical,$reserved);
            $result=['before'=>$before,'after'=>$after,'receipt_id'=>$receipt,'quantity_milli'=>$quantity,
                'held_milli'=>$held,'issued_milli'=>$issued,'released_milli'=>$released,'returned_milli'=>$returned,
                'disposition'=>$type==='quarantine_receipt_return'?'quarantine':($action==='return'?'reusable':$action),
                'evidence_ref'=>$evidenceRef];
            if($pick!==null)$result['lot_pick']=$pick;
            return $this->event($position,$line,$project,$actor,$type,$key,$request,$reason,$result);
    }

    private function rejectPreviousCoverage(int $project,int $baseline): void
    {
        $old=$this->one('SELECT r.baseline_line_id FROM office_stock_reservations r
            JOIN office_calc_work_budget_lines l ON l.id=r.baseline_line_id
            WHERE r.project_id=? AND l.baseline_id<>? AND (r.held_milli>0 OR r.issued_milli>0) LIMIT 1 FOR UPDATE',[$project,$baseline]);
        $orders=$this->one('SELECT l.id FROM office_work_budget_purchase_order_lines l
            JOIN office_work_budget_purchase_orders o ON o.id=l.order_id
            JOIN office_calc_work_budget_lines b ON b.id=l.baseline_line_id
            WHERE o.project_id=? AND b.baseline_id<>? AND o.status IN (\'draft\',\'issued\') LIMIT 1 FOR UPDATE',
            [$project,$baseline]);
        if ($old!==null || $orders!==null) throw new DomainException('Previous budget material coverage requires reconciliation.');
    }

    private function lockLine(int $actor,int $project,int $line,string $action): array
    {
        self::positive($actor);self::positive($project);self::positive($line);
        if (($this->authorizeProject)($project,$actor,$action,$line)!==true) throw new DomainException('Project material access denied.');
        $row=$this->one('SELECT l.*,b.locked_at,t.office_project_id,
                m.article_code AS stock_code,m.specification AS stock_spec,m.unit AS stock_unit,
                m.building_id AS stock_building_id,m.zone_id AS stock_zone_id
            FROM office_calc_work_budget_lines l
            JOIN office_calc_work_budget_baselines b ON b.id=l.baseline_id
            JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            JOIN office_work_budget_material_identity m ON m.baseline_line_id=l.id
            WHERE l.id=? FOR UPDATE',[$line]);
        if ($row===null || $row['locked_at']===null || $row['cost_type']!=='material'
            || self::positive($row['office_project_id'])!==$project) throw new DomainException('Verified locked project material unavailable.');
        return $row;
    }

    private function matchLine(array $position,array $source): void
    {
        $identity=self::identity(['article_code'=>$source['stock_code'],'specification'=>$source['stock_spec'],'unit'=>$source['stock_unit']]);
        if (!hash_equals((string)$position['article_key'],self::digest($identity))) throw new DomainException('Stock identity does not match the exact project material.');
    }

    private function lockPosition(int $actor,int $position,string $action): array
    {
        self::positive($position);
        // All changes to the balance and its allocations take this row lock.
        $row=$this->one('SELECT * FROM office_stock_positions WHERE id=? FOR UPDATE',[$position]);
        if ($row===null) throw new DomainException('Stock position unavailable.');
        $location=self::positive($row['location_id']);
        $this->stockAcl($actor,$location,$action);
        $site=$this->one('SELECT active FROM office_stock_locations WHERE id=?',[$location]);
        if ($site===null || self::num($site['active'])!==1) throw new DomainException('Stock location unavailable.');
        if (!hash_equals((string)$row['article_key'],self::digest(self::identity($row)))) throw new DomainException('Stock identity is not reconciled.');
        $state=self::state($row);
        $held=0;
        foreach ($this->query('SELECT held_milli FROM office_stock_reservations WHERE position_id=? FOR UPDATE',[$position])->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $held=self::add($held,self::num($n));
        }
        foreach ($this->query('SELECT held_milli FROM office_stock_receipt_allocations WHERE position_id=? FOR UPDATE',[$position])->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $held=self::add($held,self::num($n));
        }
        if ($held!==$state['reserved_milli']) throw new DomainException('Stock reservations do not reconcile to balance.');
        if($this->quarantineSchemaAvailable){
            $quarantine=$this->one("SELECT
                COALESCE(SUM(CASE WHEN event_type IN ('quarantine_return','quarantine_receipt_return')
                    THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.quantity_milli')) AS UNSIGNED) ELSE 0 END),0)
                - COALESCE(SUM(CASE WHEN event_type IN ('quarantine_release','quarantine_dispose')
                    THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.quantity_milli')) AS UNSIGNED) ELSE 0 END),0) AS quantity
                FROM office_stock_events WHERE position_id=?",[$position]);
            if ($quarantine===null||self::num($quarantine['quantity'])!==$state['quarantined_milli'])
                throw new DomainException('Stock quarantine events do not reconcile to balance.');
        }elseif($state['quarantined_milli']!==0){
            throw new DomainException('Quarantine schema is unavailable for a nonzero balance.');
        }
        return $row;
    }

    private function setReservation(int $position,int $line,int $project,int $held): void
    {
        $this->query('INSERT INTO office_stock_reservations(position_id,baseline_line_id,project_id,held_milli)
            VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE held_milli=VALUES(held_milli)',[$position,$line,$project,$held]);
    }

    private function saveBalance(array $row,int $physical,int $reserved): array
    {
        $quarantined=self::num($row['quarantined_milli']??0);
        if (self::add($reserved,$quarantined)>$physical) throw new DomainException('Insufficient physical stock.');
        $revision=self::add(self::num($row['revision']),1);
        if($this->quarantineSchemaAvailable){
            $q=$this->query('UPDATE office_stock_positions SET physical_milli=?,reserved_milli=?,quarantined_milli=?,revision=? WHERE id=? AND revision=?',
                [$physical,$reserved,$quarantined,$revision,self::positive($row['id']),self::num($row['revision'])]);
        }else{
            if($quarantined!==0)throw new DomainException('Quarantine balance exists but its schema is unavailable.');
            $q=$this->query('UPDATE office_stock_positions SET physical_milli=?,reserved_milli=?,revision=? WHERE id=? AND revision=?',
                [$physical,$reserved,$revision,self::positive($row['id']),self::num($row['revision'])]);
        }
        if ($q->rowCount()!==1) throw new DomainException('Stock revision changed.');
        return self::state(array_replace($row,['physical_milli'=>$physical,'reserved_milli'=>$reserved,'quarantined_milli'=>$quarantined,'revision'=>$revision]));
    }

    private function replay(string $key,string $request): ?array
    {
        $row=$this->one('SELECT request_sha256,result_json FROM office_stock_events WHERE request_key=? FOR UPDATE',[$key]);
        if ($row===null) return null;
        if (!hash_equals((string)$row['request_sha256'],$request)) throw new DomainException('Stock request key already used for a different operation.');
        $result=json_decode((string)$row['result_json'],true,512,JSON_THROW_ON_ERROR);
        if (!is_array($result)) throw new DomainException('Invalid stock event history.');
        return $result;
    }

    private function event(int $position,?int $line,?int $project,int $actor,string $type,string $key,string $request,string $reason,array $result): array
    {
        $this->query('INSERT INTO office_stock_events
            (position_id,baseline_line_id,project_id,actor_id,event_type,request_key,request_sha256,reason,result_json)
            VALUES(?,?,?,?,?,?,?,?,?)',[$position,$line,$project,$actor,$type,$key,$request,$reason,
                json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        return $result;
    }

    private static function state(array $row): array
    {
        $physical=$row['physical_milli']===null?null:self::num($row['physical_milli']);
        $reserved=self::num($row['reserved_milli']);
        $quarantined=self::num($row['quarantined_milli']??0);
        if (($physical===null && ($reserved!==0||$quarantined!==0))
            || ($physical!==null && self::add($reserved,$quarantined)>$physical)) throw new DomainException('Invalid stock balance.');
        return [
            'position_id'=>self::positive($row['id']),'location_id'=>self::positive($row['location_id']),
            'catalogue_article_id'=>self::positive($row['catalogue_article_id']),
            'article_code'=>$row['article_code'],'specification'=>$row['specification'],'unit'=>$row['unit'],
            'physical_milli'=>$physical,'reserved_milli'=>$reserved,'quarantined_milli'=>$quarantined,
            'available_milli'=>$physical===null?null:$physical-$reserved-$quarantined,
            'revision'=>self::num($row['revision']),
        ];
    }

    private function stockAcl(int $actor,?int $location,string $action): void
    {
        self::positive($actor);
        if (($this->authorizeStock)($actor,$location,$action)!==true) throw new DomainException('Stock access denied.');
    }

    private function transaction(Closure $operation): mixed
    {
        if ($this->db->inTransaction()) throw new DomainException('Stock service owns its transaction.');
        $this->db->beginTransaction();
        try {
            $result=$operation();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function query(string $sql,array $parameters): \PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($parameters);return $q;
    }

    private function one(string $sql,array $parameters): ?array
    {
        $row=$this->query($sql,$parameters)->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    private static function identity(array $row): array
    {
        foreach (['article_code','specification','unit'] as $field) {
            if (!is_string($row[$field]??null)) throw new DomainException('Missing reviewed material identity.');
        }
        return [strtoupper(self::label($row['article_code'],191)),self::label($row['specification'],500),self::label($row['unit'],32)];
    }

    private static function label(string $value,int $max): string
    {
        $value=trim($value);
        if ($value==='' || !mb_check_encoding($value,'UTF-8') || mb_strlen($value,'UTF-8')>$max
            || preg_match('/[\x00-\x1f\x7f]/',$value)) throw new DomainException('Invalid stock label or reason.');
        return $value;
    }

    private static function num(mixed $value): int
    {
        if (!is_int($value) && !is_string($value)) throw new DomainException('Invalid stock quantity.');
        $v=(string)$value;
        if (!preg_match('/^(0|[1-9][0-9]*)$/D',$v)) throw new DomainException('Invalid stock quantity.');
        $n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if (!is_int($n)) throw new DomainException('Stock quantity overflow.');
        return $n;
    }

    private static function positive(mixed $value): int
    {
        $n=self::num($value);if ($n===0) throw new DomainException('Invalid stock reference.');return $n;
    }

    private static function add(int $a,int $b): int
    {
        if ($b>PHP_INT_MAX-$a) throw new DomainException('Stock total overflow.');
        return $a+$b;
    }

    private static function key(string $key): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D',$key)) throw new DomainException('Invalid stock request key.');
    }

    private static function digest(array $data): string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
}
