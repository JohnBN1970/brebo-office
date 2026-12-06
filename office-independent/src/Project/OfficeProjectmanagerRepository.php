<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use PDO;
use RuntimeException;
use DomainException;
use Throwable;

require_once __DIR__.'/OfficeNativeProjectAccess.php';

final class OfficeProjectmanagerRepository
{
    private const TYPES = [
        'activities',
        'quotation_review',
        'checklists',
        'inspection',
        'restpoints',
        'meetings',
        'communication',
        'communication_templates',
        'report_schedule',
        'planning_review',
        'memo'
    ];

    public function __construct(private PDO $db) {}

    private function authorize(
        int $projectId,
        int $operatorId,
        bool $write
    ): void {
        $access = new OfficeNativeProjectAccess($this->db);

        $allowed = $write
            ? $access->canManage($operatorId, $projectId)
            : $access->canRead($operatorId, $projectId);

        if (!$allowed) {
            throw new DomainException('Projecttoegang geweigerd.');
        }
    }

    private function validateType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new DomainException('Ongeldig recordtype.');
        }
    }

    public function list(
        int $projectId,
        int $operatorId,
        string $type
    ): array {
        $this->authorize($projectId, $operatorId, false);
        $this->validateType($type);

        $q = $this->db->prepare(
            'SELECT record_key, title, payload, revision, updated_at
             FROM office_projectmanager_records
             WHERE project_id=? AND record_type=?
             AND archived_at IS NULL
             ORDER BY id'
        );

        $q->execute([$projectId, $type]);

        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function save(
        int $projectId,
        int $operatorId,
        string $type,
        string $key,
        string $title,
        array $payload,
        int $expectedRevision
    ): int {
        $this->authorize($projectId, $operatorId, true);
        $this->validateType($type);

        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $key)
            || mb_strlen($title) > 255
            || $expectedRevision < 0) {
            throw new DomainException('Ongeldige recordgegevens.');
        }

        $json = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );

        if (strlen($json) > 2000000) {
            throw new DomainException('Record te groot.');
        }

        $this->db->beginTransaction();

        try {
            $q = $this->db->prepare(
                'SELECT id, revision, archived_at
                 FROM office_projectmanager_records
                 WHERE project_id=? AND record_type=?
                 AND record_key=? FOR UPDATE'
            );

            $q->execute([$projectId, $type, $key]);
            $record = $q->fetch(PDO::FETCH_ASSOC);

            if ($record === false) {
                if ($expectedRevision !== 0) {
                    throw new DomainException('Revisieconflict.');
                }

                $revision = 1;
                $action = 'create';

                $q = $this->db->prepare(
                    'INSERT INTO office_projectmanager_records
                     (project_id, record_type, record_key, title,
                      payload, revision, created_by_operator_id,
                      updated_by_operator_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );

                $q->execute([
                    $projectId, $type, $key, $title,
                    $json, $revision, $operatorId, $operatorId
                ]);

                $id = (int)$this->db->lastInsertId();

            } else {
                if ($record['archived_at'] !== null) {
                    throw new DomainException('Record gearchiveerd.');
                }

                if ((int)$record['revision'] !== $expectedRevision) {
                    throw new DomainException(
                        'Record gewijzigd door een andere medewerker.'
                    );
                }

                $id = (int)$record['id'];
                $revision = $expectedRevision + 1;
                $action = 'update';

                $q = $this->db->prepare(
                    'UPDATE office_projectmanager_records
                     SET title=?, payload=?, revision=?,
                         updated_by_operator_id=?
                     WHERE id=? AND project_id=?'
                );

                $q->execute([
                    $title, $json, $revision,
                    $operatorId, $id, $projectId
                ]);
            }

            $q = $this->db->prepare(
                'INSERT INTO office_projectmanager_history
                 (record_id, project_id, revision, action,
                  payload, operator_id)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );

            $q->execute([
                $id, $projectId, $revision,
                $action, $json, $operatorId
            ]);

            $this->db->commit();

            return $revision;

        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
