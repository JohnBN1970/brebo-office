<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;
use PDO;

/** Finance-ACL scoped caller only. Read-only posted actual labour costs. */
final class OfficeActualLabourCostProjectReader
{
    /** Shared predicate: c is the valuation and h the canonical approval.
     * HEX comparison is byte-exact in both MariaDB and SQLite, unlike a default
     * case-insensitive CHAR collation. A NULL field must never pass comparison.
     */
    public const INVALID_APPROVAL_SQL = 'h.id IS NULL
        OR c.approved_hours_id IS NULL OR c.project_id IS NULL OR h.project_id IS NULL
        OR c.person_id IS NULL OR h.person_id IS NULL
        OR c.work_date IS NULL OR h.work_date IS NULL
        OR c.approved_seconds IS NULL OR h.approved_seconds IS NULL
        OR c.amount_cents IS NULL OR c.source_sha256 IS NULL OR h.source_sha256 IS NULL
        OR h.project_id<>c.project_id OR h.person_id<>c.person_id OR h.work_date<>c.work_date
        OR h.approved_seconds<>c.approved_seconds OR c.approved_seconds<=0
        OR c.approved_seconds>86400 OR c.amount_cents<=0
        OR LENGTH(c.source_sha256)<>64 OR LENGTH(h.source_sha256)<>64
        OR HEX(c.source_sha256)<>HEX(h.source_sha256)';

    public function __construct(private PDO $db) {}
    public function forProject(int $projectId, ?string $throughDate = null): array
    {
        if ($projectId < 1) throw new \InvalidArgumentException('Invalid project');
        $sql='SELECT COUNT(*) AS entries, COUNT(DISTINCT c.approved_hours_id) AS unique_approvals,
            COALESCE(SUM(c.amount_cents),0) AS total_cents,
            COALESCE(SUM(c.approved_seconds),0) AS total_seconds,
            COALESCE(SUM(CASE WHEN '.self::INVALID_APPROVAL_SQL.' THEN 1 ELSE 0 END),0) AS invalid
            FROM office_inzet_actual_labour_costs c
            LEFT JOIN office_inzet_approved_hours h ON h.id=c.approved_hours_id WHERE c.project_id=?';
        $params=[$projectId];
        if ($throughDate !== null) {
            $sql.=' AND c.work_date<=?';
            $params[]=$throughDate;
        }
        require_once dirname(__DIR__).'/Finance/Center/PurchaseHourEvidence.php';
        $uncovered=\Brebo\Office\Finance\Center\PurchaseHourEvidence::uncovered($this->db,'c.approved_hours_id',$throughDate===null?null:'?');
        $sql.=$uncovered;
        if ($throughDate !== null && $uncovered !== '') $params[]=$throughDate;
        $q=$this->db->prepare($sql);
        $q->execute($params);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $options=['options'=>['min_range'=>0]];
        if (!is_array($row) || (int)$row['invalid']!==0 || (int)$row['entries']!==(int)$row['unique_approvals']
            || ($entries=filter_var($row['entries'],FILTER_VALIDATE_INT,$options))===false
            || ($cents=filter_var($row['total_cents'],FILTER_VALIDATE_INT,$options))===false
            || ($seconds=filter_var($row['total_seconds'],FILTER_VALIDATE_INT,$options))===false) {
            throw new \DomainException('Invalid posted labour cost totals');
        }
        return ['entries'=>$entries,'actual_cost_cents'=>$cents,'approved_seconds'=>$seconds];
    }
}
