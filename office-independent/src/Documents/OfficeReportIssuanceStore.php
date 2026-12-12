<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;
use InvalidArgumentException;

final class OfficeReportIssuanceStore
{
    public function __construct(
        private readonly PDO $db
    ) {}

    private function requireTransaction(): void
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException(
                'issuance_transaction_required'
            );
        }
    }

    public function read(
        string $project,
        string $report,
        int $revision
    ): ?array {
        $this->requireTransaction();
        if(!preg_match('/^[1-9][0-9]{0,30}$/D',$project))throw new InvalidArgumentException('invalid_issuance_context');

        $q=$this->db->prepare(
            'SELECT * FROM office_report_issuances
             WHERE project_id=? AND report_id=?
             AND revision=? FOR UPDATE'
        );

        $q->execute([$project,$report,$revision]);

        $row=$q->fetch(PDO::FETCH_ASSOC);

        return $row===false?null:$row;
    }

    public function readBuilding(int $building,string $report,int $revision,bool $lock=true):?array
    {
        if($lock)$this->requireTransaction();
        if($building<1)throw new InvalidArgumentException('invalid_issuance_context');
        $q=$this->db->prepare("SELECT * FROM office_report_issuances WHERE project_id='' AND building_id=? AND report_id=? AND revision=?".($lock?' FOR UPDATE':''));
        $q->execute([$building,$report,$revision]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if($row===false)return null;
        $q=$this->db->prepare("SELECT report_number FROM office_report_number_receipts
            WHERE project_id='' AND building_id=? AND report_id=? AND revision=? AND administration_code=?".($lock?' FOR UPDATE':''));
        $q->execute([$building,$report,$revision,$row['administration_code']]);
        $number=$q->fetchColumn();
        if(!is_string($number)||!hash_equals($number,(string)$row['report_number']))throw new RuntimeException('issuance_receipt_integrity_failed');
        return $row;
    }

    public function insertBuilding(int $building,string $report,int $revision,string $administration,string $number,
        int $document,string $snapshotHash,string $manifestHash,string $pdfHash,string $actor):void
    {
        if($building<1||!preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D',$report))throw new InvalidArgumentException('invalid_issuance_context');
        $this->insert('',$report,$revision,$administration,$number,$document,$snapshotHash,$manifestHash,$pdfHash,$actor,$building);
    }

    public function insert(
        string $project,
        string $report,
        int $revision,
        string $administration,
        string $number,
        int $document,
        string $snapshotHash,
        string $manifestHash,
        string $pdfHash,
        string $actor,
        ?int $buildingId=null
    ): void {
        $this->requireTransaction();

        if (($buildingId===null&&!preg_match('/^[1-9][0-9]{0,30}$/D',$project))
            || ($buildingId!==null&&($buildingId<1||$project!==''))
            || !preg_match('/^[1-9][0-9]{0,30}$/D',$actor)
            || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$report)
            || !preg_match('/^[A-Z0-9_-]{1,40}$/D',$administration)
            || !preg_match('/^R[0-9]{4}-[0-9]{6,}$/D',$number)
            || $revision<1 || $document<1) {
            throw new InvalidArgumentException(
                'invalid_issuance_context'
            );
        }

        foreach ([
            $snapshotHash,$manifestHash,$pdfHash
        ] as $hash) {
            if (!preg_match('/^[a-f0-9]{64}$/D',$hash)) {
                throw new InvalidArgumentException(
                    'invalid_issuance_hash'
                );
            }
        }

        $q=$this->db->prepare(
            'INSERT INTO office_report_issuances
             (project_id,report_id,revision,
              administration_code,report_number,
              document_id,snapshot_hash,manifest_hash,
              pdf_hash,issued_by'.($buildingId!==null?',building_id':'').')
             VALUES (?,?,?,?,?,?,?,?,?,?'.($buildingId!==null?',?':'').')'
        );

        $values=[$project,$report,$revision,$administration,$number,$document,$snapshotHash,$manifestHash,$pdfHash,$actor];
        if($buildingId!==null)$values[]=$buildingId;
        $q->execute($values);
    }
}
