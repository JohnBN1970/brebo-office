<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;
use InvalidArgumentException;

final class OfficeReportNumberRegistry
{
    public function __construct(
        private readonly PDO $db
    ) {}

    public function reserve(
        string $administration,
        string $projectId,
        string $reportId,
        int $revision,
        string $actorId,
        int $year
    ): string {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException(
                'number_transaction_required'
            );
        }

        if (!preg_match('/^[A-Z0-9_-]{1,40}$/D',$administration)
            || !preg_match('/^[1-9][0-9]{0,30}$/D',$projectId)
            || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$reportId)
            || !preg_match('/^[1-9][0-9]{0,30}$/D',$actorId)
            || $revision<1
            || $year<2000
            || $year>9999) {
            throw new InvalidArgumentException(
                'invalid_report_number_context'
            );
        }

        $owner=[
            $administration,$projectId,$reportId,$revision
        ];

        $cursor=$this->db->prepare(
            'INSERT INTO office_report_number_sequences
             (administration_code,issue_year,last_sequence)
             VALUES (?,?,0)
             ON DUPLICATE KEY UPDATE
             last_sequence=last_sequence'
        );

        $cursor->execute([$administration,$year]);

        $lock=$this->db->prepare(
            'SELECT last_sequence
             FROM office_report_number_sequences
             WHERE administration_code=? AND issue_year=?
             FOR UPDATE'
        );

        $lock->execute([$administration,$year]);

        $last=$lock->fetchColumn();

        if ($last===false) {
            throw new RuntimeException('number_sequence_missing');
        }

        $existing=$this->db->prepare(
            'SELECT report_number
             FROM office_report_number_receipts
             WHERE administration_code=?
               AND project_id=?
               AND report_id=?
               AND revision=?
             FOR UPDATE'
        );

        $existing->execute($owner);

        $number=$existing->fetchColumn();

        if (is_string($number)) {
            return $number;
        }

        $sequence=(int)$last+1;

        $number=sprintf(
            'R%04d-%06d',$year,$sequence
        );

        $insert=$this->db->prepare(
            'INSERT INTO office_report_number_receipts
             (administration_code,project_id,report_id,
              revision,report_number,issue_year,
              sequence_number,actor_id)
             VALUES (?,?,?,?,?,?,?,?)'
        );

        $insert->execute([
            ...$owner,$number,$year,$sequence,$actorId
        ]);

        $update=$this->db->prepare(
            'UPDATE office_report_number_sequences
             SET last_sequence=?
             WHERE administration_code=? AND issue_year=?'
        );

        $update->execute([
            $sequence,$administration,$year
        ]);

        return $number;
    }
}
