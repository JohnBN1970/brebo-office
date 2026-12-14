<?php
declare(strict_types=1);
namespace Brebo\Office\Finance\Center;

use PDO;
use Brebo\Office\Finance\OfficeFinanceAccess;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Documents\OfficePrivateFileStorage;

require_once dirname(__DIR__).'/OfficeFinanceAccess.php';
require_once dirname(__DIR__,2).'/Approval/OfficeTestSiteAdministratorAccess.php';
require_once dirname(__DIR__,2).'/Documents/OfficePrivateFileStorage.php';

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
            supplier_identity_hash CHAR(64) NOT NULL,
            review_invoice_id $id NOT NULL,
            source_document_id $id NOT NULL,
            project_id $id NOT NULL,
            person_id $id NOT NULL,
            work_date DATE NOT NULL,
            approval_hash CHAR(64) NOT NULL,
            source_sha256 CHAR(64) NOT NULL,
            source_reference VARCHAR(255) NOT NULL,
            verified_by VARCHAR(128) NOT NULL,
            verified_at VARCHAR(32) NOT NULL,
            UNIQUE (source_sha256,source_reference)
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
        foreach ([self::ATTRIBUTIONS,'office_documents','office_document_originals','office_document_contexts'] as $table)
            if (!self::tableExists($db,$table)) return false;
        return true;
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

    /** Exact native supplier ID plus header identity; an edited name is not reverified silently. */
    private static function supplierIdentity(array $invoice): ?string
    {
        $supplier=self::supplier($invoice);$name=$invoice['supplier_name']??null;
        if ($supplier===null || !is_string($name) || trim($name)==='') return null;
        return Amounts::hash([$supplier,$name]);
    }

    private const PROOF_COLUMNS = 'a.supplier_id AS verified_supplier_id,a.supplier_identity_hash,a.review_invoice_id,a.source_document_id,a.approval_hash,a.source_sha256,a.source_reference,a.verified_by,a.verified_at';
    private const PROOF_JOIN = ' JOIN '.self::ATTRIBUTIONS.' a ON a.approved_hours_id=h.id AND a.project_id=h.project_id AND a.person_id=h.person_id AND a.work_date=h.work_date
        JOIN office_documents d ON d.id=a.source_document_id AND d.lifecycle_status=\'active\'
        JOIN office_document_originals o ON o.id=d.original_id AND o.sha256=a.source_sha256 AND o.storage_provider=\'office_private\'
        AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND c.context_type=\'project\' AND c.context_id=CAST(h.project_id AS CHAR))
        AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND NOT (c.context_type=\'project\' AND c.context_id=CAST(h.project_id AS CHAR)))';

    private function proof(array $row,string $supplier,string $identity): ?array
    {
        if ((string)$row['verified_supplier_id']!==$supplier || !hash_equals($identity,(string)$row['supplier_identity_hash'])
            || !hash_equals(Amounts::hash($this->source($row)),(string)$row['approval_hash'])
            || !preg_match('/^[a-f0-9]{64}$/D',(string)$row['source_sha256'])
            || trim((string)$row['source_reference'])==='' || trim((string)$row['verified_by'])===''
            || trim((string)$row['verified_at'])==='') return null;
        return ['supplier_id'=>$supplier,'supplier_identity_hash'=>$identity,'review_invoice_id'=>(int)$row['review_invoice_id'],
            'source_document_id'=>(int)$row['source_document_id'],'approval_hash'=>(string)$row['approval_hash'],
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
            || ($supplier=self::supplier($invoice)) === null || ($identity=self::supplierIdentity($invoice))===null
            || ($project=$this->scope($invoice)) === null) return [];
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
            $proof=$this->proof($row,$supplier,$identity);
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
            || ($identity=self::supplierIdentity($invoice))===null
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
            $proof=$row ? $this->proof($row,$supplier,$identity) : null;
            if (!$row || $proof===null || $already || !hash_equals($this->token($row,$proof),$token)) {
                throw new \DomainException('Goedgekeurde uren of leveranciersbewijs zijn gewijzigd, niet geverifieerd voor deze leverancier of al gekoppeld.');
            }
            $document=$this->sourceDocument($project,$proof['source_document_id'],true);
            if (!hash_equals($proof['source_sha256'],$document['sha256'])) throw new \DomainException('Leveranciersdocument is gewijzigd.');
            $evidence[]=[...$this->source($row),$proof];
        }
        return $evidence;
    }

    /** Separate, human-reviewed attribution; never a source-derived automatic match. */
    public function canReview(array $invoice): bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            && self::available($this->db) && self::attributionAvailable($this->db)
            && self::supplierIdentity($invoice)!==null && $this->scope($invoice)!==null
            && (new OfficeTestSiteAdministratorAccess($this->db))->isAuthorized($this->actor,true);
    }

    private function lockSuffix(bool $lock): string
    {
        if ($lock && !$this->db->inTransaction()) throw new \LogicException('Review transaction required');
        return $lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
    }

    private function sourceDocument(int $project,int $document,bool $lock): array
    {
        $suffix=$this->lockSuffix($lock);
        $q=$this->db->prepare("SELECT d.id,d.original_filename,o.storage_key,o.sha256,o.byte_size
            FROM office_documents d JOIN office_document_originals o ON o.id=d.original_id
            WHERE d.id=? AND d.lifecycle_status='active' AND o.storage_provider='office_private'".$suffix);
        $q->execute([$document]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if (!$row || (int)$row['byte_size']<1 || (int)$row['byte_size']>20000000
            || !preg_match('/^[a-f0-9]{64}$/D',(string)$row['sha256'])) throw new \DomainException('Leveranciersdocument niet beschikbaar.');
        $q=$this->db->prepare('SELECT context_type,context_id FROM office_document_contexts WHERE document_id=?'.$suffix);
        $q->execute([$document]);$contexts=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        if (!$contexts) throw new \DomainException('Leveranciersdocument niet beschikbaar.');
        foreach ($contexts as $context) if ($context['context_type']!=='project' || (string)$context['context_id']!==(string)$project)
            throw new \DomainException('Gebruik een document uitsluitend uit dit projectdossier.');
        // Verify immutable original bytes; never accept an input hash or arbitrary path.
        try {
            $storage=new OfficePrivateFileStorage((string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT')?:''));
            $path=$storage->authorizedPath((string)$row['storage_key']);
            if ((int)filesize($path)!==(int)$row['byte_size'] || !hash_equals((string)$row['sha256'],(string)hash_file('sha256',$path)))
                throw new \RuntimeException('integrity');
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            throw new \DomainException('Origineel leveranciersdocument is niet verifieerbaar.');
        }
        return ['document_id'=>(int)$row['id'],'filename'=>(string)$row['original_filename'],'sha256'=>(string)$row['sha256']];
    }

    /** Separate admin-only candidate list; never expose mixed crews in the ordinary booking choices. */
    public function reviewSources(array $invoice): array
    {
        if (!$this->canReview($invoice)) throw new \DomainException('Geen bevoegdheid voor leveranciersherkomst.');
        $project=$this->scope($invoice);
        $q=$this->db->prepare('SELECT h.id,h.person_id,h.work_date,h.approved_seconds,p.display_name
            FROM office_inzet_approved_hours h JOIN office_inzet_people p ON p.id=h.person_id
            WHERE h.project_id=? AND h.work_date<=? AND h.approved_seconds BETWEEN 1 AND 86400'
            .self::uncovered($this->db,'h.id').' ORDER BY h.work_date DESC,h.id DESC LIMIT 200');
        $q->execute([$project,$invoice['invoice_date']]);$hours=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$this->db->prepare("SELECT DISTINCT d.id,d.original_filename FROM office_documents d
            JOIN office_document_originals o ON o.id=d.original_id
            JOIN office_document_contexts c ON c.document_id=d.id
            WHERE d.lifecycle_status='active' AND o.storage_provider='office_private' AND o.byte_size BETWEEN 1 AND 20000000
            AND c.context_type='project' AND c.context_id=?
            AND NOT EXISTS (SELECT 1 FROM office_document_contexts x WHERE x.document_id=d.id AND NOT (x.context_type='project' AND x.context_id=?))
            ORDER BY d.id DESC LIMIT 200");
        $q->execute([(string)$project,(string)$project]);
        return ['project_id'=>$project,'hours'=>$hours,'documents'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function previewReview(int $invoiceId,int $hourId,int $documentId,string $reference): array
    {
        return $this->reviewSnapshot($invoiceId,$hourId,$documentId,$reference,false);
    }

    private function reviewSnapshot(int $invoiceId,int $hourId,int $documentId,string $reference,bool $lock): array
    {
        $suffix=$this->lockSuffix($lock);
        $invoice=(new Ledger($this->db,$this->actor))->purchase($invoiceId,$lock);
        if (!$this->canReview($invoice)) throw new \DomainException('Geen bevoegdheid of geverifieerde factuurleveranciers-ID.');
        $project=$this->scope($invoice);$identity=self::supplierIdentity($invoice);
        $reference=Amounts::text($reference,255);
        $q=$this->db->prepare("SELECT h.id,h.project_id,h.person_id,h.work_date,h.approved_seconds,h.approved_at,p.display_name
            FROM office_inzet_approved_hours h JOIN office_inzet_people p ON p.id=h.person_id
            WHERE h.id=? AND h.project_id=? AND h.work_date<=? AND h.approved_seconds BETWEEN 1 AND 86400".$suffix);
        $q->execute([$hourId,$project,$invoice['invoice_date']]);$hour=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if (!$hour) throw new \DomainException('Goedgekeurde registratie niet beschikbaar voor dit project.');
        $q=$this->db->prepare('SELECT 1 FROM '.self::TABLE.' WHERE approved_hours_id=?'.$suffix);
        $q->execute([$hourId]);$used=$q->fetchColumn()!==false;$q->closeCursor();
        if ($used) throw new \DomainException('Deze registratie is al geboekt. Tegenboeken is eerst vereist.');
        $doc=$this->sourceDocument($project,$documentId,$lock);
        $q=$this->db->prepare('SELECT * FROM '.self::ATTRIBUTIONS.' WHERE approved_hours_id=?'.$suffix);
        $q->execute([$hourId]);$prior=$q->fetch(PDO::FETCH_ASSOC)?:null;$q->closeCursor();
        if ($prior!==null && !hash_equals($identity,(string)$prior['supplier_identity_hash']))
            throw new \DomainException('Andere leveranciersherkomst is al bevestigd; afzonderlijke correctie vereist.');
        $review=['invoice_id'=>$invoiceId,'invoice_hash'=>Amounts::hash($invoice),'supplier_id'=>self::supplier($invoice),
            'supplier_name'=>$invoice['supplier_name'],'supplier_identity_hash'=>$identity,'project_id'=>$project,
            'approved_hours_id'=>$hourId,'person_id'=>(int)$hour['person_id'],'display_name'=>(string)$hour['display_name'],
            'work_date'=>(string)$hour['work_date'],'approved_seconds'=>(int)$hour['approved_seconds'],
            'approval_hash'=>Amounts::hash($this->source($hour)),'source_document_id'=>$doc['document_id'],
            'document_filename'=>$doc['filename'],'source_sha256'=>$doc['sha256'],'source_reference'=>$reference,
            'reviewer'=>$this->actor,'previous_hash'=>$prior===null?null:Amounts::hash($prior)];
        return $review+['review_hash'=>Amounts::hash($review)];
    }

    /** Record a fresh, explicit confirmation under invoice, approval and document locks. */
    public function confirmReview(int $invoiceId,int $hourId,int $documentId,string $reference,string $expectedHash,string $reason): void
    {
        $reason=Amounts::text($reason,500);
        if ($this->db->inTransaction()) throw new \LogicException('Attribution requires its own transaction');
        $this->db->beginTransaction();
        try {
            $r=$this->reviewSnapshot($invoiceId,$hourId,$documentId,$reference,true);
            if (!hash_equals($r['review_hash'],$expectedHash)) throw new \DomainException('Bron of factuur is gewijzigd; controleer opnieuw.');
            // Confirm all current grants with locking reads before writing.
            $suffix=$this->lockSuffix(true);
            $q=$this->db->prepare("SELECT a.id FROM office_operator_accounts a
                JOIN office_test_site_administrators s ON s.operator_id=a.id
                JOIN office_project_memberships m ON m.operator_id=a.id AND m.project_id=? AND m.permission='manage'
                JOIN office_module_permissions g ON g.operator_id=a.id AND g.module='finance' AND g.permission='read'
                JOIN office_module_permissions w ON w.operator_id=a.id AND w.module='finance' AND w.permission='draft_edit'
                WHERE a.id=? AND a.active=1".$suffix);
            $q->execute([$r['project_id'],$this->actor]);$authorized=$q->fetchColumn()!==false;$q->closeCursor();
            if (!$authorized) throw new \DomainException('Bevoegdheid voor leveranciersherkomst gewijzigd.');
            $q=$this->db->prepare('SELECT approved_hours_id FROM '.self::ATTRIBUTIONS.' WHERE source_sha256=? AND source_reference=? AND approved_hours_id<>?'.$suffix);
            $q->execute([$r['source_sha256'],$r['source_reference'],$hourId]);$conflict=$q->fetchColumn()!==false;$q->closeCursor();
            if ($conflict) throw new \DomainException('Deze exacte bronregel is al gekoppeld aan een andere goedkeuring.');
            $data=[$r['supplier_id'],$r['supplier_identity_hash'],$invoiceId,$documentId,$r['project_id'],$r['person_id'],
                $r['work_date'],$r['approval_hash'],$r['source_sha256'],$r['source_reference'],$this->actor,gmdate('c')];
            $columns='supplier_id,supplier_identity_hash,review_invoice_id,source_document_id,project_id,person_id,work_date,approval_hash,source_sha256,source_reference,verified_by,verified_at';
            if ($r['previous_hash']===null) {
                $q=$this->db->prepare('INSERT INTO '.self::ATTRIBUTIONS.' ('.$columns.',approved_hours_id) VALUES('.implode(',',array_fill(0,13,'?')).')');
            } else {
                $q=$this->db->prepare('UPDATE '.self::ATTRIBUTIONS.' SET '.implode(',',array_map(static fn($c)=>$c.'=?',explode(',',$columns))).' WHERE approved_hours_id=?');
            }
            $q->execute([...$data,$hourId]);
            $this->db->prepare('INSERT INTO office_finance_invoice_events(invoice_id,event_type,operator_id,event_data) VALUES(?,?,?,?)')
                ->execute([$invoiceId,'supplier_hour_attribution_verified',$this->actor,json_encode(['review'=>$r,'reason'=>$reason],JSON_THROW_ON_ERROR)]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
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
