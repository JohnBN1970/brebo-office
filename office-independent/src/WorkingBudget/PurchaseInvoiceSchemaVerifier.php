<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceEvidenceSchema.php';

final class PurchaseInvoiceSchemaVerifier
{
    public static function expected(): array
    {
        return [
            PurchaseInvoiceEvidenceSchema::SUPPLIERS=>[
                'columns'=>[
                    'project_id'=>'bigint',
                    'relation_id'=>'bigint',
                    'supplier_id'=>'bigint',
                    'source_document_id'=>'bigint',
                    'source_sha256'=>'char(64)',
                    'source_reference'=>'varchar(255)',
                    'verified_by'=>'varchar(128)',
                    'verified_at'=>'varchar(32)',
                    'revision'=>'int',
                ],
                'primary'=>['project_id','relation_id'],
                'unique'=>[
                    ['project_id','supplier_id'],
                ],
                'nullable'=>[],
            ],
            PurchaseInvoiceEvidenceSchema::ALLOCATIONS=>[
                'columns'=>[
                    'invoice_line_id'=>'bigint',
                    'posting_id'=>'bigint',
                    'project_id'=>'bigint',
                    'order_id'=>'bigint',
                    'order_ref'=>'varchar(255)',
                    'supplier_id'=>'bigint',
                    'amount_cents'=>'bigint',
                    'source_document_id'=>'bigint',
                    'source_sha256'=>'char(64)',
                    'source_reference'=>'varchar(255)',
                    'posting_source_hash'=>'char(64)',
                    'verified_by'=>'varchar(128)',
                    'verified_at'=>'varchar(32)',
                    'revision'=>'int',
                ],
                'primary'=>['invoice_line_id'],
                'unique'=>[
                    [
                        'source_sha256',
                        'source_reference',
                    ],
                ],
                'nullable'=>[],
            ],
            PurchaseInvoiceEvidenceSchema::AUDIT=>[
                'columns'=>[
                    'id'=>'bigint unsigned',
                    'entity_type'=>'varchar(32)',
                    'entity_id'=>'bigint',
                    'project_id'=>'bigint',
                    'event_type'=>'varchar(32)',
                    'operator_id'=>'varchar(128)',
                    'reason'=>'varchar(500)',
                    'previous_json'=>'text',
                    'snapshot_json'=>'text',
                    'created_at'=>'varchar(32)',
                ],
                'primary'=>['id'],
                'unique'=>[],
                'nullable'=>[
                    'project_id',
                    'previous_json',
                ],
            ],
        ];
    }

    private static function normalizeType(
        string $type
    ): string {
        return preg_replace(
            '/^(bigint|int)\(\d+\)(?=\s|$)/',
            '$1',
            strtolower(trim($type))
        );
    }

    public static function inspect(PDO $db): array
    {
        if ($db->getAttribute(
            PDO::ATTR_DRIVER_NAME
        ) !== 'mysql') {
            throw new DomainException(
                'MariaDB schema verification required.'
            );
        }

        $catalog = [];

        foreach (self::expected() as $table=>$spec) {
            $q = $db->prepare(
                "SELECT c.COLUMN_NAME,
                        c.COLUMN_TYPE,
                        c.IS_NULLABLE,
                        c.EXTRA,
                        t.ENGINE
                 FROM information_schema.COLUMNS c
                 JOIN information_schema.TABLES t
                   ON t.TABLE_SCHEMA=c.TABLE_SCHEMA
                  AND t.TABLE_NAME=c.TABLE_NAME
                 WHERE c.TABLE_SCHEMA=DATABASE()
                   AND c.TABLE_NAME=?
                   AND t.TABLE_TYPE='BASE TABLE'"
            );

            $q->execute([$table]);

            foreach (
                $q->fetchAll(PDO::FETCH_ASSOC)
                as $row
            ) {
                $catalog[$table]['engine'] =
                    $row['ENGINE'];

                $catalog[$table]['columns'][
                    $row['COLUMN_NAME']
                ] = [
                    'type'=>$row['COLUMN_TYPE'],
                    'nullable'=>
                        $row['IS_NULLABLE']==='YES',
                    'extra'=>$row['EXTRA'],
                ];
            }

            $q = $db->prepare(
                "SELECT INDEX_NAME,
                        NON_UNIQUE,
                        COLUMN_NAME,
                        SUB_PART
                 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA=DATABASE()
                   AND TABLE_NAME=?
                 ORDER BY INDEX_NAME,SEQ_IN_INDEX"
            );

            $q->execute([$table]);

            foreach (
                $q->fetchAll(PDO::FETCH_ASSOC)
                as $row
            ) {
                if ((int)$row['NON_UNIQUE'] !== 0 ||
                    $row['SUB_PART'] !== null) {
                    continue;
                }

                $catalog[$table]['keys'][
                    $row['INDEX_NAME']
                ][] = $row['COLUMN_NAME'];
            }
        }

        return self::evaluate($catalog);
    }

    public static function evaluate(
        array $catalog
    ): array {
        $errors = [];

        foreach (self::expected() as $table=>$spec) {
            $actual = $catalog[$table] ?? null;

            if (!is_array($actual)) {
                $errors[]='missing_table:'.$table;
                continue;
            }

            if (($actual['engine'] ?? '')
                !== 'InnoDB') {
                $errors[]='invalid_engine:'.$table;
            }

            foreach (
                $spec['columns']
                as $column=>$type
            ) {
                $value =
                    $actual['columns'][$column] ?? null;

                if (!is_array($value)) {
                    $errors[]=
                        'missing_column:'.
                        $table.'.'.$column;
                    continue;
                }

                if (self::normalizeType(
                    (string)($value['type'] ?? '')
                ) !== $type) {
                    $errors[]=
                        'invalid_type:'.
                        $table.'.'.$column;
                }

                $nullable = in_array(
                    $column,$spec['nullable'],true
                );

                if (($value['nullable'] ?? null)
                    !== $nullable) {
                    $errors[]=
                        'invalid_nullability:'.
                        $table.'.'.$column;
                }
            }

            $keys = $actual['keys'] ?? [];

            if (($keys['PRIMARY'] ?? [])
                !== $spec['primary']) {
                $errors[]='invalid_primary:'.$table;
            }

            if ($table ===
                PurchaseInvoiceEvidenceSchema::SUPPLIERS) {
                foreach ($keys as $name=>$columns) {
                    if ($name !== 'PRIMARY' &&
                        !in_array(
                            $columns,$spec['unique'],true
                        )) {
                        $errors[] =
                            'unexpected_supplier_unique:'.$name;
                    }
                }
            }

            foreach ($spec['unique'] as $required) {
                if (!in_array(
                    $required,
                    array_values($keys),
                    true
                )) {
                    $errors[]=
                        'missing_unique:'.
                        $table.':'.
                        implode(',',$required);
                }
            }

            if ($table ===
                PurchaseInvoiceEvidenceSchema::AUDIT &&
                !str_contains(
                    (string)(
                        $actual['columns']['id']['extra']
                        ?? ''
                    ),
                    'auto_increment'
                )) {
                $errors[]='audit_auto_increment_missing';
            }
        }

        return [
            'structure_verified'=>$errors===[],
            'blockers'=>$errors,
            'database_changed'=>false,
        ];
    }
}
