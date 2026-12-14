<?php
declare(strict_types=1);
namespace Brebo\Office\Finance\Center;

use PDO;
use Brebo\Office\Finance\OfficeFinanceAccess;

require_once dirname(__DIR__).'/OfficeFinanceAccess.php';

/** Links approved time as evidence, not as a price or a second booked cost. */
final class PurchaseHourEvidence
{
    public const TABLE = 'office_finance_purchase_hour_evidence';
    public const ATTRIBUTIONS = 'office_finance_purchase_hour_attributions';

    // Attribution is separate from time approval. A reviewed source must bind the
    // native invoice supplier ID, person, project, date and exact approved row.
    // Never derive supplier identity from a name, role label or an imported claim.
    public static function attributionSchema(bool $sqlite = false): string
    {
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        return 'CREATE TABLE IF NOT EXISTS '.self::ATTRIBUTIONS." (
            approved_hours_id $id NOT NULL PRIMARY KEY,
            supplier_id $id NOT NULL,
            project_id $id NOT NULL,
            person_id $id NOT NULL,
            work_date DATE NOT NULL,
            approval_hash CHAR(64) NOT NULL,
            source_sha256 CHAR(64) NOT NULL,
            source_reference VARCHAR(255) NOT NULL,
            verified_by VARCHAR(128) NOT NULL,
            verified_at VARCHAR(32) NOT NULL
        )".($sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public static function schema(bool $sqlite = false): string
    {
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        return 'CREATE TABLE IF NOT EXISTS '.self::TABLE." (
            approved_hours_id $id NOT NULL PRIMARY KEY,
            posting_id $id NOT NULL,
            FOREIGN KEY (posting_id) REFERENCES office_finance_postings(id)
        )".($sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public static function available(PDO $db): bool
    {
        return self::tableExists($db,self::TABLE);
    }

    public static function attributionAvailable(PDO $db): bool
    {
        return self::tableExists($db,self::ATTRIBUTIONS);
    }

    private static function tableExists(PDO $db,string $table): bool
    {
        $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type='table' AND name=?"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?';
        $q = $db->prepare($sql);
        $q->execute([$table]);
        return $q->fetchColumn() !== false;
    }

    /** Approved hours remain operationally visible. Suppress only their financial duplication. */
    public static function uncovered(PDO $db, string $approvedExpression, ?string $dateExpression = null): string
    {
        if (!self::available($db)) return '';
        return ' AND NOT EXISTS (SELECT 1 FROM '.self::TABLE.' eh
            JOIN office_finance_postings ep ON ep.id=eh.posting_id AND ep.source_kind=\'purchase\' AND ep.status=\'booked\'
            WHERE eh.approved_hours_id='.$approvedExpression
            .($dateExpression !== null ? ' AND ep.booking_date<='.$dateExpression : '').')';
    }

    private function __construct(private readonly PDO $db, private readonly string $actor) {}

    public static function forActor(PDO $db, string $actor): self
    {
        return new self($db, $actor);
    }

    private function scope(array $invoice): ?int
    {
        $access=new OfficeFinanceAccess($this->db,$this->actor);
        if (!$access->allows() || !$access->allows('draft_edit')) return null;
        $projects = array_unique(array_map(static fn(array $line): int => (int)$line['office_project_id'], $invoice['lines']));
        if (count($projects) !== 1 || reset($projects) < 1) return null;
        $project = reset($projects);
        $q = $this->db->prepare("SELECT 1 FROM office_project_memberships WHERE operator_id=? AND project_id=? AND permission='manage'");
        $q->execute([$this->actor, $project]);
        return $q->fetchColumn() === false ? null : $project;
    }

    private function source(array $row): array
    {
        return [(int)$row['id'], (int)$row['project_id'], (int)$row['person_id'], (string)$row['work_date'],
            (int)$row['approved_seconds'], (string)$row['approved_at']];
    }

    private static function supplier(array $invoice): ?string
    {
        $id=$invoice['supplier_id']??null;
        if (!is_int($id) && !is_string($id)) return null;
        $id=(string)$id;
        return preg_match('/^[1-9][0-9]{0,17}$/D',$id) ? $id : null;
    }

    private const PROOF_COLUMNS = 'a.supplier_id AS verified_supplier_id,a.approval_hash,a.source_sha256,a.source_reference,a.verified_by,a.verified_at';
    private const PROOF_JOIN = ' JOIN '.self::ATTRIBUTIONS.' a ON a.approved_hours_id=h.id AND a.project_id=h.project_id AND a.person_id=h.person_id AND a.work_date=h.work_date';

    private function proof(array $row,string $supplier): ?array
    {
        if ((string)$row['verified_supplier_id']!==$supplier
            || !hash_equals(Amounts::hash($this->source($row)),(string)$row['approval_hash'])
            || !preg_match('/^[a-f0-9]{64}$/D',(string)$row['source_sha256'])
            || trim((string)$row['source_reference'])==='' || trim((string)$row['verified_by'])===''
            || trim((string)$row['verified_at'])==='') return null;
        return ['supplier_id'=>$supplier,'approval_hash'=>(string)$row['approval_hash'],
            'source_sha256'=>(string)$row['source_sha256'],'source_reference'=>(string)$row['source_reference'],
            'verified_by'=>(string)$row['verified_by'],'verified_at'=>(string)$row['verified_at']];
    }

    private function token(array $row,array $proof): string
    {
        return (int)$row['id'].':'.Amounts::hash([$this->source($row),$proof]);
    }

    public function choices(array $invoice, ?string $week = null): array
    {
        if (!self::available($this->db) || !self::attributionAvailable($this->db)
            || ($supplier=self::supplier($invoice)) === null || ($project=$this->scope($invoice)) === null) return [];
        $params=[$project,$invoice['invoice_date'],$supplier];
        $between='';
        if ($week!==null && $week!=='') {
            if (!preg_match('/^([0-9]{4})-W(0[1-9]|[1-4][0-9]|5[0-3])$/D',$week,$m)) {
                throw new \InvalidArgumentException('Kies een geldige week.');
            }
            $start=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Amsterdam')))->setISODate((int)$m[1],(int)$m[2]);
            if ($start->format('o-\WW')!==$week) throw new \InvalidArgumentException('Kies een geldige week.');
            $between=' AND h.work_date BETWEEN ? AND ?';
            array_push($params,$start->format('Y-m-d'),$start->modify('+6 days')->format('Y-m-d'));
        }
        $q = $this->db->prepare('SELECT h.id,h.project_id,h.person_id,h.work_date,h.approved_seconds,h.approved_at,p.display_name,'.self::PROOF_COLUMNS.'
            FROM office_inzet_approved_hours h JOIN office_inzet_people p ON p.id=h.person_id'.self::PROOF_JOIN.'
            WHERE h.project_id=? AND h.work_date<=? AND a.supplier_id=?
            AND h.approved_seconds BETWEEN 1 AND 86400'.$between.self::uncovered($this->db,'h.id').'
            ORDER BY h.work_date DESC,h.id DESC LIMIT 501');
        $q->execute($params);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>500)throw new \InvalidArgumentException('Te veel registraties. Kies de werkweek van deze factuur.');
        $choices=[];
        foreach ($rows as $row) {
            $proof=$this->proof($row,$supplier);
            if ($proof===null) continue;
            $choices[]=array_intersect_key($row,array_flip(['id','project_id','person_id','work_date','approved_seconds','approved_at','display_name']))+['token'=>$this->token($row,$proof)];
        }
        return $choices;
    }

    /** Called under the same transaction and invoice lock as final purchase booking. */
    public function verify(array $invoice, array $tokens): array
    {
        if (!$tokens) return [];
        if (!$this->db->inTransaction() || count($tokens)>500 || !self::available($this->db)
            || !self::attributionAvailable($this->db) || ($supplier=self::supplier($invoice)) === null
            || ($project=$this->scope($invoice)) === null) throw new \DomainException('Uren koppelen vereist een geverifieerde leverancier en één project dat je beheert.');
        $ids=[];
        foreach ($tokens as $token) {
            if (!is_string($token) || !preg_match('/^([1-9][0-9]{0,17}):[a-f0-9]{64}$/D',$token,$m)
                || isset($ids[(int)$m[1]])) throw new \InvalidArgumentException('Ongeldige selectie van uren.');
            $ids[(int)$m[1]]=$token;
        }
        ksort($ids, SORT_NUMERIC);
        $locks=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT h.id,h.project_id,h.person_id,h.work_date,h.approved_seconds,h.approved_at,'.self::PROOF_COLUMNS.'
            FROM office_inzet_approved_hours h'.self::PROOF_JOIN.' WHERE h.id=? AND h.project_id=? AND h.work_date<=? AND a.supplier_id=?
            AND h.approved_seconds BETWEEN 1 AND 86400'.$locks);
        $used=$this->db->prepare('SELECT 1 FROM '.self::TABLE.' WHERE approved_hours_id=?'.$locks);
        $evidence=[];
        foreach ($ids as $id=>$token) {
            $q->execute([$id,$project,$invoice['invoice_date'],$supplier]);
            $row=$q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
            $used->execute([$id]); $already=$used->fetchColumn()!==false; $used->closeCursor();
            $proof=$row ? $this->proof($row,$supplier) : null;
            if (!$row || $proof===null || $already || !hash_equals($this->token($row,$proof),$token)) {
                throw new \DomainException('Goedgekeurde uren of leveranciersbewijs zijn gewijzigd, niet geverifieerd voor deze leverancier of al gekoppeld.');
            }
            $evidence[]=[...$this->source($row),$proof];
        }
        return $evidence;
    }

    public function record(int $posting,array $evidence): void
    {
        if (!$evidence) return;
        $q=$this->db->prepare('INSERT INTO '.self::TABLE.' (approved_hours_id,posting_id) VALUES (?,?)');
        foreach($evidence as $row) $q->execute([$row[0],$posting]);
    }

    public function release(int $posting): void
    {
        if (!self::available($this->db)) return;
        $this->db->prepare('DELETE FROM '.self::TABLE.' WHERE posting_id=?')->execute([$posting]);
    }
}
