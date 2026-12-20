<?php
declare(strict_types=1);

namespace Brebo\Office\Dashboard;

use PDO;
use DateTimeImmutable;
use Brebo\Office\Finance\OfficeFinanceAccess;
use Brebo\Office\WorkingBudget\LockedBaselineLines;
use Brebo\Office\Project\OfficeProjectPortfolioTotals;
use Brebo\Office\Project\OfficeProjectDashboardSources;

/** Read-only portfolio finance: accepted work budgets, orders, invoices and costs
 * each have their own population and may never be added without reconciliation. */
final class OfficePortfolioFinance
{
    public const CATEGORIES=['material'=>'Materiaal','labor'=>'Arbeid','equipment'=>'Materieel',
        'subcontract'=>'Onderaanneming','other'=>'Stelposten / overig'];

    private static function readValue(callable $fn): mixed
    {
        try{return $fn();}catch(\Throwable){return null;}
    }

    private static function plus(int $a,mixed $b): int
    {
        if(!is_int($b)||$b<0||$a>PHP_INT_MAX-$b)throw new \DomainException('Bedrag buiten bereik');
        return $a+$b;
    }

    /** Sum exact cents; count project coverage instead of treating a missing baseline as zero. */
    public static function distribution(array $baselines): array
    {
        $totals=array_fill_keys(array_keys(self::CATEGORIES),0);
        $covered=0;$total=0;
        foreach($baselines as $baseline) {
            if($baseline===null||($baseline['lines']??[])===[])continue;
            if(($baseline['currency']??null)!=='EUR'||($baseline['vat_basis']??null)!=='excluding')throw new \DomainException('Ongeldige werkbegroting');
            foreach($baseline['lines'] as $line) {
                $kind=$line['cost_type']??null;
                if(!is_string($kind)||!array_key_exists($kind,$totals))throw new \DomainException('Onbekende MAMOS-kostensoort');
                $totals[$kind]=self::plus($totals[$kind],$line['baseline_cents']??null);
                $total=self::plus($total,$line['baseline_cents']??null);
            }
            ++$covered;
        }
        return ['amounts'=>$totals,'cents'=>$covered>0?$total:null,'covered'=>$covered,'projects'=>count($baselines)];
    }

    public static function read(PDO $db,string $actor,?int $project=null,?string $today=null): ?array
    {
        require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
        if(getenv('OFFICE_FINANCE_PRESENTATION_MODE')==='enabled'||self::readValue(fn()=>(new OfficeFinanceAccess($db,$actor))->allows())!==true)return null;
        require_once dirname(__DIR__).'/WorkingBudget/LockedBaselineLines.php';
        require_once dirname(__DIR__).'/Project/OfficeProjectPortfolioTotals.php';
        require_once dirname(__DIR__).'/Project/OfficeProjectDashboardSources.php';
        $today=$today??(new DateTimeImmutable('now',new \DateTimeZone('Europe/Brussels')))->format('Y-m-d');
        $q=$db->prepare("SELECT DISTINCT p.id FROM office_projects p
            JOIN office_project_memberships m ON m.project_id=p.id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.operator_id=? AND m.permission IN ('read','manage')"
            .($project===null?'':' AND p.id=?').' ORDER BY p.id');
        $q->execute($project===null?[$actor]:[$actor,$project]);
        $projects=$q->fetchAll(PDO::FETCH_ASSOC);
        if($projects===[])return null;
        // Exact project identity is enforced before the readers that expect a trusted scope.
        // Fail closed rather than overloading the dashboard and showing a partial total.
        if(count($projects)>100)return ['too_many'=>true];
        $baselineReader=new LockedBaselineLines($db);
        $baselines=[];
        foreach($projects as $p)$baselines[]=self::readValue(fn()=>$baselineReader->forProject((int)$p['id']));
        $distribution=self::distribution($baselines);
        $contract=self::readValue(fn()=>OfficeProjectPortfolioTotals::acceptedContractValues($db,$projects));
        $purchaseBudget=null;
        if($distribution['covered']===count($projects))
            $purchaseBudget=$distribution['cents']-$distribution['amounts']['labor'];

        $orders=null;
        if(getenv('OFFICE_TEST_GOVERNANCE_ENABLED')==='enabled'&&getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED')==='enabled') {
            require_once dirname(__DIR__).'/Governance/bootstrap.php';
            require_once dirname(__DIR__).'/Governance/OfficeProcurementOrderSource.php';
            $orders=self::readValue(static function()use($db,$actor,$projects):array{
                $source=new \Brebo\Office\Governance\OfficeProcurementOrderSource(
                    new \Brebo\Office\Governance\OfficeGovernanceService(
                        new \Brebo\Office\Governance\Infrastructure\PdoOfficeGovernanceStore($db)));
                $q=$db->prepare('SELECT building_id FROM office_project_buildings WHERE project_id=? ORDER BY building_id');
                $total=0;$covered=0;
                foreach($projects as $p){
                    $id=(int)$p['id'];$q->execute([$id]);$buildings=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
                    if($buildings===[])continue;
                    $commitment=self::readValue(fn()=>$source->awardedProjectCommitment($actor,$id,$buildings));
                    if($commitment===null)continue;
                    $total=self::plus($total,$commitment['commitment_cents']);
                    ++$covered;
                }
                return ['amount'=>$covered===count($projects)?$total:null,'covered'=>$covered];
            });
        }
        // Material purchase orders have a separate existing register. Do not combine
        // both sources until cross-source identity and invoice reconciliation are established.
        $materialOrders=null;
        if(getenv('OFFICE_TEST_MATERIAL_PROCUREMENT_PANEL_ENABLED')==='enabled'){
            $materialOrders=self::readValue(static function()use($db,$actor,$project):int{
                $q=$db->prepare("SELECT o.id,l.id AS line_id,l.quantity_milli,l.unit_price_cents,t.office_project_id AS source_project,o.project_id
                    FROM office_work_budget_purchase_orders o
                    LEFT JOIN office_work_budget_purchase_order_lines l ON l.order_id=o.id
                    LEFT JOIN office_calc_work_budget_lines b ON b.id=l.baseline_line_id
                    LEFT JOIN office_calc_work_budget_baselines bl ON bl.id=b.baseline_id
                    LEFT JOIN office_calc_crm_acceptance_transfers t ON t.id=bl.acceptance_transfer_id
                    WHERE o.status='issued' AND EXISTS(SELECT 1 FROM office_project_memberships m
                       JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                       WHERE m.project_id=o.project_id AND m.operator_id=? AND m.permission IN ('read','manage'))"
                    .($project===null?'':' AND o.project_id=?').' LIMIT 30001');
                $q->execute($project===null?[$actor]:[$actor,$project]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
                if(count($rows)>30000)throw new \DomainException('Onvolledige bestelbonnenbron');
                $total=0;
                foreach($rows as $r){
                    $qty=filter_var($r['quantity_milli'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    $price=filter_var($r['unit_price_cents'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
                    if($r['line_id']===null||(int)$r['source_project']!==(int)$r['project_id']||!is_int($qty)||!is_int($price)
                        ||($price>0&&$qty>intdiv(PHP_INT_MAX-500,$price)))throw new \DomainException('Ongeldige bestelregel');
                    // Quantity is stored in thousandths; round each extended order line to cents.
                    $total=self::plus($total,intdiv($qty*$price+500,1000));
                }
                return $total;
            });
        }
        // Financial ledger totals remain separate from commitments. No deduction of
        // arbitrary invoices from orders: there is no complete order-to-invoice match.
        $booked=null;$labor=null;
        if(getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'){
            $source=new OfficeProjectDashboardSources($db,$actor);
            $booked=self::readValue(static function()use($source,$projects,$today):int{
                $total=0;
                foreach($projects as $p)$total=self::plus($total,$source->bookedCosts((int)$p['id'],$today)['purchase_cents']);
                return $total;
            });
            if(getenv('OFFICE_TEST_ACTUAL_LABOUR_COSTS_SCHEMA_VERIFIED')==='enabled'){
                $labor=self::readValue(static function()use($source,$projects,$today):int{
                    $total=0;
                    foreach($projects as $p)$total=self::plus($total,$source->valuedLabor((int)$p['id'],$today)['cents']);
                    return $total;
                });
            }
        }
        $revenue=null;
        if(getenv('OFFICE_SALES_ENABLED')==='enabled'&&getenv('OFFICE_SALES_SCHEMA_VERIFIED')==='enabled'){
            $revenue=self::readValue(static function()use($db,$actor,$project,$today):?int{
                // Only project-linked issued invoices; unassigned or another operator's
                // project invoices must not enter this project portfolio total.
                $sql="SELECT COALESCE(SUM(CASE WHEN i.status IN ('sent','reminder_sending','paid') AND i.invoice_number IS NOT NULL AND i.invoice_number<>'' THEN i.net_cents ELSE 0 END),0) AS cents,
                    COALESCE(SUM(CASE WHEN i.status IN ('dispatching','reconciliation_required') THEN 1 ELSE 0 END),0) AS uncertain
                    FROM office_finance_sales_invoice i WHERE i.invoice_date>=? AND i.invoice_date<=?
                    AND EXISTS(SELECT 1 FROM office_project_memberships m JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                        WHERE m.project_id=i.office_project_id AND m.operator_id=? AND m.permission IN ('read','manage'))"
                    .($project===null?'':' AND i.office_project_id=?');
                $q=$db->prepare($sql);
                $q->execute($project===null?[substr($today,0,4).'-01-01',$today,$actor]:[substr($today,0,4).'-01-01',$today,$actor,$project]);
                $row=$q->fetch(PDO::FETCH_ASSOC);
                if(!$row||(int)$row['uncertain']>0)return null;
                $value=filter_var($row['cents'],FILTER_VALIDATE_INT);
                return is_int($value)?$value:null;
            });
        }
        return ['allocation'=>$distribution,'contract'=>$contract['cents']??null,'purchase_budget'=>$purchaseBudget,
            'commitments'=>$orders['amount']??null,'commitment_coverage'=>$orders['covered']??null,'material_commitments'=>$materialOrders,
            'booked_purchase'=>$booked,'labour_cost'=>$labor,'revenue'=>$revenue,'year'=>substr($today,0,4),
            // Existing source cannot establish remaining scope and invoice matches.
            'open_commitments'=>null,'eac'=>null,'project_count'=>count($projects),
            'budget_hours'=>count($baselines)===1?OfficeProjectDashboardSources::budgetHours($baselines[0]['execution_snapshot']??null):null];
    }
}
