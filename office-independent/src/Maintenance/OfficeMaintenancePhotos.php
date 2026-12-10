<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use Brebo\Office\Documents\OfficeDocumentAccessGate;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Documents\OfficeReportPhotoInstrument;
use DomainException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__.'/OfficeMaintenanceAccess.php';
require_once dirname(__DIR__).'/Documents/OfficeDocumentAccessGate.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
require_once dirname(__DIR__).'/Documents/OfficeReportPhotoInstrument.php';

/**
 * Reads existing private Office originals after building/document authorization.
 * Captured JPEG bytes belong to the immutable maintenance snapshot: no new store,
 * browser-supplied image bytes, public file paths or live links in an issued report.
 */
final class OfficeMaintenancePhotos
{
    public const MAX_SOURCE_BYTES = 16000000;
    public const MAX_PIXELS = 12000000;
    public const MAX_IMAGE_BYTES = 2097152;
    public const MAX_TOTAL_BYTES = 5242880;
    public const MAX_PHOTOS = 40;

    private readonly OfficeMaintenanceAccess $access;
    private ?OfficePrivateFileStorage $storage = null;

    public function __construct(private readonly PDO $db, private readonly ?string $storageRoot = null)
    {
        $this->access = new OfficeMaintenanceAccess($db);
    }

    /**
     * Only defects in the server-calculated report selection are considered.
     * Preview: unavailable images remain explicit; issue: any such image blocks.
     * Duplicate document links count for every copied image in the snapshot limit.
     * @return list<array<string,mixed>>
     */
    public function capture(int $actor, int $buildingId, array $dossier, array $plan, bool $requireAll = false): array
    {
        $this->access->require($actor, $buildingId);
        if (!isset($plan['selected_element_ids']) || !is_array($plan['selected_element_ids'])) {
            throw new DomainException('Fotoselectie ontbreekt in de rapportberekening.');
        }
        $selected = array_fill_keys(array_map('strval', $plan['selected_element_ids']), true);
        $defects = array_values(array_filter($dossier['defects'] ?? [], static fn(array $defect): bool =>
            isset($selected[(string)($defect['element_id'] ?? '')])
            && ($defect['photo_document_id'] ?? null) !== null));
        if (count($defects) > self::MAX_PHOTOS) {
            throw new DomainException('Een rapport kan maximaal '.self::MAX_PHOTOS.' gekoppelde foto’s bevatten. Maak een kleinere rapportselectie.');
        }
        if ($defects === []) return [];

        // The building ACL has just been checked. EVERY document context must be
        // this exact building, even if the actor also has access to other contexts.
        $gate = new OfficeDocumentAccessGate(static fn(string $who, string $type, string $id, string $action): bool =>
            $who === (string)$actor && $type === 'building' && $id === (string)$buildingId && $action === 'read');
        $photos = [];
        $cache = [];
        $totalBytes = 0;
        foreach ($defects as $defect) {
            $documentId = self::documentId($defect['photo_document_id']);
            $photo = [
                'defect_id'=>(string)($defect['id'] ?? ''),
                'document_id'=>$documentId,
                'caption'=>self::caption($defect),
            ];
            try {
                if ($documentId === null) throw new RuntimeException('maintenance_photo_document_denied');
                $asset = $cache[$documentId] ?? $this->resolve($actor, $documentId, $gate);
                if ($totalBytes + $asset['byte_size'] > self::MAX_TOTAL_BYTES) {
                    throw new RuntimeException('maintenance_photo_total_size');
                }
                $totalBytes += $asset['byte_size'];
                $cache[$documentId] = $asset;
                $photos[] = $photo + ['status'=>'ready'] + $asset;
            } catch (Throwable $error) {
                $message = self::unavailableMessage($error);
                if ($requireAll) {
                    throw new DomainException('Rapport kan niet worden vastgesteld. '.$message.' Controleer de foto bij gebrek '.$photo['defect_id'].'.', 0, $error);
                }
                $photos[] = $photo + ['status'=>'unavailable', 'message'=>$message];
            }
        }
        return $photos;
    }

    /** Read one existing building photo for inspection, independently of a saved defect.
     * This is a private source read, not AI authorization or an external transmission.
     */
    public function inspectionPhoto(int $actor, int $buildingId, int $documentId): array
    {
        $this->access->require($actor, $buildingId);
        $gate = new OfficeDocumentAccessGate(static fn(string $who, string $type, string $id, string $action): bool =>
            $who === (string)$actor && $type === 'building' && $id === (string)$buildingId && $action === 'read');
        try {
            if ($documentId < 1) throw new RuntimeException('maintenance_photo_document_denied');
            return ['document_id'=>$documentId, 'status'=>'ready'] + $this->resolve($actor, $documentId, $gate);
        } catch (Throwable $error) {
            throw new DomainException(self::unavailableMessage($error), 0, $error);
        }
    }

    /** Validate the frozen bytes without accessing the original or its current ACL. */
    public static function decode(array $photo): ?string
    {
        $encoded = $photo['data_base64'] ?? null;
        $sha = $photo['sha256'] ?? null;
        $originalSha = $photo['original_sha256'] ?? null;
        if (($photo['status'] ?? null) !== 'ready' || ($photo['mime_type'] ?? null) !== 'image/jpeg'
            || !is_string($encoded) || $encoded === '' || strlen($encoded) > (int)ceil(self::MAX_IMAGE_BYTES / 3) * 4
            || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha)
            || !is_string($originalSha) || !preg_match('/^[a-f0-9]{64}$/D', $originalSha)) return null;
        $bytes = base64_decode($encoded, true);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES
            || base64_encode($bytes) !== $encoded || !hash_equals($sha, hash('sha256', $bytes))) return null;
        $info = self::jpegInfo($bytes);
        if ($info === null || ($photo['width'] ?? null) !== $info[0] || ($photo['height'] ?? null) !== $info[1]
            || (isset($photo['byte_size']) && $photo['byte_size'] !== strlen($bytes))) return null;
        return $bytes;
    }

    private function resolve(int $actor, int $documentId, OfficeDocumentAccessGate $gate): array
    {
        $contexts = $this->db->prepare('SELECT context_type,context_id FROM office_document_contexts WHERE document_id=?');
        $contexts->execute([$documentId]);
        $gate->requireAccess((string)$actor, $contexts->fetchAll(PDO::FETCH_ASSOC), 'read');
        $query = $this->db->prepare('SELECT d.mime_type,d.lifecycle_status,o.sha256,o.storage_provider,o.storage_key,o.byte_size
            FROM office_documents d JOIN office_document_originals o ON o.id=d.original_id WHERE d.id=?');
        $query->execute([$documentId]);
        $document = $query->fetch(PDO::FETCH_ASSOC);
        if (!$document || $document['lifecycle_status'] !== 'active'
            || !in_array($document['mime_type'], ['image/jpeg','image/png'], true)
            || $document['storage_provider'] !== 'office_private'
            || !is_string($document['sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $document['sha256'])
            || $document['storage_key'] !== 'originals/'.substr($document['sha256'], 0, 2).'/'.$document['sha256']) {
            throw new RuntimeException('maintenance_photo_document_denied');
        }
        $expectedSize = self::documentId($document['byte_size']);
        if ($expectedSize === null || $expectedSize > self::MAX_SOURCE_BYTES) {
            throw new RuntimeException('maintenance_photo_source_size');
        }

        $path = $this->storage()->authorizedPath($document['storage_key']);
        clearstatcache(true, $path);
        $size = @filesize($path);
        if (!is_readable($path) || $size !== $expectedSize) throw new RuntimeException('maintenance_photo_integrity');
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_SOURCE_BYTES + 1);
        if (!is_string($bytes) || strlen($bytes) !== $expectedSize || strlen($bytes) > self::MAX_SOURCE_BYTES
            || !hash_equals($document['sha256'], hash('sha256', $bytes))) {
            throw new RuntimeException('maintenance_photo_integrity');
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || ($info['mime'] ?? null) !== $document['mime_type'] || $info[0] < 1 || $info[1] < 1
            || $info[0] * $info[1] > self::MAX_PIXELS) throw new RuntimeException('maintenance_photo_invalid');
        if ($info['mime'] === 'image/jpeg' && (!self::jpegStructure($bytes) || !self::jpegDecodes($bytes))) {
            throw new RuntimeException('maintenance_photo_invalid');
        }

        // Existing PDF writer accepts RGB JPEG directly. The shared Office image
        // instrument converts PNG/non-RGB/large JPEG to a white-backed 1600px JPEG.
        if ($info['mime'] !== 'image/jpeg' || ($info['channels'] ?? null) !== 3 || ($info['bits'] ?? null) !== 8
            || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            if (!extension_loaded('gd') || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
                throw new RuntimeException('maintenance_photo_conversion_unavailable');
            }
            $rendered = OfficeReportPhotoInstrument::render(['bytes'=>$bytes]);
            $bytes = $rendered['bytes'];
            $info = self::jpegInfo($bytes);
        }
        if ($info === null || strlen($bytes) > self::MAX_IMAGE_BYTES) throw new RuntimeException('maintenance_photo_image_size');
        return [
            'mime_type'=>'image/jpeg', 'width'=>$info[0], 'height'=>$info[1],
            'sha256'=>hash('sha256', $bytes), 'original_sha256'=>$document['sha256'],
            'byte_size'=>strlen($bytes), 'data_base64'=>base64_encode($bytes),
        ];
    }

    private function storage(): OfficePrivateFileStorage
    {
        // Same configured private root as Projectmanager/Rapportagestudio. Empty
        // dossiers do not initialize storage and never create directories or DDL.
        return $this->storage ??= new OfficePrivateFileStorage($this->storageRoot ?? (string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT'));
    }

    private static function documentId(mixed $value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string)$value)) return null;
        $id = filter_var($value, FILTER_VALIDATE_INT);
        return is_int($id) && $id > 0 ? $id : null;
    }

    private static function jpegInfo(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || ($info['mime'] ?? null) !== 'image/jpeg' || ($info['channels'] ?? null) !== 3
            || ($info['bits'] ?? null) !== 8 || $info[0] < 1 || $info[1] < 1
            || $info[0] * $info[1] > self::MAX_PIXELS || !self::jpegStructure($bytes) || !self::jpegDecodes($bytes)) return null;
        return $info;
    }

    private static function jpegDecodes(string $bytes): bool
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring')) return true;
        // libjpeg can return partial pixels together with a truncation warning.
        // Such recovery is unsuitable for a supposedly complete inspection photo.
        $warning = false;
        $decoded = false;
        set_error_handler(static function () use (&$warning): bool { $warning = true; return true; }, E_WARNING);
        try {
            $decoded = imagecreatefromstring($bytes);
            return $decoded !== false && !$warning;
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
            if ($decoded !== false) imagedestroy($decoded);
        }
    }

    /**
     * Bounds-check a complete standard sequential/progressive JPEG stream. In a
     * runtime without GD this keeps the existing direct-JPEG PDF path usable,
     * while rejecting header-only images, incomplete segments and missing scans.
     * This is a structure check, not a second JPEG entropy-decoding engine.
     */
    private static function jpegStructure(string $bytes): bool
    {
        $length = strlen($bytes);
        if ($length < 4 || substr($bytes, 0, 2) !== "\xff\xd8") return false;
        $offset = 2;
        $frame = [];
        $frameType = null;
        $quantization = [];
        $huffman = [];
        $inScan = false;
        $scanData = false;
        while ($offset < $length) {
            if ($inScan) {
                $markerStart = strpos($bytes, "\xff", $offset);
                if ($markerStart === false) return false;
                if ($markerStart > $offset) $scanData = true;
                $offset = $markerStart;
            }
            if ($bytes[$offset] !== "\xff") return false;
            while ($offset < $length && $bytes[$offset] === "\xff") $offset++;
            if ($offset >= $length) return false;
            $marker = ord($bytes[$offset++]);
            if ($inScan && $marker === 0) { $scanData = true; continue; } // Escaped entropy byte.
            if ($inScan && $marker >= 0xd0 && $marker <= 0xd7) {
                if (!$scanData) return false;
                $scanData = false;
                continue;
            }
            if ($marker === 0xd9) return $inScan && $scanData && $offset === $length;
            if ($inScan && !$scanData) return false;
            $inScan = false;
            if ($marker === 0 || $marker === 1 || ($marker >= 0xd0 && $marker <= 0xd8) || $offset + 2 > $length) return false;
            $segmentLength = ord($bytes[$offset]) * 256 + ord($bytes[$offset + 1]);
            $segmentEnd = $offset + $segmentLength;
            if ($segmentLength < 2 || $segmentEnd > $length) return false;

            if (in_array($marker, [0xc0,0xc1,0xc2], true)) {
                if ($frame !== [] || $segmentLength < 8) return false;
                $components = ord($bytes[$offset + 7]);
                if ($components < 1 || $components > 4 || $segmentLength !== 8 + $components * 3
                    || !in_array(ord($bytes[$offset + 2]), [8,12], true)) return false;
                $frameType = $marker;
                for ($i=0; $i<$components; $i++) {
                    $at = $offset + 8 + $i * 3;
                    $component = ord($bytes[$at]);
                    $sampling = ord($bytes[$at + 1]);
                    $table = ord($bytes[$at + 2]);
                    if (isset($frame[$component]) || ($sampling >> 4) < 1 || ($sampling >> 4) > 4
                        || ($sampling & 15) < 1 || ($sampling & 15) > 4 || $table > 3) return false;
                    $frame[$component] = $table;
                }
            } elseif ($marker === 0xdb) {
                for ($at=$offset+2; $at<$segmentEnd;) {
                    $table = ord($bytes[$at++]);
                    $precision = $table >> 4;
                    if ($precision > 1 || ($table & 15) > 3) return false;
                    $at += 64 * ($precision + 1);
                    if ($at > $segmentEnd) return false;
                    $quantization[$table & 15] = true;
                }
            } elseif ($marker === 0xc4) {
                for ($at=$offset+2; $at<$segmentEnd;) {
                    if ($at + 17 > $segmentEnd) return false;
                    $table = ord($bytes[$at++]);
                    if (($table >> 4) > 1 || ($table & 15) > 3) return false;
                    $symbols = 0;
                    for ($i=0; $i<16; $i++) $symbols += ord($bytes[$at++]);
                    if ($symbols < 1 || $symbols > 256 || $at + $symbols > $segmentEnd) return false;
                    $at += $symbols;
                    $huffman[$table] = true;
                }
            } elseif ($marker === 0xdd && $segmentLength !== 4) return false;
            elseif ($marker === 0xda) {
                if ($frame === [] || $segmentLength < 8) return false;
                $components = ord($bytes[$offset + 2]);
                if ($components < 1 || $components > count($frame) || $segmentLength !== 6 + $components * 2) return false;
                $spectralStart = ord($bytes[$segmentEnd - 3]);
                $spectralEnd = ord($bytes[$segmentEnd - 2]);
                $approximation = ord($bytes[$segmentEnd - 1]);
                if ($spectralStart > $spectralEnd || $spectralEnd > 63 || ($approximation >> 4) > 13 || ($approximation & 15) > 13) return false;
                if ($frameType !== 0xc2 && ($spectralStart !== 0 || $spectralEnd !== 63 || $approximation !== 0)) return false;
                if ($frameType === 0xc2 && (($spectralStart === 0 && $spectralEnd !== 0) || ($spectralStart > 0 && $components !== 1)
                    || (($approximation >> 4) !== 0 && ($approximation >> 4) !== ($approximation & 15) + 1))) return false;
                $seen = [];
                for ($i=0; $i<$components; $i++) {
                    $at = $offset + 3 + $i * 2;
                    $component = ord($bytes[$at]);
                    $tables = ord($bytes[$at + 1]);
                    if (!isset($frame[$component], $quantization[$frame[$component]]) || isset($seen[$component])
                        || ($tables >> 4) > 3 || ($tables & 15) > 3) return false;
                    if ($spectralStart === 0 && ($approximation >> 4) === 0 && !isset($huffman[$tables >> 4])) return false;
                    if ($spectralEnd > 0 && !isset($huffman[0x10 | ($tables & 15)])) return false;
                    $seen[$component] = true;
                }
                $inScan = true;
                $scanData = false;
            }
            $offset = $segmentEnd;
        }
        return false;
    }

    private static function caption(array $defect): string
    {
        $caption = is_string($defect['photo_caption'] ?? null) ? trim($defect['photo_caption']) : '';
        if ($caption === '') $caption = is_string($defect['description'] ?? null) ? trim($defect['description']) : '';
        if ($caption === '' || preg_match('//u', $caption) !== 1) return 'Inspectiefoto';
        return mb_substr($caption, 0, 500, 'UTF-8');
    }

    private static function unavailableMessage(Throwable $error): string
    {
        return match ($error->getMessage()) {
            'maintenance_photo_conversion_unavailable'=>'Foto niet beschikbaar: beeldconversie is op deze omgeving niet beschikbaar. Gebruik een RGB-JPEG van maximaal 2 MiB.',
            'maintenance_photo_source_size'=>'Foto niet beschikbaar: het bronbestand is groter dan 16 MB of heeft geen geldige bestandsgrootte.',
            'maintenance_photo_image_size'=>'Foto niet beschikbaar: het verwerkte beeld overschrijdt de grens van 2 MiB of is geen ondersteunde JPEG.',
            'maintenance_photo_total_size'=>'Foto niet beschikbaar: de rapportselectie overschrijdt het gezamenlijke fotobudget van 5 MiB. Maak een kleinere selectie.',
            'maintenance_photo_invalid'=>'Foto niet beschikbaar: het bestand is geen geldige JPEG/PNG van maximaal 12 megapixels.',
            default=>'Foto niet beschikbaar. Het gekoppelde gebouwdocument kan niet veilig worden gelezen.',
        };
    }
}
