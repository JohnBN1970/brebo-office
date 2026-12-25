<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use PDO;

/**
 * Internal service only. Caller MUST authenticate Kozijn Klaar and authorize
 * the exact source request before invoking; no HTTP route in this batch.
 * Originals are private; no public links or automatic CRM identity creation.
 */
final class OfficeKozijnKlaarPhotoRegistry
{
    public function __construct(
        private readonly PDO $db,
        private readonly OfficePrivateFileStorage $storage,
        private readonly OfficeDocumentRegistry $documents
    ) {}

    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS office_intake_kozijnklaar_photos (
            request_id BIGINT UNSIGNED NOT NULL,
            sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            document_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (request_id, sha256),
            UNIQUE KEY uniq_kk_photo_document (document_id),
            FOREIGN KEY (request_id) REFERENCES office_intake_requests(id),
            FOREIGN KEY (document_id) REFERENCES office_documents(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    /** @param list<string> $paths trusted temporary files after authenticated transport
     * @return list<int> document IDs, never paths
     */
    public function register(string $sourceRequestId, array $paths): array
    {
        if (!array_is_list($paths) || count($paths) < 1 || count($paths) > 10
            || $sourceRequestId === '' || strlen($sourceRequestId) > 100
            || $this->db->inTransaction()) {
            throw new \InvalidArgumentException('invalid_photo_batch');
        }
        $validated = [];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        foreach ($paths as $path) {
            if (!is_string($path) || !is_file($path) || is_link($path) || !is_readable($path)) {
                throw new \InvalidArgumentException('invalid_photo');
            }
            $size = filesize($path);
            $mime = $finfo->file($path);
            $types = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
            // HEIC/HEIF remains disabled until a server decoder/validator is verified.
            if ($size === false || $size < 1 || $size > 10 * 1024 * 1024
                || !is_string($mime) || !isset($types[$mime])) {
                throw new \InvalidArgumentException('invalid_photo_type_or_size');
            }
            $image = @getimagesize($path);
            if ($image === false || ($image['mime'] ?? '') !== $mime
                || $image[0] < 1 || $image[1] < 1
                || $image[0] * $image[1] > 40000000) {
                throw new \InvalidArgumentException('invalid_photo_dimensions');
            }
            $hash = hash_file('sha256', $path);
            if (!is_string($hash)) {
                throw new \RuntimeException('photo_hash_failed');
            }
            $validated[$hash] = [$path, $mime, $types[$mime]];
        }
        $this->db->beginTransaction();
        try {
            // Serialize additions for this intake and bind only to Kozijn Klaar.
            $q = $this->db->prepare("SELECT r.id, d.payload_json, d.payload_sha256 FROM office_intake_requests r
                JOIN office_intake_kozijnklaar_details d ON d.request_id = r.id
                WHERE r.source = 'kozijnklaar' AND r.source_request_id = ? FOR UPDATE");
            $q->execute([$sourceRequestId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                throw new \InvalidArgumentException('photo_intake_not_found');
            }
            $json = $row['payload_json'];
            if (!hash_equals($row['payload_sha256'], hash('sha256', $json))) {
                throw new \RuntimeException('intake_details_integrity_failed');
            }
            $details = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            if (($details['benefit']['answers']['photos'] ?? null) !== 'yes') {
                throw new \InvalidArgumentException('photo_answer_not_yes');
            }
            $q = $this->db->prepare('SELECT sha256, document_id FROM office_intake_kozijnklaar_photos WHERE request_id = ?');
            $q->execute([$id]);
            $existing = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            if (count($existing + $validated) > 10) {
                throw new \InvalidArgumentException('photo_limit_exceeded');
            }
            $ids = [];
            foreach ($validated as $hash => [$path, $mime, $ext]) {
                if (isset($existing[$hash])) {
                    $ids[] = (int) $existing[$hash];
                    continue;
                }
                $stored = $this->storage->put($path);
                if (!hash_equals($hash, $stored['sha256'])) {
                    throw new \RuntimeException('photo_changed');
                }
                $name = 'kozijn-' . substr($hash, 0, 16) . '.' . $ext;
                $doc = $this->documents->register($stored, 'Kozijn Klaar foto', $name, $mime,
                    'kozijnklaar', $sourceRequestId);
                $insert = $this->db->prepare('INSERT INTO office_intake_kozijnklaar_photos (request_id, sha256, document_id) VALUES (?, ?, ?)');
                $insert->execute([$id, $hash, $doc]);
                $ids[] = $doc;
            }
            $this->db->commit();
            return $ids;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            // Unregistered private originals remain inaccessible; reconcile via storage maintenance.
            throw $e;
        }
    }
}
