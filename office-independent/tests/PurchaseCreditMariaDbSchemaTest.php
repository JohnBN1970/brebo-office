<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Finance/Center/Schema.php';

use Brebo\Office\Finance\Center\Schema;

function schemaCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$tables = [];

foreach (Schema::statements(false) as $sql) {
    if (!preg_match(
        '/^CREATE TABLE ([a-z0-9_]+)/',
        $sql,
        $match
    )) {
        throw new RuntimeException('Invalid schema.');
    }

    $tables[$match[1]] = $sql;
}

$postings = $tables['office_finance_postings'];
$lines = $tables['office_finance_posting_lines'];
$audit = $tables['office_finance_center_audit'];

foreach ([
    'net_cents',
    'vat_cents',
    'gross_cents'
] as $column) {
    foreach ([
        'postings'=>$postings,
        'lines'=>$lines
    ] as $name=>$sql) {
        schemaCheck(
            preg_match(
                '/\b'.$column.' BIGINT NOT NULL\b/',
                $sql
            ) === 1,
            $name.' signed '.$column
        );
    }
}

schemaCheck(
    str_contains(
        $postings,
        'document_key VARCHAR(64) NULL UNIQUE'
    ),
    'Unique supplier document key'
);

schemaCheck(
    str_contains(
        $postings,
        'source_key VARCHAR(160) NOT NULL UNIQUE'
    ),
    'Unique posting source key'
);

schemaCheck(
    str_contains(
        $postings,
        'source_id BIGINT NULL'
    ),
    'Original posting reference supported'
);

schemaCheck(
    str_contains(
        $postings,
        'snapshot_json TEXT NOT NULL'
    ),
    'Canonical credit snapshot supported'
);

schemaCheck(
    str_contains(
        $postings,
        'source_hash VARCHAR(64) NOT NULL'
    ),
    'Snapshot integrity hash supported'
);

foreach ([
    'postings'=>$postings,
    'lines'=>$lines,
    'audit'=>$audit
] as $name=>$sql) {
    schemaCheck(
        str_contains($sql,'ENGINE=InnoDB'),
        $name.' transactional storage'
    );
}

schemaCheck(
    str_contains(
        $postings,
        'paid_cents BIGINT NOT NULL DEFAULT 0'
    ),
    'No initial artificial payment'
);

schemaCheck(
    str_contains(
        $postings,
        'revision INTEGER NOT NULL DEFAULT 1'
    ),
    'Canonical revision supported'
);

echo "PURCHASE_CREDIT_MARIADB_SCHEMA_TEST=PASS\n";
