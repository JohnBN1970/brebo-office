<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_VPS_TEST_ROUTER_ENABLED') !== 'enabled'
    || getenv('OFFICE_KOZIJNKLAAR_PHOTO_SCHEMA_INSTALL') !== 'explicit') {
    fwrite(STDERR, "ABORT: explicit isolated Office-test approval required\n");
    exit(2);
}
$dsn = getenv('OFFICE_INTAKE_PDO_DSN');
$user = getenv('OFFICE_INTAKE_DB_USER');
$pass = getenv('OFFICE_INTAKE_DB_PASSWORD');
if (!is_string($dsn)
    || !preg_match('/^mysql:host=(?:localhost|127\\.0\\.0\\.1);dbname=brebo_office_test;charset=utf8mb4$/D', $dsn)
    || $user !== 'brebo_office_test' || !is_string($pass) || $pass === '') {
    fwrite(STDERR, "ABORT: native Office-test database scope mismatch\n");
    exit(2);
}
require_once dirname(__DIR__,2).'/src/Intake/OfficeKozijnKlaarPhotoRegistry.php';
try {
    $db = new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') throw new RuntimeException('wrong_database');
    $tables=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach (['office_intake_requests','office_intake_kozijnklaar_details','office_intake_signed_nonces','office_documents','office_document_originals','office_document_sources'] as $name) {
        $tables->execute([$name]);
        if ($tables->fetchColumn() !== 'InnoDB') throw new RuntimeException('missing_dependency_'.$name);
    }
    $columns=$db->prepare("SELECT COLUMN_TYPE,COLUMN_KEY,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='id'");
    foreach (['office_intake_requests','office_documents'] as $name) {
        $columns->execute([$name]);
        $row=$columns->fetch(PDO::FETCH_ASSOC);
        if (!$row || !preg_match('/^bigint(?:\\([0-9]+\\))? unsigned$/D',strtolower($row['COLUMN_TYPE']))
            || $row['COLUMN_KEY']!=='PRI' || $row['IS_NULLABLE']!=='NO') throw new RuntimeException('invalid_parent_'.$name);
    }
    $target='office_intake_kozijnklaar_photos';
    $tables->execute([$target]);
    if ($tables->fetchColumn() !== false) throw new RuntimeException('target_exists_inspect_first');
    echo "OFFICE_TEST_PHOTO_SCHEMA_PREFLIGHT_OK\n";
    $db->exec(\Brebo\Office\Intake\OfficeKozijnKlaarPhotoRegistry::schema());
    $fk=$db->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? AND REFERENCED_TABLE_NAME=? AND REFERENCED_COLUMN_NAME=\'id\'');
    foreach (['request_id'=>'office_intake_requests','document_id'=>'office_documents'] as $column=>$parent) {
        $fk->execute([$target,$column,$parent]);
        if ((int)$fk->fetchColumn()!==1) throw new RuntimeException('photo_fk_verification_failed');
    }
    echo "OFFICE_TEST_PHOTO_SCHEMA_INSTALL_COMPLETE\n";
} catch (Throwable $e) {
    fwrite(STDERR,"ABORT: photo schema installation failed; inspect dependencies and partial state before retry\n");
    exit(1);
}
