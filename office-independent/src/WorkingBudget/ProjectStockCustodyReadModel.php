<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DomainException;
use PDO;
use Brebo\Office\Finance\OfficeFinanceAccess;
use Brebo\Office\Project\OfficeNativeProjectAccess;
use Brebo\Office\Resources\OfficeStockWorkspace;

require_once __DIR__.'/MaterialIdentityReadModel.php';
require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
require_once dirname(__DIR__).'/Resources/OfficeStockWorkspace.php';

/** Read-only project custody evidence from the single Resources stock ledger.
 * Issue and reusable return are NOT evidence of installation or consumption.
 * Reconcile current allocations against append-only movement events.
 * Never mutate stock, the accepted budget, costs or the knowledge register.
 */
final class ProjectStockCustodyReadModel
{
    public function __construct(private readonly PDO $db) {}

    public function forProject(int $actor,int $project): ?array
    {
        if ($actor<1||$project<1||!OfficeStockWorkspace::enabled()
            ||getenv('OFFICE_TEST_WORK_BUDGET_PANEL_ENABLED')!=='enabled'
            ||$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->db->inTransaction()) throw new DomainException('Stock custody unavailable.');
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $this->db->beginTransaction();
        try {
            if (!(new OfficeNativeProjectAccess($this->db))->canRead($actor,$project)
                ||!(new OfficeFinanceAccess($this->db,(string)$actor))->allows()
                ||!OfficeStockWorkspace::allows($this->db,$actor,'read')) {
                throw new DomainException('Stock custody access denied.');
            }
            OfficeStockWorkspace::verifySchema($this->db);
            $result=$this->read($project);
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function read(int $project): ?array
    {
        $q=$this->db->prepare('SELECT b.id,b.version_number,b.locked_at FROM office_calc_work_budget_baselines b
            JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            WHERE t.office_project_id=? ORDER BY b.version_number DESC,b.id DESC LIMIT 1');
        $q->execute([$project]);$baseline=$q->fetch(PDO::FETCH_ASSOC);
        if ($baseline===false) return null;
        if (empty($baseline['locked_at'])) throw new DomainException('Latest budget is not locked.');
        $baselineId=self::num($baseline['id'],true);
        $material=(new MaterialIdentityReadModel($this->db))->forBaseline($baselineId);
        $bySource=[];
        foreach ($material['groups'] as $group) foreach ($group['allocations'] as $a) {
            $code=$a['source_line_id'];
            if (isset($bySource[$code])) throw new DomainException('Duplicate stock material source.');
            $bySource[$code]=[
                'source_line_id'=>$code,'article_code'=>$group['article_code'],'specification'=>$group['specification'],
                'unit'=>$group['unit'],'budget_milli'=>$a['quantity_milli'],'reserved_milli'=>0,
                'warehouse_received_milli'=>0,'issued_milli'=>0,'returned_milli'=>0,'net_issued_milli'=>0,
                'released_receipt_milli'=>0,'has_stock_evidence'=>false,
                'actual_consumption_milli'=>null,'actual_consumption_cost_cents'=>null,
            ];
        }
        $items=[];
        foreach ($this->rows('SELECT id,source_line_id FROM office_calc_work_budget_lines WHERE baseline_id=? AND cost_type=\'material\' ORDER BY id LIMIT 10001',[$baselineId]) as $line) {
            $code=(string)$line['source_line_id'];
            if (isset($bySource[$code])) {
                $items[self::num($line['id'],true)]=$bySource[$code];
                unset($bySource[$code]);
            }
        }
        if ($bySource!==[]) throw new DomainException('Accepted stock material source missing.');
        $history=[];
        $joins=' LEFT JOIN office_calc_work_budget_lines l ON l.id=a.baseline_line_id
            LEFT JOIN office_calc_work_budget_baselines b ON b.id=l.baseline_id
            LEFT JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            LEFT JOIN office_stock_positions p ON p.id=a.position_id ';
        $columns='a.*,l.baseline_id AS line_baseline,l.cost_type AS line_cost,t.office_project_id AS line_project,
            b.locked_at AS line_locked,p.article_key AS position_key,p.article_code AS position_code,
            p.specification AS position_spec,p.unit AS position_unit';
        $scope=' WHERE (a.project_id=? OR t.office_project_id=?) ';
        $ordinary=[];$receipts=[];
        foreach ($this->rows('SELECT '.$columns.' FROM office_stock_reservations a'.$joins.$scope.
            'ORDER BY a.position_id,a.baseline_line_id LIMIT 10001',[$project,$project]) as $raw) {
            $line=self::scope($raw,$project,$baselineId,$items,$history);
            if ($line===null) continue;
            $key=self::num($raw['position_id'],true).':'.$line;
            if (isset($ordinary[$key])) throw new DomainException('Duplicate ordinary allocation.');
            $ordinary[$key]=['line'=>$line,'expected'=>self::num($raw['issued_milli']),'gross'=>0,'returned'=>0];
            self::increment($items[$line],'reserved_milli',self::num($raw['held_milli']));
            $items[$line]['has_stock_evidence']=true;
        }
        $receiptJoins=' LEFT JOIN office_work_budget_receipts r ON r.id=a.receipt_id
            LEFT JOIN office_work_budget_purchase_order_lines ol ON ol.id=r.order_line_id
            LEFT JOIN office_work_budget_purchase_orders o ON o.id=ol.order_id ';
        foreach ($this->rows('SELECT '.$columns.',r.quantity_milli AS source_qty,r.order_line_id AS source_order_line,
            ol.baseline_line_id AS source_line,o.project_id AS source_project,o.status AS source_status
            FROM office_stock_receipt_allocations a'.$joins.$receiptJoins.$scope.'ORDER BY a.receipt_id LIMIT 10001',[$project,$project]) as $raw) {
            $line=self::scope($raw,$project,$baselineId,$items,$history);
            if ($line===null) continue;
            $id=self::num($raw['receipt_id'],true);$received=self::num($raw['received_milli'],true);
            $held=self::num($raw['held_milli']);$issued=self::num($raw['issued_milli']);
            $released=self::num($raw['released_milli']);$returned=self::num($raw['returned_milli']);
            if (isset($receipts[$id])||self::num($raw['source_qty'],true)!==$received
                ||self::num($raw['source_line'],true)!==$line||self::num($raw['source_project'],true)!==$project
                ||$raw['source_status']!=='issued'||self::add(self::add($held,$issued),$released)!==$received||$returned>$issued) {
                throw new DomainException('Warehouse receipt allocation is inconsistent.');
            }
            $receipts[$id]=['line'=>$line,'position'=>self::num($raw['position_id'],true),
                'order_line'=>self::num($raw['source_order_line'],true),'received'=>$received,
                'expected'=>[$held,$issued,$released,$returned],
                'seen_receive'=>false,'held'=>0,'gross'=>0,'released'=>0,'returned'=>0];
            self::increment($items[$line],'reserved_milli',$held);
            self::increment($items[$line],'warehouse_received_milli',$received);
            self::increment($items[$line],'released_receipt_milli',$released);
            $items[$line]['has_stock_evidence']=true;
        }
        $events=$this->rows('SELECT '.$columns.' FROM office_stock_events a'.$joins.$scope.
            'AND a.event_type IN (\'issue\',\'return\',\'receive\',\'issue_receipt\',\'release_receipt\',\'return_receipt\') ORDER BY a.id LIMIT 10001',[$project,$project]);
        foreach ($events as $event) {
            $line=self::scope($event,$project,$baselineId,$items,$history);
            if ($line===null) continue;
            if (!preg_match('/^[a-f0-9]{64}$/D',(string)$event['request_key'])
                ||!preg_match('/^[a-f0-9]{64}$/D',(string)$event['request_sha256'])
                ||self::num($event['actor_id'],true)<1) throw new DomainException('Stock event audit identity is invalid.');
            $position=self::num($event['position_id'],true);
            $data=json_decode((string)$event['result_json'],true,64,JSON_THROW_ON_ERROR);
            if (!is_array($data)) throw new DomainException('Stock event result is invalid.');
            $kind=(string)$event['event_type'];
            $quantity=self::num($data['quantity_milli']??null,true);
            self::movement($data,$kind,$quantity);
            if (self::num($data['before']['position_id']??null,true)!==$position
                ||self::num($data['after']['position_id']??null,true)!==$position
                ||self::identity($data['before'])!==$event['position_key']
                ||self::identity($data['after'])!==$event['position_key']) throw new DomainException('Stock event position evidence differs.');
            if ($kind==='issue'||$kind==='return') {
                $key=$position.':'.$line;
                if (!isset($ordinary[$key])) throw new DomainException('Stock event has no canonical ordinary allocation.');
                $r=&$ordinary[$key];
                self::increment($r,$kind==='issue'?'gross':'returned',$quantity);
                if ($r['returned']>$r['gross']||self::num($data['net_issued_milli']??null)!==$r['gross']-$r['returned']) {
                    throw new DomainException('Ordinary issue history does not reconcile.');
                }
                unset($r);continue;
            }
            $receipt=self::num($data['receipt_id']??null,true);
            if (!isset($receipts[$receipt])||$receipts[$receipt]['position']!==$position||$receipts[$receipt]['line']!==$line) {
                throw new DomainException('Receipt event has no matching allocation.');
            }
            $r=&$receipts[$receipt];
            if ($kind==='receive') {
                if ($r['seen_receive']||$quantity!==$r['received']
                    ||self::num($data['order_line_id']??null,true)!==$r['order_line']
                    ||self::num($data['held_milli']??null)!==$quantity) throw new DomainException('Warehouse receipt history differs.');
                $r['seen_receive']=true;$r['held']=$quantity;
            } else {
                if (!$r['seen_receive']) throw new DomainException('Receipt movement without receipt.');
                if ($kind==='return_receipt') self::increment($r,'returned',$quantity);
                else {
                    if ($quantity>$r['held']) throw new DomainException('Receipt movement exceeds held quantity.');
                    $r['held']-=$quantity;
                    self::increment($r,$kind==='issue_receipt'?'gross':'released',$quantity);
                }
                if ($r['returned']>$r['gross']||[self::num($data['held_milli']??null),self::num($data['issued_milli']??null),
                    self::num($data['released_milli']??null),self::num($data['returned_milli']??null)]
                    !==[$r['held'],$r['gross'],$r['released'],$r['returned']]) throw new DomainException('Receipt movement history differs.');
            }
            unset($r);
        }
        foreach ($ordinary as $r) {
            if ($r['gross']-$r['returned']!==$r['expected']) throw new DomainException('Ordinary allocation differs from its issue history.');
            self::totals($items[$r['line']],$r['gross'],$r['returned']);
        }
        foreach ($receipts as $r) {
            if (!$r['seen_receive']||[$r['held'],$r['gross'],$r['released'],$r['returned']]!==$r['expected']) {
                throw new DomainException('Receipt allocation differs from its history.');
            }
            self::totals($items[$r['line']],$r['gross'],$r['returned']);
        }
        return ['project_id'=>$project,'baseline_id'=>$baselineId,'baseline_version'=>self::num($baseline['version_number'],true),
            'rows'=>array_values($items),'unmatched_count'=>count($material['unmatched']),
            'historical_baseline_count'=>count($history),'complete_consumption_proven'=>false];
    }

    private function rows(string $sql,array $parameters): array
    {
        $q=$this->db->prepare($sql);$q->execute($parameters);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>10000) throw new DomainException('Stock custody scope incomplete.');
        return $rows;
    }

    private static function scope(array $row,int $project,int $baseline,array $items,array &$history): ?int
    {
        if (self::num($row['project_id']??null,true)!==$project||self::num($row['line_project']??null,true)!==$project
            ||$row['line_cost']!=='material'||empty($row['line_locked'])) throw new DomainException('Stock source project or budget differs.');
        $sourceBaseline=self::num($row['line_baseline'],true);
        if ($sourceBaseline!==$baseline) {$history[$sourceBaseline]=true;return null;}
        $line=self::num($row['baseline_line_id'],true);
        if (!isset($items[$line])||!is_string($row['position_key'])
            ||self::identity($items[$line])!==$row['position_key']
            ||self::identity(['article_code'=>$row['position_code'],'specification'=>$row['position_spec'],'unit'=>$row['position_unit']])!==$row['position_key']) {
            throw new DomainException('Stock identity differs from accepted physical material.');
        }
        return $line;
    }

    private static function movement(array $data,string $kind,int $quantity): void
    {
        $before=$data['before']??null;$after=$data['after']??null;
        if (!is_array($before)||!is_array($after)
            ||self::num($before['position_id']??null,true)!==self::num($after['position_id']??null,true)) {
            throw new DomainException('Stock movement before/after evidence missing.');
        }
        $bp=self::num($before['physical_milli']??null);$br=self::num($before['reserved_milli']??null);
        $ap=self::num($after['physical_milli']??null);$ar=self::num($after['reserved_milli']??null);
        if (self::num($after['revision']??null)!==self::add(self::num($before['revision']??null),1)) {
            throw new DomainException('Stock movement revision does not advance exactly once.');
        }
        if ($kind==='receive') {
            $expected=[self::add($bp,$quantity),self::add($br,$quantity)];
        } elseif ($kind==='issue'||$kind==='issue_receipt') {
            if ($quantity>$bp||$quantity>$br) throw new DomainException('Stock issue exceeds recorded custody.');
            $expected=[$bp-$quantity,$br-$quantity];
        } elseif ($kind==='return'||$kind==='return_receipt') {
            $expected=[self::add($bp,$quantity),$br];
        } elseif ($kind==='release_receipt') {
            if ($quantity>$br) throw new DomainException('Stock release exceeds recorded custody.');
            $expected=[$bp,$br-$quantity];
        } else {
            throw new DomainException('Unknown stock custody event.');
        }
        if ([$ap,$ar]!==$expected) throw new DomainException('Stock movement quantity differs from its balance evidence.');
    }

    private static function identity(array $row): string
    {
        foreach (['article_code','specification','unit'] as $field)
            if (!is_string($row[$field]??null)||trim($row[$field])==='') throw new DomainException('Stock material identity missing.');
        return hash('sha256',json_encode([strtoupper(trim($row['article_code'])),trim($row['specification']),trim($row['unit'])],
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    private static function num(mixed $value,bool $positive=false): int
    {
        if ((!is_int($value)&&!is_string($value))||!preg_match('/^(0|[1-9][0-9]*)$/D',(string)$value)
            ||($n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$positive?1:0]]))===false) {
            throw new DomainException('Invalid stock quantity or reference.');
        }
        return $n;
    }

    private static function add(int $a,int $b): int
    {
        if ($a<0||$b<0||$b>PHP_INT_MAX-$a) throw new DomainException('Stock quantity overflow.');
        return $a+$b;
    }

    private static function increment(array &$row,string $field,int $amount): void
    {
        $row[$field]=self::add($row[$field],$amount);
    }

    private static function totals(array &$row,int $gross,int $returned): void
    {
        self::increment($row,'issued_milli',$gross);
        self::increment($row,'returned_milli',$returned);
        self::increment($row,'net_issued_milli',$gross-$returned);
    }

    public static function render(?array $data): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section class="office-material-procurement" aria-label="Materiaalnacalculatie"><h3>Materiaalnacalculatie - voorraadpositie</h3>';
        if ($data===null) return $html.'<p>Geen vergrendelde werkbegroting.</p></section>';
        $html.='<p>Werkbegroting #'.$e($data['baseline_id']).' versie '.$e($data['baseline_version']).'. Actuele centrale magazijnregistraties; geen historische peildatum of bewijs van verbruik.</p>';
        if ($data['historical_baseline_count']>0) $html.='<p role="status">Voorraadregistraties uit eerdere begrotingen zijn apart gehouden ('.$e($data['historical_baseline_count']).' begrotingen).</p>';
        if ($data['unmatched_count']>0) $html.='<p role="status">Niet vergelijkbare materiaalregels: '.$e($data['unmatched_count']).'. Geen volledige materiaaldekking vastgesteld.</p>';
        if ($data['rows']===[]) return $html.'<p>Geen vergelijkbare fysieke materiaalregels.</p></section>';
        $html.='<table><thead><tr><th>Begrotingsregel / artikel</th><th>Eenheid</th><th>Begroot</th><th>Magazijn ontvangen</th><th>Gereserveerd</th><th>Uitgegeven</th><th>Retour</th><th>Ontvangst vrijgegeven</th><th>Netto uitgegeven</th><th>Werkelijk verbruik</th></tr></thead><tbody>';
        foreach ($data['rows'] as $row) {
            $html.='<tr><th scope="row">'.$e($row['source_line_id']).' - '.$e($row['article_code']).' '.$e($row['specification']).'</th><td>'.$e($row['unit']).'</td><td>'.$e(OfficeStockWorkspace::format($row['budget_milli'])).'</td>';
            foreach (['warehouse_received_milli','reserved_milli','issued_milli','returned_milli','released_receipt_milli','net_issued_milli'] as $field)
                $html.='<td>'.$e($row['has_stock_evidence']?OfficeStockWorkspace::format($row[$field]):'Niet geregistreerd').'</td>';
            $html.='<td>Niet vastgesteld</td></tr>';
        }
        return $html.'</tbody></table><p>Netto uitgegeven is uitgifte min herbruikbare retour, niet werkelijk verwerkt materiaal. Vrijgegeven magazijnreserveringen zijn geen retour of verbruik. Rechtstreekse projectleveringen blijven in Inkoop. Verbruikskosten, verlies en eindnacalculatie zijn nog niet vastgesteld.</p></section>';
    }
}
