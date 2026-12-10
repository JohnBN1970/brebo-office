<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use PDO;

require_once __DIR__.'/OfficeNativeProjectAccess.php';

/** Read-only source projections for an authorized, native project. */
final class OfficeProjectDashboardSources
{
    public function __construct(private readonly PDO $db, private readonly string $actor) {}

    private function authorize(int $projectId): void
    {
        if (!(new OfficeNativeProjectAccess($this->db))->canRead($this->actor,$projectId)) {
            throw new \DomainException('Geen toegang tot project.');
        }
    }

    private static function countValue(mixed $value): int
    {
        $n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if (!is_int($n)) throw new \DomainException('Ongeldig of te groot brontotaal.');
        return $n;
    }

    private static function plus(int $a,int $b): int
    {
        if ($a>PHP_INT_MAX-$b) throw new \DomainException('Brontotaal buiten bereik.');
        return $a+$b;
    }

    private static function date(string $date): void
    {
        $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('UTC'));
        if (!$parsed||$parsed->format('Y-m-d')!==$date) throw new \DomainException('Ongeldige peildatum.');
    }

    /** Frozen, verified execution snapshot supplied by the existing locked budget reader. */
    public static function budgetHours(?array $snapshot): ?string
    {
        $summary=$snapshot['labor_summary']??null;
        if (!is_array($summary)||($summary['complete']??false)!==true||($summary['unknown_lines']??null)!==0) return null;
        $hours=$summary['hours']??null;
        if (!is_string($hours)||!preg_match('/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,4})?$/D',$hours)) return null;
        return $hours;
    }

    /** Approved hours, not presence or the smaller financial valuation population. */
    public function approvedHours(int $projectId,string $today): array
    {
        $this->authorize($projectId);
        self::date($today);
        $q=$this->db->prepare("SELECT SUBSTR(h.work_date,1,7) AS period, COUNT(*) AS entries,
            SUM(h.approved_seconds) AS seconds, MIN(h.approved_seconds) AS min_seconds,
            MAX(h.approved_seconds) AS max_seconds
            FROM office_inzet_approved_hours h WHERE h.project_id=? AND h.work_date<=?
            GROUP BY SUBSTR(h.work_date,1,7) ORDER BY period LIMIT 1201");
        $q->execute([$projectId,$today]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>1200) throw new \DomainException('Urenhistorie buiten bereik.');
        $months=[];$total=0;$entries=0;
        foreach ($rows as $row) {
            $period=(string)$row['period'];
            if (!preg_match('/^[0-9]{4}-(?:0[1-9]|1[0-2])$/D',$period)||$period>substr($today,0,7)
                ||self::countValue($row['min_seconds'])>86400||self::countValue($row['max_seconds'])>86400) {
                throw new \DomainException('Ongeldige goedgekeurde urenbron.');
            }
            $seconds=self::countValue($row['seconds']);
            $total=self::plus($total,$seconds);
            $entries=self::plus($entries,self::countValue($row['entries']));
            $months[]=['period'=>$period,'seconds'=>$seconds,'cumulative_seconds'=>$total];
        }
        return ['as_of'=>$today,'seconds'=>$total,'entries'=>$entries,'months'=>array_slice($months,-12)];
    }

    /** Canonical WBS activity statuses, not a physical execution percentage. */
    public function planning(int $projectId,string $today): array
    {
        $this->authorize($projectId);
        self::date($today);
        $q=$this->db->prepare("SELECT a.status,a.ends_at FROM office_project_plan_activities a
            INNER JOIN office_project_wbs_nodes w ON w.project_id=a.project_id AND w.id=a.wbs_node_id
            WHERE a.project_id=? ORDER BY a.id LIMIT 10001");
        $q->execute([$projectId]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000) throw new \DomainException('Te veel planningsactiviteiten.');
        $counts=['draft'=>0,'planned'=>0,'ready'=>0,'in_progress'=>0,'done'=>0,'cancelled'=>0];
        $overdue=0;$undated=0;
        foreach($rows as $row) {
            $status=(string)$row['status'];
            if(!array_key_exists($status,$counts)) throw new \DomainException('Onbekende planningsstatus.');
            ++$counts[$status];
            if(in_array($status,['draft','cancelled','done'],true)) continue;
            $end=$row['ends_at'];
            if($end===null||$end==='') {++$undated;continue;}
            if(!is_string($end)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$end)) throw new \DomainException('Ongeldige einddatum.');
            self::date(substr($end,0,10));
            if(substr($end,0,10)<$today) ++$overdue;
        }
        return ['as_of'=>$today,'counts'=>$counts,'active'=>$counts['planned']+$counts['ready']+$counts['in_progress']+$counts['done'],
            'overdue'=>$overdue,'undated'=>$undated];
    }

    /** Net posting lines of accessible documents, never a cash allocation. */
    public function bookedCosts(int $projectId,string $today): array
    {
        $this->authorize($projectId);
        self::date($today);
        require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
        require_once dirname(__DIR__).'/Finance/Center/Ledger.php';
        $ledger=new \Brebo\Office\Finance\Center\Ledger($this->db,$this->actor);
        $ledger->authorize();
        $scope=$ledger->scope('x');
        $q=$this->db->prepare("SELECT p.source_kind,l.category,COUNT(*) AS entries,SUM(l.net_cents) AS cents,
            MIN(l.net_cents) AS min_cents
            FROM office_finance_postings p INNER JOIN office_finance_posting_lines l ON l.posting_id=p.id
            WHERE p.status='booked' AND p.booking_date<=? AND l.office_project_id=?
              AND NOT EXISTS (SELECT 1 FROM office_finance_posting_lines x WHERE x.posting_id=p.id AND NOT $scope)
            GROUP BY p.source_kind,l.category");
        $q->execute([$today,$projectId,$this->actor,$this->actor]);
        $out=['purchase_cents'=>0,'manual_cents'=>0,'manual_labor_cents'=>0,'manual_labor_entries'=>0,
            'legacy_hours_cents'=>0,'legacy_hours_entries'=>0,'entries'=>0];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $kind=(string)$row['source_kind'];$category=(string)$row['category'];
            self::countValue($row['min_cents']);
            $cents=self::countValue($row['cents']);$entries=self::countValue($row['entries']);
            if(!in_array($category,['direct','labor','overhead'],true)) throw new \DomainException('Onbekende kostensoort.');
            if($kind==='purchase'&&$category==='direct') $key='purchase_cents';
            elseif($kind==='manual'&&$category!=='labor') $key='manual_cents';
            elseif($kind==='manual'&&$category==='labor') {$key='manual_labor_cents';$out['manual_labor_entries']=self::plus($out['manual_labor_entries'],$entries);}
            elseif($kind==='hours'&&$category==='labor') {$key='legacy_hours_cents';$out['legacy_hours_entries']=self::plus($out['legacy_hours_entries'],$entries);}
            else throw new \DomainException('Onbekende boekingsbron.');
            $out[$key]=self::plus($out[$key],$cents);
            $out['entries']=self::plus($out['entries'],$entries);
        }
        return $out;
    }

    /** Valued hours only after Finance authorization and matching canonical approval. */
    public function valuedLabor(int $projectId,string $today): array
    {
        $this->authorize($projectId);
        self::date($today);
        require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
        if (!(new \Brebo\Office\Finance\OfficeFinanceAccess($this->db,$this->actor))->allows()) throw new \DomainException('Geen Finance-recht.');
        $q=$this->db->prepare("SELECT COUNT(*) AS entries,COALESCE(SUM(c.amount_cents),0) AS cents,
            COALESCE(SUM(c.approved_seconds),0) AS seconds,
            COALESCE(SUM(CASE WHEN h.id IS NULL OR h.project_id<>c.project_id
              OR h.person_id<>c.person_id OR h.work_date<>c.work_date OR h.approved_seconds<>c.approved_seconds
              OR c.approved_seconds<=0 OR c.approved_seconds>86400 OR c.amount_cents<=0 THEN 1 ELSE 0 END),0) AS invalid
            FROM office_inzet_actual_labour_costs c LEFT JOIN office_inzet_approved_hours h ON h.id=c.approved_hours_id
            WHERE c.project_id=? AND c.work_date<=?");
        $q->execute([$projectId,$today]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||self::countValue($row['invalid'])!==0) throw new \DomainException('Arbeidskosten en goedkeuring sluiten niet aan.');
        return ['entries'=>self::countValue($row['entries']),'cents'=>self::countValue($row['cents']),'seconds'=>self::countValue($row['seconds'])];
    }

    /** No duplicate labour cost or inferred completion of the full cost ledger. */
    public static function visibleCostTotal(?array $costs,?array $labor): ?int
    {
        if($costs===null||$labor===null||$costs['manual_labor_entries']!==0||$costs['legacy_hours_entries']!==0) return null;
        return self::plus(self::plus($costs['purchase_cents'],$costs['manual_cents']),$labor['cents']);
    }
}
