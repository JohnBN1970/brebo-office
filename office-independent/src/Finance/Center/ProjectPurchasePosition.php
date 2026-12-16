<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use PDO;

require_once __DIR__.'/Ledger.php';

/** Read-only project cash position from the canonical posting and payment registers. */
final class ProjectPurchasePosition
{
    public function __construct(private readonly PDO $db, private readonly string $actor) {}

    public function read(int $projectId, string $today): array
    {
        $ledger = new Ledger($this->db, $this->actor);
        $ledger->authorize();
        $ledger->project($projectId);
        Amounts::date($today);
        // No guessed payment allocation for invoices covering multiple projects.
        // Preserve the existing ledger's all-lines access boundary.
        $scope = $ledger->scope('x');
        $q = $this->db->prepare("SELECT eligible.*, c.payment_date, c.amount_cents
            FROM (
                SELECT p.id, p.booking_date, p.net_cents, p.gross_cents, p.paid_cents,
                  CASE WHEN EXISTS (SELECT 1 FROM office_finance_posting_lines m
                    WHERE m.posting_id=p.id AND (m.office_project_id IS NULL OR m.office_project_id<>?))
                    THEN 1 ELSE 0 END AS mixed
                FROM office_finance_postings p
                WHERE p.source_kind='purchase' AND p.status='booked' AND p.cash_due=1
                  AND EXISTS (SELECT 1 FROM office_finance_posting_lines l
                    WHERE l.posting_id=p.id AND l.office_project_id=?)
                  AND NOT EXISTS (SELECT 1 FROM office_finance_posting_lines x
                    WHERE x.posting_id=p.id AND NOT $scope)
            ) eligible
            LEFT JOIN office_finance_cash_records c ON c.entity_type='expense'
              AND c.entity_id=eligible.id AND eligible.mixed=0
            ORDER BY eligible.id, c.payment_date, c.id LIMIT 10001");
        $q->execute([$projectId,$projectId,$this->actor,$this->actor]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>10000) throw new \DomainException('Projectbetaalhistorie te omvangrijk voor deze weergave.');
        return self::summarize($rows,$today);
    }

    private static function cents(mixed $value): int
    {
        $n = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if (!is_int($n)) throw new \DomainException('Ongeldige boekingsbedragen.');
        return $n;
    }

    private static function add(int $a, int $b): int
    {
        if ($a>PHP_INT_MAX-$b) throw new \DomainException('Bedrag buiten bereik.');
        return $a+$b;
    }

    /** Active bookings only: a reconstructed cash position, not an immutable historical ledger. */
    public static function summarize(array $rows, string $today): array
    {
        Amounts::date($today);
        $postings=[];$mixed=[];$events=[];
        foreach ($rows as $row) {
            $id=Amounts::id($row['id']);
            if ((int)$row['mixed']===1) { $mixed[$id]=true; continue; }
            $date=Amounts::date($row['booking_date']);
            $gross=self::cents($row['gross_cents']);
            $net=self::cents($row['net_cents']);
            $paid=self::cents($row['paid_cents']);
            if ($date>$today || $gross===0 || $net>$gross || $paid>$gross) {
                throw new \DomainException('Boeking sluit niet aan.');
            }
            if (!isset($postings[$id])) {
                $postings[$id]=['gross'=>$gross,'net'=>$net,'paid'=>$paid,'evidence'=>0];
                $events[]=['date'=>$date,'booked'=>$gross,'paid'=>0];
            }
            if ($row['payment_date']===null && $row['amount_cents']===null) continue;
            $paymentDate=Amounts::date($row['payment_date']);
            $amount=self::cents($row['amount_cents']);
            if ($paymentDate<$date || $paymentDate>$today || $amount===0) {
                throw new \DomainException('Betaaldatum sluit niet aan.');
            }
            $postings[$id]['evidence']=self::add($postings[$id]['evidence'],$amount);
            $events[]=['date'=>$paymentDate,'booked'=>0,'paid'=>$amount];
        }
        $booked=$paid=$net=0;
        foreach ($postings as $posting) {
            if ($posting['evidence']!==$posting['paid']) {
                throw new \DomainException('Betaalregister en boeking sluiten niet aan.');
            }
            $booked=self::add($booked,$posting['gross']);
            $net=self::add($net,$posting['net']);
            $paid=self::add($paid,$posting['paid']);
        }
        $months=[];
        if ($events!==[]) {
            usort($events,static fn(array $a,array $b): int=>strcmp($a['date'],$b['date']));
            $current=new \DateTimeImmutable(substr($today,0,7).'-01');
            $first=max($current->modify('-11 months')->format('Y-m-01'),substr($events[0]['date'],0,7).'-01');
            $month=new \DateTimeImmutable($first);
            $i=0;$runningBooked=0;$runningPaid=0;
            while ($month<=$current) {
                $next=$month->modify('+1 month');
                while (isset($events[$i]) && $events[$i]['date']<$next->format('Y-m-01')) {
                    $runningBooked=self::add($runningBooked,$events[$i]['booked']);
                    $runningPaid=self::add($runningPaid,$events[$i]['paid']);
                    ++$i;
                }
                if ($runningPaid>$runningBooked) throw new \DomainException('Betaalpositie sluit niet aan.');
                $months[]=['month'=>$month->format('Y-m'),'booked_cents'=>$runningBooked,
                    'paid_cents'=>$runningPaid,'open_cents'=>$runningBooked-$runningPaid];
                $month=$next;
            }
        }
        return ['as_of'=>$today,'invoice_count'=>count($postings),'mixed_count'=>count($mixed),
            'booked_cents'=>$booked,'net_cents'=>$net,'paid_cents'=>$paid,'open_cents'=>$booked-$paid,'months'=>$months];
    }
}
