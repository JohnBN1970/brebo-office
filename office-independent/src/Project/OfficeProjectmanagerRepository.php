<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use PDO;
use RuntimeException;
use DomainException;
use Throwable;

require_once __DIR__.'/OfficeNativeProjectAccess.php';
require_once __DIR__.'/OfficeProjectmanagerFinance.php';
require_once __DIR__.'/OfficeProjectmanagerReport.php';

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
        'contract_version',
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
        if (!in_array($type, self::TYPES, true) && !in_array($type, OfficeProjectmanagerFinance::TYPES, true)) {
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
        if (in_array($type, OfficeProjectmanagerFinance::TYPES, true)) OfficeProjectmanagerFinance::authorize($this->db, $operatorId, false);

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
        int $expectedRevision,
        ?int $documentId = null
    ): int {
        // The historical snapshot is reserved to the existing root-private CLI importer.
        if ($type === 'memo' && strcasecmp($key, 'pb25-v25') === 0) {
            require_once __DIR__.'/OfficeProjectPortfolioSourceSnapshot.php';
            if ($key !== 'pb25-v25' || PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0
                || !OfficeProjectPortfolioSourceSnapshot::verified($payload)) {
                throw new DomainException('Historische bronregistratie is alleen-lezen.');
            }
        }
        $this->authorize($projectId, $operatorId, true);
        $this->validateType($type);

        $isFinance = in_array($type, OfficeProjectmanagerFinance::TYPES, true);
        if ($isFinance) {
            OfficeProjectmanagerFinance::authorize($this->db, $operatorId, true);
            if (trim($title) === '' || ($type === 'depot' && $key !== 'main')) {
                throw new DomainException('Ongeldige financiële registratie.');
            }
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $key)
            || mb_strlen($title) > 255
            || $expectedRevision < 0) {
            throw new DomainException('Ongeldige recordgegevens.');
        }

        if ($type === 'contract_version') {
            if ($documentId === null || $documentId < 1 || $expectedRevision !== 0
                || trim($title) === ''
                || !in_array($payload['status'] ?? null, ['Concept', 'Ter ondertekening', 'Ondertekend'], true)
                || ($payload['documentId'] ?? null) !== $documentId) {
                throw new DomainException('Koppel een geldig projectdocument en voeg een nieuwe contractversie toe.');
            }
        } elseif ($documentId !== null) {
            throw new DomainException('Documentkoppeling niet toegestaan voor dit recordtype.');
        }

        if ($type === 'report_schedule') {
            OfficeProjectmanagerReport::validate($payload);
            if (isset($payload['dispatch']) && !is_bool($payload['dispatch'])) {
                throw new DomainException('Ongeldige verzendinstelling.');
            }
            if (isset($payload['includeFinance']) && !is_bool($payload['includeFinance'])) {
                throw new DomainException('Ongeldige financiële rapportage-instelling.');
            }
            if (($payload['includeFinance'] ?? false) === true) {
                OfficeProjectmanagerFinance::authorize($this->db, $operatorId, false);
            }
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
                'SELECT id, title, payload, revision, archived_at
                 FROM office_projectmanager_records
                 WHERE project_id=? AND record_type=?
                 AND record_key=? FOR UPDATE'
            );

            $q->execute([$projectId, $type, $key]);
            $record = $q->fetch(PDO::FETCH_ASSOC);
            if ($isFinance) {
                $prior = $record === false ? null : json_decode($record['payload'], true, 64, JSON_THROW_ON_ERROR);
                OfficeProjectmanagerFinance::validate($type, $payload, $prior);
                if ($type !== 'depot' && $prior !== null
                    && ($prior['state'] !== 'Concept' || $payload['state'] !== 'Concept')) {
                    $unchanged = $record['title'] === $title;
                    foreach ($prior as $field => $value) {
                        if ($field !== 'state' && ($payload[$field] ?? null) !== $value) $unchanged = false;
                    }
                    if (!$unchanged) throw new DomainException('Eerdere financiële vastlegging moet behouden blijven.');
                }
            }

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

            if ($documentId !== null) {
                $this->assertProjectDocument($projectId, $documentId);
                $link = $this->db->prepare('INSERT INTO office_projectmanager_document_links
                    (project_id, record_id, document_id, created_by_operator_id) VALUES (?, ?, ?, ?)');
                $link->execute([$projectId, $id, $documentId, $operatorId]);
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
    private function assertProjectDocument(int $projectId, int $documentId): void
    {
        $q = $this->db->prepare(
            "SELECT d.id FROM office_documents d
             WHERE d.id=? AND d.lifecycle_status='active'
             AND EXISTS (SELECT 1 FROM office_document_contexts c
                 WHERE c.document_id=d.id AND c.context_type='project' AND c.context_id=?)
             AND NOT EXISTS (SELECT 1 FROM office_document_contexts c
                 WHERE c.document_id=d.id AND NOT (c.context_type='project' AND c.context_id=?))
             FOR UPDATE"
        );
        $q->execute([$documentId, (string)$projectId, (string)$projectId]);
        if ($q->fetchColumn() === false) {
            throw new DomainException('Document is niet beschikbaar binnen dit project.');
        }
    }

    public function history(int $projectId, int $operatorId, string $type, string $key, ?string $entry = null): array
    {
        $this->authorize($projectId, $operatorId, false);
        $this->validateType($type);
        if (in_array($type, OfficeProjectmanagerFinance::TYPES, true)) OfficeProjectmanagerFinance::authorize($this->db, $operatorId, false);
        $query = $this->db->prepare(
            'SELECT h.revision, h.action, h.operator_id, h.created_at, h.payload
             FROM office_projectmanager_history h
             JOIN office_projectmanager_records r ON r.id=h.record_id AND r.project_id=h.project_id
             WHERE r.project_id=? AND r.record_type=? AND r.record_key=?
             ORDER BY h.revision DESC LIMIT 100'
        );
        $query->execute([$projectId, $type, $key]);
        $history = [];
        $newer = null;
        $newerPayload = null;
        while ($revision = $query->fetch(PDO::FETCH_ASSOC)) {
            $payload = $revision['payload'];
            unset($revision['payload']);
            if ($entry === null) {
                $history[] = $revision;
                continue;
            }
            $currentPayload = null;
            foreach (json_decode($payload, true, 64, JSON_THROW_ON_ERROR) as $record) {
                if (is_array($record) && ($record['id'] ?? null) === $entry) {
                    $currentPayload = $record;
                    break;
                }
            }
            if ($newer !== null && $newerPayload !== $currentPayload) $history[] = $newer;
            $newer = $revision;
            $newerPayload = $currentPayload;
        }
        if ($entry !== null && $newer !== null && $newerPayload !== null && (int)$newer['revision'] === 1) {
            $history[] = $newer;
        }
        return $history;
    }

}
