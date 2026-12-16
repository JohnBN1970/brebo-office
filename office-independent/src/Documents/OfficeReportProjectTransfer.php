<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use DomainException;

final class OfficeReportProjectTransfer
{
    public function __construct(
        private readonly PDO $db
    ) {}

    public function transfer(int $dealId,int $projectId): int
    {
        if ($dealId < 1 || $projectId < 1
            || !$this->db->inTransaction()) {
            throw new DomainException(
                'Invalid report transfer transaction'
            );
        }

        $source = $this->db->prepare(
            "SELECT report_id,revision,actor_id,draft_json,created_at
             FROM office_report_draft_revisions
             WHERE context_type='deal' AND context_id=?
             ORDER BY report_id,revision FOR UPDATE"
        );

        $source->execute([(string)$dealId]);
        $rows = $source->fetchAll(PDO::FETCH_ASSOC);

        $existing = $this->db->prepare(
            "SELECT actor_id,draft_json,created_at
             FROM office_report_draft_revisions
             WHERE context_type='project'
             AND context_id=? AND report_id=? AND revision=?
             FOR UPDATE"
        );

        $insert = $this->db->prepare(
            "INSERT INTO office_report_draft_revisions
             (context_type,context_id,report_id,revision,
              actor_id,draft_json,created_at)
             VALUES ('project',?,?,?,?,?,?)"
        );

        $count = 0;

        foreach ($rows as $row) {
            $key = [
                (string)$projectId,
                $row['report_id'],
                $row['revision']
            ];

            $existing->execute($key);
            $found = $existing->fetch(PDO::FETCH_ASSOC);

            if ($found !== false) {
                foreach ([
                    'actor_id','draft_json','created_at'
                ] as $field) {
                    if ($found[$field] !== $row[$field]) {
                        throw new DomainException(
                            'report_transfer_conflict'
                        );
                    }
                }
                continue;
            }

            $insert->execute([
                ...$key,
                $row['actor_id'],
                $row['draft_json'],
                $row['created_at']
            ]);

            $count++;
        }

        return $count;
    }
}
