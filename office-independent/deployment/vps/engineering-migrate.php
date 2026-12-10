<?php
declare(strict_types=1);

/**
 * Engineering schema installation for the isolated Office-test VPS only.
 * --plan never writes. --apply requires an explicit confirmation.
 * Do not use on production or on a CI integration database.
 */
$mode = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || !in_array($mode, ['--plan', '--apply'], true)
    || ($mode === '--apply' && ($argv[2] ?? '') !== 'CONFIRM-OFFICE-TEST-ENGINEERING')) {
    fwrite(STDERR, "USAGE: php engineering-migrate.php --plan | --apply CONFIRM-OFFICE-TEST-ENGINEERING\n");
    exit(2);
}
if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "ENGINEERING_SCHEMA=BLOCKED_ROOT_CLI_REQUIRED\n");
    exit(2);
}
try {
    $base = '/srv/brebo/office-test';
    $release = realpath($base.'/current');
    if (!is_string($release)
        || preg_match('~^/srv/brebo/office-test/releases/[a-f0-9]{40}$~D', $release) !== 1
        || trim((string)@file_get_contents($release.'/.office-source-sha')) !== basename($release)) {
        throw new RuntimeException('RELEASE_IDENTITY');
    }
    $config = '/etc/brebo/office-test-db.env';
    clearstatcache(true, $config);
    if (!is_file($config) || is_link($config) || fileowner($config) !== 0
        || (fileperms($config) & 0077) !== 0) {
        throw new RuntimeException('PRIVATE_CONFIG_REQUIRED');
    }
    $raw = file_get_contents($config);
    if (!is_string($raw)) throw new RuntimeException('PRIVATE_CONFIG_UNREADABLE');
    $env = [];
    foreach (explode("\n", $raw) as $line) {
        if (!preg_match('/^\\s*(?:export\\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D', $line, $match)) continue;
        $value = trim($match[2]);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'")
            && substr($value, -1) === $value[0]) $value = substr($value, 1, -1);
        $env[$match[1]] = $value;
    }
    if (($env['OFFICE_TEST_DB_NAME'] ?? '') !== 'brebo_office_test'
        || ($env['OFFICE_TEST_DB_USER'] ?? '') !== 'brebo_office_test'
        || !in_array($env['OFFICE_TEST_DB_HOST'] ?? '', ['localhost', '127.0.0.1'], true)
        || !isset($env['OFFICE_TEST_DB_PASSWORD'])) {
        throw new RuntimeException('ISOLATED_DATABASE_REQUIRED');
    }
    $db = new PDO(
        'mysql:host='.$env['OFFICE_TEST_DB_HOST'].';dbname=brebo_office_test;charset=utf8mb4',
        $env['OFFICE_TEST_DB_USER'], $env['OFFICE_TEST_DB_PASSWORD'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') {
        throw new RuntimeException('DATABASE_IDENTITY_MISMATCH');
    }

    $expected = [
        'office_engineering_memos' => ['id','deal_id','project_id','building_id','revision','status','recipient','reviewer_operator_id','document_sha256','delivery_reference','created_by','created_at','updated_at'],
        'office_engineering_questions' => ['id','memo_id','discipline','building_part_ref','question','source_ref','status','created_at'],
        'office_engineering_events' => ['id','memo_id','question_id','event_type','actor_operator_id','source_ref','payload_json','created_at'],
    ];
    $getColumns = static function (PDO $db, string $table): array {
        $q = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    };
    // Privileged SQL must be immutable to the unprivileged Office-test deploy account.
    // These are the reviewed SHA-256 digests of the Engineering SQL files.
    $schemaHashes = [
        '20261208_engineering_memos.sql' => 'b6f902bd345822426c37a3fdd9dfa5cf2c5c294338e621481dc21d0612391ab4',
        '20261208_engineering_building_ownership.sql' => 'b4b9f94da042803f38b1014c478096ffcc98020d9dee81ed6c3f7b56e9e89583',
    ];
    $trustedRoot = '/opt/brebo-engineering';
    foreach (['/opt', $trustedRoot, $trustedRoot.'/sql'] as $directory) {
        if (!is_dir($directory) || is_link($directory) || fileowner($directory) !== 0
            || (fileperms($directory) & 0022) !== 0) {
            throw new RuntimeException('TRUSTED_SCHEMA_DIRECTORY_REQUIRED');
        }
    }
    $schemas = [];
    foreach ($schemaHashes as $name => $digest) {
        $path = $trustedRoot.'/sql/'.$name;
        if (!is_file($path) || is_link($path) || fileowner($path) !== 0
            || (fileperms($path) & 0022) !== 0
            || !hash_equals($digest, (string)hash_file('sha256', $path))) {
            throw new RuntimeException('TRUSTED_SCHEMA_INTEGRITY_'.$name);
        }
        $sql = file_get_contents($path);
        if (!is_string($sql)) throw new RuntimeException('SCHEMA_UNREADABLE_'.$name);
        $schemas[$name] = $sql;
    }
    // Only the three reviewed CREATE TABLE statements are accepted, in dependency order.
    $clean = preg_replace('/^\\s*--[^\\n]*$/m', '', $schemas['20261208_engineering_memos.sql']);
    $statements = array_values(array_filter(array_map('trim', explode(';', (string)$clean))));
    if (count($statements) !== 3) throw new RuntimeException('UNREVIEWED_BASE_SCHEMA');
    foreach (array_keys($expected) as $i => $table) {
        if (preg_match('/^CREATE TABLE IF NOT EXISTS '.preg_quote($table, '/').'\\s*\\(/i', $statements[$i]) !== 1
            || preg_match('/\\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci$/i', $statements[$i]) !== 1) {
            throw new RuntimeException('UNREVIEWED_TABLE_'.$table);
        }
    }
    $ownership = preg_replace('/^\\s*--[^\\n]*$/m', '', $schemas['20261208_engineering_building_ownership.sql']);
    $alter = array_values(array_filter(array_map('trim', explode(';', (string)$ownership))));
    if (count($alter) !== 2
        || !str_starts_with($alter[0], 'ALTER TABLE office_engineering_memos')
        || !str_starts_with($alter[1], 'ALTER TABLE office_engineering_questions')
        || !str_contains($alter[0], 'ADD COLUMN engineering_building_scope')
        || !str_contains($alter[1], 'ADD COLUMN zone_ref')) {
        throw new RuntimeException('UNREVIEWED_OWNERSHIP_SCHEMA');
    }
    $missing = [];
    foreach ($expected as $table => $columns) {
        $actual = $getColumns($db, $table);
        if ($actual !== [] && array_diff($columns, $actual) !== []) {
            throw new RuntimeException('EXISTING_SCHEMA_MISMATCH_'.$table);
        }
        $missing[$table] = $actual === [];
        echo 'ENGINEERING_TABLE_'.$table.'='.($actual === [] ? 'MISSING' : 'PRESENT')."\n";
    }
    $memoCols = $getColumns($db, 'office_engineering_memos');
    $questionCols = $getColumns($db, 'office_engineering_questions');
    $memoNeedsAlter = $memoCols === [] || !in_array('engineering_building_scope', $memoCols, true);
    $questionNeedsAlter = $questionCols === [] || !in_array('zone_ref', $questionCols, true);
    // Never attempt ADD COLUMN twice when a previous run completed only part of an ALTER.
    // Indexes are checked separately because a present column does not prove a complete migration.
    $indexQuery = $db->prepare(
        'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? LIMIT 1'
    );
    $hasIndex = static function (string $table, string $index) use ($db, $indexQuery): bool {
        $indexQuery->execute([$table, $index]);
        return $indexQuery->fetchColumn() !== false;
    };
    $memoIndex = $hasIndex('office_engineering_memos', 'ix_engineering_building_history');
    $questionIndex = $hasIndex('office_engineering_questions', 'ix_engineering_building_part');
    if ((!$missing['office_engineering_memos'] && ($memoNeedsAlter === $memoIndex))
        || (!$missing['office_engineering_questions'] && ($questionNeedsAlter === $questionIndex))) {
        throw new RuntimeException('PARTIAL_OWNERSHIP_SCHEMA_MANUAL_REVIEW');
    }
    if ($mode === '--plan') {
        echo 'ENGINEERING_OWNERSHIP_MEMOS='.($memoNeedsAlter ? 'PENDING' : 'PRESENT')."\n";
        echo 'ENGINEERING_OWNERSHIP_QUESTIONS='.($questionNeedsAlter ? 'PENDING' : 'PRESENT')."\n";
        echo "ENGINEERING_SCHEMA=PLAN_ONLY_NO_WRITES\n";
        exit(0);
    }
    foreach (array_keys($expected) as $i => $table) {
        if ($missing[$table]) $db->exec($statements[$i]);
        if (array_diff($expected[$table], $getColumns($db, $table)) !== []) {
            throw new RuntimeException('POST_INSTALL_MISMATCH_'.$table);
        }
    }
    if ($memoNeedsAlter) $db->exec($alter[0]);
    if ($questionNeedsAlter) $db->exec($alter[1]);
    foreach ([
        'office_engineering_memos' => 'engineering_building_scope',
        'office_engineering_questions' => 'zone_ref',
    ] as $table => $column) {
        if (!in_array($column, $getColumns($db, $table), true)) {
            throw new RuntimeException('POST_INSTALL_OWNERSHIP_MISMATCH_'.$table);
        }
    }
    if (!$hasIndex('office_engineering_memos', 'ix_engineering_building_history')
        || !$hasIndex('office_engineering_questions', 'ix_engineering_building_part')) {
        throw new RuntimeException('POST_INSTALL_OWNERSHIP_INDEX_MISSING');
    }
    echo "ENGINEERING_SCHEMA=READY\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ENGINEERING_SCHEMA=BLOCKED '.$e->getMessage()."\n");
    exit(1);
}
