<?php
declare(strict_types=1);

/** Called only by the existing isolated, explicitly authorized shared-hosting test installer. */
function officeTestMigrateMailCrmReceipt(PDO $db,string $candidate):void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||$db->query('SELECT DATABASE()')->fetchColumn()!=='u213420663_office_test'
        ||getenv('OFFICE_TEST_MAIL_CRM_RECEIPT_SCHEMA_INSTALL')!=='enabled')
        throw new RuntimeException('SHARED_MAIL_CRM_RECEIPT_TEST_SCOPE_REQUIRED');
    $path=$candidate.'/deployment/vps/mail-crm-receipt-migrate.php';
    if(!is_file($path)||is_link($path))throw new RuntimeException('MAIL_CRM_RECEIPT_MIGRATION_SOURCE_MISSING');
    require_once $path;
    echo 'OFFICE_TEST_MAIL_CRM_RECEIPT_SCHEMA='.mailCrmReceiptMigrate($db,true).PHP_EOL;
    if(mailCrmReceiptMigrate($db,false)!=='ALREADY_REGISTERED')
        throw new RuntimeException('MAIL_CRM_RECEIPT_SCHEMA_UNVERIFIED');
}
