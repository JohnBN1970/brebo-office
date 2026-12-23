<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use DomainException;
use Throwable;

final class PurchaseInvoiceReadSnapshot
{
    public static function read(
        PDO $db,
        Closure $reader
    ): array {
        if ($db->inTransaction()) {
            throw new DomainException(
                'Existing transaction not supported.'
            );
        }

        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)
            !== 'mysql') {
            throw new DomainException(
                'MariaDB snapshot required.'
            );
        }

        $db->exec(
            'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
        );

        $db->exec(
            'SET TRANSACTION READ ONLY'
        );

        $db->beginTransaction();

        try {
            $result = $reader();

            if (!is_array($result)) {
                throw new DomainException(
                    'Invalid snapshot result.'
                );
            }

            $db->rollBack();

            return [
                'snapshot_read_completed' => true,
                'data' => $result,
            ];

        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $error;
        }
    }
}
