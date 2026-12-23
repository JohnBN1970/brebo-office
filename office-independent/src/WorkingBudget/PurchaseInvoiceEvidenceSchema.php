<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceEvidenceSchema
{
    public const SUPPLIERS =
        'office_purchase_invoice_supplier_links';

    public const ALLOCATIONS =
        'office_purchase_invoice_allocations';

    public const AUDIT =
        'office_purchase_invoice_evidence_audit';

    public static function statements(
        bool $sqlite = false
    ): array {
        $id = $sqlite
            ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
            : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';

        $tail = $sqlite
            ? ''
            : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        return [
            "CREATE TABLE ".self::SUPPLIERS." (
                project_id BIGINT NOT NULL,
                relation_id BIGINT NOT NULL,
                supplier_id BIGINT NOT NULL,
                source_document_id BIGINT NOT NULL,
                source_sha256 CHAR(64) NOT NULL,
                source_reference VARCHAR(255) NOT NULL,
                verified_by VARCHAR(128) NOT NULL,
                verified_at VARCHAR(32) NOT NULL,
                revision INTEGER NOT NULL DEFAULT 1,
                PRIMARY KEY(project_id,relation_id),
                UNIQUE(project_id,supplier_id)
            )".$tail,

            "CREATE TABLE ".self::ALLOCATIONS." (
                invoice_line_id BIGINT NOT NULL PRIMARY KEY,
                posting_id BIGINT NOT NULL,
                project_id BIGINT NOT NULL,
                order_id BIGINT NOT NULL,
                order_ref VARCHAR(255) NOT NULL,
                supplier_id BIGINT NOT NULL,
                amount_cents BIGINT NOT NULL,
                source_document_id BIGINT NOT NULL,
                source_sha256 CHAR(64) NOT NULL,
                source_reference VARCHAR(255) NOT NULL,
                posting_source_hash CHAR(64) NOT NULL,
                verified_by VARCHAR(128) NOT NULL,
                verified_at VARCHAR(32) NOT NULL,
                revision INTEGER NOT NULL DEFAULT 1,
                UNIQUE(source_sha256,source_reference)
            )".$tail,

            "CREATE TABLE ".self::AUDIT." (
                id $id,
                entity_type VARCHAR(32) NOT NULL,
                entity_id BIGINT NOT NULL,
                project_id BIGINT NULL,
                event_type VARCHAR(32) NOT NULL,
                operator_id VARCHAR(128) NOT NULL,
                reason VARCHAR(500) NOT NULL,
                previous_json TEXT NULL,
                snapshot_json TEXT NOT NULL,
                created_at VARCHAR(32) NOT NULL
            )".$tail,
        ];
    }

    public static function checksum(): string
    {
        return hash(
            'sha256',
            implode("\n",self::statements())
        );
    }
}
