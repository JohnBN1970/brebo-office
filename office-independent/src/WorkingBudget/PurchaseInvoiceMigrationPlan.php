<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceEvidenceSchema.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceRegistration.php';

final class PurchaseInvoiceMigrationPlan
{
    public static function prerequisites(): array
    {
        return [
            'office_development_migrations'=>[
                'migration_id','checksum',
            ],
            'office_finance_postings'=>[
                'id','source_kind','status',
                'source_hash','snapshot_json',
            ],
            'office_finance_posting_lines'=>[
                'id','posting_id',
                'office_project_id','net_cents',
            ],
            'office_finance_invoices'=>[
                'id','supplier_id',
                'supplier_name','status',
            ],
            'office_work_budget_purchase_orders'=>[
                'id','project_id',
                'supplier_relation_id',
                'order_ref','status',
            ],
            'office_work_budget_purchase_order_lines'=>[
                'id','order_id',
                'quantity_milli','unit_price_cents',
            ],
            'office_crm_relations'=>[
                'id',
            ],
            'office_crm_relation_roles'=>[
                'relation_id','role_code',
            ],
            'office_documents'=>[
                'id','original_id','lifecycle_status',
            ],
            'office_document_originals'=>[
                'id','storage_key','sha256',
                'byte_size','storage_provider',
            ],
            'office_document_contexts'=>[
                'document_id','context_type','context_id',
            ],
            'office_operator_accounts'=>[
                'id','active',
            ],
            'office_module_permissions'=>[
                'operator_id','module','permission',
            ],
            'office_project_memberships'=>[
                'operator_id','project_id','permission',
            ],
        ];
    }

    public static function allowedDatabase(
        string $database
    ): bool {
        return in_array(
            $database,
            [
                'brebo_office_test',
                'purchase_invoice_reconciliation_ci',
            ],
            true
        );
    }

    public static function inspect(PDO $db): array
    {
        if (PHP_SAPI !== 'cli' ||
            $db->inTransaction()) {
            throw new DomainException(
                'Migration inspection requires CLI.'
            );
        }

        $driver = $db->getAttribute(
            PDO::ATTR_DRIVER_NAME
        );

        if ($driver !== 'mysql') {
            throw new DomainException(
                'MariaDB migration inspection required.'
            );
        }

        $database = (string)$db
            ->query('SELECT DATABASE()')
            ->fetchColumn();

        if (!self::allowedDatabase($database)) {
            throw new DomainException(
                'Database outside migration test scope.'
            );
        }

        $catalog = [];

        $q = $db->query(
            "SELECT c.TABLE_NAME,c.COLUMN_NAME,t.ENGINE
             FROM information_schema.COLUMNS c
             JOIN information_schema.TABLES t
               ON t.TABLE_SCHEMA=c.TABLE_SCHEMA
              AND t.TABLE_NAME=c.TABLE_NAME
             WHERE c.TABLE_SCHEMA=DATABASE()
               AND t.TABLE_TYPE='BASE TABLE'"
        );

        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $table = $row['TABLE_NAME'];

            $catalog[$table]['engine'] =
                $row['ENGINE'];

            $catalog[$table]['columns'][] =
                $row['COLUMN_NAME'];
        }

        $recorded = null;

        if (isset(
            $catalog['office_development_migrations']
        )) {
            $q = $db->prepare(
                'SELECT checksum
                 FROM office_development_migrations
                 WHERE migration_id=?'
            );

            $q->execute([
                PurchaseInvoiceEvidenceRegistration::ID
            ]);

            $value = $q->fetchColumn();

            $recorded = $value === false
                ? null
                : (string)$value;
        }

        return self::evaluate(
            $database,$catalog,$recorded
        );
    }

    public static function evaluate(
        string $database,
        array $catalog,
        ?string $recorded
    ): array {
        if (!self::allowedDatabase($database)) {
            throw new DomainException(
                'Database outside migration test scope.'
            );
        }

        $blockers = [];

        foreach (
            self::prerequisites()
            as $table=>$required
        ) {
            if (!isset($catalog[$table])) {
                $blockers[] =
                    'missing_table:'.$table;

                continue;
            }

            if (($catalog[$table]['engine'] ?? '')
                !== 'InnoDB') {
                $blockers[] =
                    'invalid_engine:'.$table;
            }

            foreach (
                array_diff(
                    $required,
                    $catalog[$table]['columns'] ?? []
                )
                as $column
            ) {
                $blockers[] =
                    'missing_column:'.
                    $table.'.'.$column;
            }
        }

        $targets = [
            PurchaseInvoiceEvidenceSchema::SUPPLIERS,
            PurchaseInvoiceEvidenceSchema::ALLOCATIONS,
            PurchaseInvoiceEvidenceSchema::AUDIT,
        ];

        $present = [];

        foreach ($targets as $table) {
            if (isset($catalog[$table])) {
                $present[] = $table;
            }
        }

        $checksum =
            PurchaseInvoiceEvidenceSchema::checksum();

        if ($recorded !== null &&
            !hash_equals($checksum,$recorded)) {
            $blockers[] = 'checksum_mismatch';
        }

        if ($present !== [] &&
            count($present) !== count($targets)) {
            $blockers[] = 'partial_evidence_schema';
        }

        if ($recorded === null &&
            $present !== []) {
            $blockers[] = 'unregistered_evidence_schema';
        }

        if ($recorded !== null &&
            count($present) !== count($targets)) {
            $blockers[] = 'registered_tables_missing';
        }

        $state = 'blocked';

        if ($blockers === []) {
            $state = $recorded === null
                ? 'create_candidate'
                : 'registered_requires_structure_check';
        }

        return [
            'database'=>$database,
            'migration_id'=>
                PurchaseInvoiceEvidenceRegistration::ID,
            'checksum'=>$checksum,
            'state'=>$state,
            'blockers'=>$blockers,
            'target_tables'=>$targets,
            'existing_target_tables'=>$present,
            'structure_verified'=>false,
            'execution_authorized'=>false,
            'database_changed'=>false,
        ];
    }
}
