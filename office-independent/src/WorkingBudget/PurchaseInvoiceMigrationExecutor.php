<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceMigration.php';

final class PurchaseInvoiceMigrationExecutor
{
    public static function apply(
        PDO $db,
        string $expectedChecksum
    ): array {
        if (PHP_SAPI !== 'cli' ||
            $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' ||
            $db->inTransaction()) {
            throw new DomainException(
                'Isolated CLI migration required.'
            );
        }

        $database = $db->query(
            'SELECT DATABASE()'
        )->fetchColumn();

        if ($database !== 'purchase_invoice_reconciliation_ci') {
            throw new DomainException(
                'Migration restricted to isolated CI database.'
            );
        }

        if (getenv('OFFICE_RECONCILIATION_CI_MIGRATION')
            !== 'enabled') {
            throw new DomainException(
                'Explicit CI migration activation required.'
            );
        }

        $checksum =
            PurchaseInvoiceEvidenceSchema::checksum();

        if (!hash_equals($checksum,$expectedChecksum)) {
            throw new DomainException(
                'Migration checksum mismatch.'
            );
        }

        $lock = 'purchase_invoice_reconciliation_ci_migration';

        $q = $db->prepare('SELECT GET_LOCK(?,0)');
        $q->execute([$lock]);

        if ((int)$q->fetchColumn() !== 1) {
            throw new DomainException(
                'Migration lock unavailable.'
            );
        }

        try {
            $plan = PurchaseInvoiceMigration::plan($db);

            if ($plan['state'] === 'verified') {
                return [
                    'state' => 'already_verified',
                    'database_changed' => false,
                ];
            }

            if ($plan['state'] !== 'ready_for_review' ||
                ($plan['blockers'] ?? []) !== []) {
                throw new DomainException(
                    'Migration prerequisites not satisfied.'
                );
            }

            $statements =
                PurchaseInvoiceEvidenceSchema::statements();

            if (count($statements) !== 3) {
                throw new DomainException(
                    'Unexpected migration statement count.'
                );
            }

            foreach ($statements as $statement) {
                if (!preg_match(
                    '/^\s*CREATE\s+TABLE\b/i',
                    $statement
                )) {
                    throw new DomainException(
                        'Unexpected migration statement.'
                    );
                }
            }

            // MariaDB DDL commits implicitly.
            // Incomplete installation remains fail-closed.

            $db->query(
                'SELECT migration_id,checksum
                 FROM office_development_migrations
                 WHERE 1=0'
            );

            foreach ($statements as $statement) {
                $db->exec($statement);
            }

            $structure =
                PurchaseInvoiceSchemaVerifier::inspect($db);

            if (($structure['structure_verified'] ?? false)
                    !== true ||
                ($structure['blockers'] ?? []) !== []) {
                throw new DomainException(
                    'Migration structure verification failed.'
                );
            }

            $db->prepare(
                'INSERT INTO office_development_migrations
                 (migration_id,checksum) VALUES (?,?)'
            )->execute([
                PurchaseInvoiceEvidenceRegistration::ID,
                $checksum,
            ]);

            PurchaseInvoiceMigration::requireVerified($db);

            $final = PurchaseInvoiceMigration::plan($db);

            if (($final['state'] ?? null) !== 'verified') {
                throw new DomainException(
                    'Final migration verification failed.'
                );
            }

            return [
                'state' => 'installed_verified',
                'migration_id' =>
                    PurchaseInvoiceEvidenceRegistration::ID,
                'checksum' => $checksum,
                'statement_count' => count($statements),
                'database_changed' => true,
                'registration_required' => false,
                'structure_verified' => true,
            ];

        } finally {
            $q = $db->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([$lock]);
        }
    }
}
