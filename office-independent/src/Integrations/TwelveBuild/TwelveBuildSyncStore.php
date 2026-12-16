<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

use PDO;

/** Durable provider-side staging, never a CRM lead writer. */
final class TwelveBuildSyncStore
{
    public function __construct(private readonly PDO $db) {}

    /** A failed or partial fetch must never publish a new generation. */
    public function synchronize(TwelveBuildInvitations $api): array
    {
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($this->db->inTransaction()) {
            throw new \RuntimeException('12Build synchronization requires its own transaction.');
        }
        if ($mysql && (int) $this->db->query("SELECT GET_LOCK('office_test_twelvebuild_sync', 0)")->fetchColumn() !== 1) {
            throw new \RuntimeException('12Build synchronization already running.');
        }
        try {
            // Validate the entire two-collection response before opening a write transaction.
            $this->generation();
            $recent = $api->all('recent');
            $archive = $api->all('archive');
            $rows = TwelveBuildInvitationMapping::combine($recent, $archive);
            return $this->publish($rows, gmdate('Y-m-d H:i:s'));
        } finally {
            if ($mysql) {
                $this->db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_sync')");
            }
        }
    }

    public function generation(): int
    {
        $value = $this->db->query('SELECT generation FROM office_twelvebuild_sync_state WHERE id = 1')->fetchColumn();
        if ($value === false || !preg_match('/^[0-9]+$/D', (string) $value)) {
            throw new \RuntimeException('12Build synchronization schema not initialized.');
        }
        return (int) $value;
    }

    private function publish(array $rows, string $now): array
    {
        $this->db->beginTransaction();
        try {
            $old = $this->generation();
            $new = $old + 1;
            if ($new <= $old) {
                throw new \RuntimeException('12Build synchronization generation overflow.');
            }
            $counts = ['recent' => 0, 'archive' => 0];
            foreach ($rows as $row) {
                $counts[$row['collection']]++;
            }
            $state = $this->db->prepare('UPDATE office_twelvebuild_sync_state SET generation=?, last_success_at=?, recent_count=?, archive_count=? WHERE id=1 AND generation=?');
            $state->execute([$new, $now, $counts['recent'], $counts['archive'], $old]);
            if ($state->rowCount() !== 1) {
                throw new \RuntimeException('12Build synchronization generation changed.');
            }
            $find = $this->db->prepare('SELECT source_last_updated FROM office_twelvebuild_invitations WHERE external_id=?');
            $insert = $this->db->prepare('INSERT INTO office_twelvebuild_invitations (external_id, collection, source_status, source_last_updated, project_name, contractor_name, contractor_coc, first_seen_at, last_seen_at, seen_generation) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $update = $this->db->prepare('UPDATE office_twelvebuild_invitations SET collection=?, source_status=?, source_last_updated=?, project_name=?, contractor_name=?, contractor_coc=?, last_seen_at=?, seen_generation=? WHERE external_id=?');
            foreach ($rows as $row) {
                $id = $row['external_id'];
                $values = [$row['collection'], $row['source_status'], $row['source_last_updated'], $row['project_name'], $row['contractor_name'], $row['contractor_coc']];
                $find->execute([$id]);
                $previous = $find->fetchColumn();
                $find->closeCursor();
                if ($previous === false) {
                    $insert->execute([$id, ...$values, $now, $now, $new]);
                } else {
                    // A provider regression is not proof that newer saved data disappeared.
                    if (TwelveBuildInvitationMapping::compareRevision($row['source_last_updated'], (string) $previous) < 0) {
                        throw new \UnexpectedValueException('12Build source revision moved backwards.');
                    }
                    $update->execute([...$values, $now, $new, $id]);
                }
            }
            // Records absent from both complete collections remain available as history,
            // but their previous generation excludes them from current snapshot totals.
            $this->db->commit();
            return ['generation' => $new, 'recent' => $counts['recent'], 'archive' => $counts['archive'], 'unique' => count($rows)];
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
