<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use Brebo\Office\Documents\OfficeDocumentAccessGate;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Documents\OfficeDocumentTypes;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use PDO;
use RuntimeException;
use Closure;
require_once dirname(__DIR__).'/Materials/MaterialManagedExtraction.php';
use Throwable;

/**
 * Stores an agreement through the canonical Office Documents registry.
 * The caller must pass the authenticated operator and a server-side ACL callback.
 */
final class OfficeCrmDealContractDocument
{
    public function __construct(
        private readonly PDO $db,
        private readonly OfficePrivateFileStorage $storage,
        private readonly OfficeDocumentRegistry $registry
    ) {}

    /**
     * @param array<string,mixed> $upload PHP upload descriptor
     * @param callable(string,string,string,string):bool $canAccessContext
     */
    public function registerAgreement(
        int $operatorId,
        int $opportunityId,
        array $upload,
        callable $canAccessContext
    ): int {
        if ($operatorId < 1 || $opportunityId < 1
            || !OfficeDocumentTypes::isAllowedInContext('overeenkomst', 'crm')) {
            throw new RuntimeException('crm_agreement_registration_denied');
        }

        $path = $upload['tmp_name'] ?? null;
        $filename = $upload['name'] ?? null;
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path)
            || !is_uploaded_file($path) || !is_string($filename)) {
            throw new RuntimeException('crm_agreement_upload_invalid');
        }
        $filename = trim(basename(str_replace('\\', '/', $filename)));
        $size = filesize($path);
        if ($filename === '' || strlen($filename) > 255 || $size === false
            || $size < 1 || $size > 25 * 1024 * 1024
            || (new \finfo(FILEINFO_MIME_TYPE))->file($path) !== 'application/pdf') {
            throw new RuntimeException('crm_agreement_pdf_invalid');
        }

        $contexts = (new OfficeCrmDocumentContextAccess($this->db))
            ->contextsForOpportunity($operatorId, $opportunityId, 'upload');
        $gate = new OfficeDocumentAccessGate(\Closure::fromCallable($canAccessContext));
        $gate->requireAccess((string)$operatorId, $contexts, 'upload');

        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
            $stored = $this->storage->put($path);
            $documentId = $this->registry->register(
                $stored,
                $filename,
                $filename,
                'application/pdf',
                'office_crm_agreement',
                (string)$opportunityId
            );
            foreach ($contexts as $context) {
                $this->registry->attachContext(
                    $documentId,
                    $context['context_type'],
                    $context['context_id'],
                    'contractual'
                );
            }
            if ($ownsTransaction) $this->db->commit();
            return $documentId;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /** Recognition remains a proposal; only an explicit user confirmation may persist it. */
    public static function recognizedFields(string $extractedText): array
    {
        if (strlen($extractedText) > 2_000_000) {
            throw new RuntimeException('crm_agreement_text_too_large');
        }
        return OfficeDealContract::recognize($extractedText);
    }

    /**
     * Extract native PDF text/OCR through the existing managed Office provider.
     * Results are proposals only; the user must inspect and confirm them in Documents.
     *
     * @return array{status:string,fields:array<string,string>,extractor?:string}
     */
    public static function recognizedFieldsFromBytes(
        string $bytes,
        string $mime,
        string $filename,
        ?Closure $extractor = null
    ): array {
        if ($bytes === '' || strlen($bytes) > 25 * 1024 * 1024
            || $mime !== 'application/pdf' || $filename === '') {
            throw new RuntimeException('crm_agreement_extraction_input_invalid');
        }
        $extractor ??= \Brebo\Office\Materials\MaterialManagedExtraction::fromEnvironment();
        if ($extractor === null) return ['status' => 'not_configured', 'fields' => []];
        $result = $extractor($bytes, $mime, $filename);
        if (!is_array($result) || ($result['status'] ?? null) !== 'extracted'
            || !is_string($result['text'] ?? null) || trim($result['text']) === '') {
            return ['status' => 'unavailable', 'fields' => []];
        }
        $extractedText = trim($result['text']);
        return [
            'status' => 'proposal',
            'fields' => self::recognizedFields($extractedText),
            'text' => mb_substr($extractedText, 0, 300000),
            'extractor' => is_string($result['extractor'] ?? null) ? $result['extractor'] : 'office_managed',
        ];
    }
}
