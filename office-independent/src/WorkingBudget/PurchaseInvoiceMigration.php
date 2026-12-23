<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceMigrationPlan.php';
require_once __DIR__.'/PurchaseInvoiceSchemaVerifier.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceSchema.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceRegistration.php';

final class PurchaseInvoiceMigration
{
    public static function plan(PDO $db): array
    {
        $plan = PurchaseInvoiceMigrationPlan::inspect($db);

        $structure = null;

        if ($plan['state'] ===
            'registered_requires_structure_check') {
            $structure =
                PurchaseInvoiceSchemaVerifier::inspect($db);
        }

        return self::combine($plan,$structure);
    }

    public static function combine(
        array $plan,
        ?array $structure
    ): array {
        $result = $plan;

        $result['migration_registered'] = false;
        $result['execution_authorized'] = false;
        $result['database_changed'] = false;
        $result['structure_verified'] = false;

        if (($plan['blockers'] ?? []) !== []) {
            $result['state'] = 'blocked';
            return $result;
        }

        if ($plan['state'] === 'create_candidate') {
            $result['state'] = 'ready_for_review';

            $result['proposed_statements'] =
                PurchaseInvoiceEvidenceSchema::statements();

            return $result;
        }

        if ($plan['state'] !==
            'registered_requires_structure_check') {
            $result['state'] = 'blocked';
            $result['blockers'][] = 'unknown_migration_state';

            return $result;
        }

        if ($structure === null ||
            ($structure['structure_verified'] ?? false)
                !== true ||
            ($structure['blockers'] ?? []) !== []) {
            $result['state'] = 'blocked';

            $result['blockers'] = array_merge(
                $result['blockers'] ?? [],
                $structure['blockers']
                    ?? ['structure_not_verified']
            );

            return $result;
        }

        $result['state'] = 'verified';
        $result['structure_verified'] = true;
        $result['migration_registered'] = true;

        return $result;
    }

    public static function requireVerified(
        PDO $db
    ): void {
        if (!PurchaseInvoiceEvidenceRegistration::registered(
            $db
        )) {
            throw new DomainException(
                'Purchase invoice migration unavailable.'
            );
        }

        if ($db->getAttribute(
            PDO::ATTR_DRIVER_NAME
        ) !== 'mysql') {
            throw new DomainException(
                'MariaDB runtime verification required.'
            );
        }

        $structure =
            PurchaseInvoiceSchemaVerifier::inspect($db);

        if (!$structure['structure_verified']) {
            throw new DomainException(
                'Purchase invoice schema invalid.'
            );
        }
    }
}
