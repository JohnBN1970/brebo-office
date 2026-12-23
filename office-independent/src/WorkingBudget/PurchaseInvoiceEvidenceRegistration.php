<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceEvidenceSchema.php';
require_once __DIR__.'/PurchaseInvoiceAccess.php';

final class PurchaseInvoiceEvidenceRegistration
{
    public const ID =
        'purchase-invoice-evidence-20261223-v1';

    public static function registered(PDO $db): bool
    {
        $tables = [
            PurchaseInvoiceEvidenceSchema::SUPPLIERS,
            PurchaseInvoiceEvidenceSchema::ALLOCATIONS,
            PurchaseInvoiceEvidenceSchema::AUDIT,
        ];

        $driver = $db->getAttribute(
            PDO::ATTR_DRIVER_NAME
        );

        if (!in_array(
            $driver,['mysql','sqlite'],true
        )) {
            throw new DomainException(
                'Unsupported evidence database.'
            );
        }

        $sql = $driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master
               WHERE type='table' AND name=?"
            : "SELECT 1 FROM information_schema.TABLES
               WHERE TABLE_SCHEMA=DATABASE()
                 AND TABLE_NAME=?
                 AND TABLE_TYPE='BASE TABLE'";

        $q = $db->prepare($sql);

        $present = 0;

        foreach ($tables as $table) {
            $q->execute([$table]);

            if ($q->fetchColumn() !== false) {
                $present++;
            }
        }

        $q->execute([
            'office_development_migrations'
        ]);

        $registryExists =
            $q->fetchColumn() !== false;

        $recorded = false;

        if ($registryExists) {
            $q = $db->prepare(
                'SELECT checksum
                 FROM office_development_migrations
                 WHERE migration_id=?'
            );

            $q->execute([self::ID]);

            $recorded = $q->fetchColumn();
        }

        if ($present === 0 && $recorded === false) {
            return false;
        }

        if ($present !== count($tables) ||
            !is_string($recorded) ||
            !hash_equals(
                PurchaseInvoiceEvidenceSchema::checksum(),
                $recorded
            )) {
            throw new DomainException(
                'Evidence migration incomplete or unverified.'
            );
        }

        return true;
    }
}
