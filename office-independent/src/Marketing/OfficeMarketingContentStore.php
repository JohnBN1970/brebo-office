<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use PDO;
use RuntimeException;

/** Append-only editorial revisions. Approval never causes external publication. */
final class OfficeMarketingContentStore
{
    public function __construct(private readonly PDO $db, private readonly \Closure $authorize) {}

    public function read(string $actor, string $id): ?array
    {
        self::validId($id);
        $this->requireAccess($actor, 'read', null);
        $row = $this->latest($id);
        if ($row !== null) $this->requireAccess($actor, 'read', $row['draft']['project_id']);
        return $row;
    }

    /** Bounded list; drafts outside current project rights are never returned. */
    public function catalogue(string $actor,string $scope='all'): array
    {
        $this->requireAccess($actor, 'read', null);
        $projectScope = 'r.project_id IS NULL';
        $params = [];
        if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') === 'enabled' && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') === 'enabled') {
            $projectScope .= " OR EXISTS (SELECT 1 FROM office_projects p
                JOIN office_project_memberships m ON m.project_id=p.id
                JOIN office_operator_accounts a ON a.id=m.operator_id
                WHERE p.id=r.project_id AND a.id=? AND a.active=1 AND m.permission IN ('read','manage'))";
            $params[] = $actor;
        }
        if (!in_array($scope,['all','plan','public'],true)) throw new \InvalidArgumentException('marketing_catalogue_scope');
        $typeScope='';
        if ($scope!=='all') {
            $type=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
                ? "JSON_UNQUOTE(JSON_EXTRACT(r.draft_json,'$.content_type'))"
                : "json_extract(r.draft_json,'$.content_type')";
            $typeScope=' AND '.$type.($scope==='plan'?' = ?':' <> ?');
            $params[]='annual_plan';
        }
        $query = $this->db->prepare('SELECT r.* FROM office_marketing_content_revisions r
            JOIN (SELECT content_id,MAX(revision) AS revision FROM office_marketing_content_revisions
                  GROUP BY content_id) latest ON latest.content_id=r.content_id AND latest.revision=r.revision
            WHERE ('.$projectScope.')'.$typeScope.' ORDER BY r.created_at DESC,r.content_id LIMIT 201');
        $query->execute($params);
        $rows = [];
        $raw = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach (array_slice($raw, 0, 200) as $row) {
            $decoded = $this->decode($row);
            if (($this->authorize)($actor, 'read', $decoded['draft']['project_id']) === true) $rows[] = $decoded;
        }
        return ['items' => $rows, 'limited' => count($raw) > 200];
    }

    public function history(string $actor, string $id): array
    {
        if ($this->read($actor, $id) === null) return [];
        $query = $this->db->prepare('SELECT * FROM office_marketing_content_revisions WHERE content_id=? ORDER BY revision DESC LIMIT 50');
        $query->execute([$id]);
        $rows = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = $this->decode($row);
            if (($this->authorize)($actor, 'read', $decoded['draft']['project_id']) === true) $rows[] = $decoded;
        }
        return $rows;
    }

    public function save(string $actor, string $id, int $expected, array $draft): array
    {
        self::validId($id);
        $draft = OfficeMarketingContentDraft::validate($draft);
        return $this->change($actor, $id, $expected, static function (?array $current) use ($draft, $actor): array {
            if ($current !== null && ($current['draft']['content_type'] === 'annual_plan') !== ($draft['content_type'] === 'annual_plan')) {
                throw new RuntimeException('marketing_private_plan_type_locked');
            }
            if (in_array($current['state'] ?? '', ['review', 'archived'], true)) throw new RuntimeException('marketing_content_locked');
            return ['draft' => $draft, 'state' => 'draft', 'action' => $current === null ? 'created' : 'edited',
                'content_author_id' => $actor, 'reviewed_revision' => null, 'approved_by' => null, 'note' => ''];
        }, 'edit', $draft['project_id']);
    }

    public function transition(string $actor, string $id, int $expected, string $action, string $note = ''): array
    {
        if (!in_array($action, ['submit', 'approve', 'return', 'archive'], true)
            || !mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > 1000
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $note)) throw new \InvalidArgumentException('marketing_invalid_action');
        return $this->change($actor, $id, $expected, static function (?array $current) use ($actor, $action, $note): array {
            if ($current === null) throw new RuntimeException('marketing_not_found');
            $state = $current['state'];
            $next = match ($action) {
                'submit' => $state === 'draft' ? 'review' : null,
                'approve' => $state === 'review' ? 'approved' : null,
                'return' => $state === 'review' ? 'draft' : null,
                'archive' => in_array($state, ['draft', 'approved'], true) ? 'archived' : null,
            };
            if ($next === null) throw new RuntimeException('marketing_invalid_transition');
            if (in_array($action, ['submit', 'approve'], true)
                && OfficeMarketingContentDraft::reviewErrors($current['draft']) !== []) throw new RuntimeException('marketing_review_incomplete');
            if ($action === 'approve' && hash_equals($current['content_author_id'], $actor)) throw new RuntimeException('marketing_self_review_denied');
            if ($action === 'return' && trim($note) === '') throw new RuntimeException('marketing_review_note_required');
            return ['draft' => $current['draft'], 'state' => $next, 'action' => $action,
                'content_author_id' => $current['content_author_id'],
                'reviewed_revision' => $action === 'approve' ? $current['revision'] : null,
                'approved_by' => $action === 'approve' ? $actor : null, 'note' => trim($note)];
        }, in_array($action, ['approve', 'return'], true) ? 'review' : 'edit', null);
    }

    private function change(string $actor, string $id, int $expected, \Closure $build, string $permission, ?int $newProject): array
    {
        self::validId($id);
        if ($expected < 0 || $expected >= 4294967295) throw new \InvalidArgumentException('marketing_invalid_revision');
        if ($this->db->inTransaction()) throw new RuntimeException('marketing_transaction_conflict');
        $this->db->beginTransaction();
        try {
            $this->requireAccess($actor, $permission, $newProject);
            $current = $this->latest($id);
            if (($current['revision'] ?? 0) !== $expected) throw new RuntimeException('marketing_revision_conflict');
            if ($current !== null) $this->requireAccess($actor, $permission, $current['draft']['project_id']);
            $next = $build($current);
            $this->requireAccess($actor, $permission, $next['draft']['project_id']);
            $json = json_encode($next['draft'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $insert = $this->db->prepare('INSERT INTO office_marketing_content_revisions
                (content_id,revision,actor_id,content_author_id,action,state,draft_json,content_hash,reviewed_revision,approved_by,note,project_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            $insert->execute([$id, $expected + 1, $actor, $next['content_author_id'], $next['action'], $next['state'],
                $json, hash('sha256', $json), $next['reviewed_revision'], $next['approved_by'], $next['note'], $next['draft']['project_id']]);
            $saved = $this->latest($id);
            $this->db->commit();
            return $saved;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($error instanceof \PDOException && ((int)($error->errorInfo[1] ?? 0) === 1062
                || ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && str_contains($error->getMessage(), 'UNIQUE constraint')))) {
                throw new RuntimeException('marketing_revision_conflict', 0, $error);
            }
            throw $error;
        }
    }

    private function latest(string $id): ?array
    {
        $query = $this->db->prepare('SELECT * FROM office_marketing_content_revisions WHERE content_id=? ORDER BY revision DESC LIMIT 1');
        $query->execute([$id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->decode($row) : null;
    }

    private function decode(array $row): array
    {
        if (!hash_equals((string)$row['content_hash'], hash('sha256', (string)$row['draft_json']))) throw new RuntimeException('marketing_content_integrity');
        $row['draft'] = OfficeMarketingContentDraft::validate(json_decode($row['draft_json'], true, 32, JSON_THROW_ON_ERROR));
        $row['project_id'] = $row['project_id'] === null ? null : (int)$row['project_id'];
        if ($row['project_id'] !== $row['draft']['project_id']) throw new RuntimeException('marketing_content_integrity');
        $row['revision'] = (int)$row['revision'];
        $row['reviewed_revision'] = $row['reviewed_revision'] === null ? null : (int)$row['reviewed_revision'];
        unset($row['draft_json']);
        return $row;
    }

    private function requireAccess(string $actor, string $action, ?int $project): void
    {
        if (($this->authorize)($actor, $action, $project) !== true) throw new \DomainException('marketing_access_denied');
    }

    private static function validId(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new \InvalidArgumentException('marketing_invalid_id');
    }
}
