<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Mail/OfficeMailFreshSchema.php';
use Brebo\Office\Mail\OfficeMailFreshSchema;

function officeMailFreshSchemaContract(): void
{
    $parts=OfficeMailFreshSchema::statements();
    $assert=static function(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); };
    $assert(count($parts)===8,'Expected eight canonical inbound tables');
    foreach ($parts as $i=>$sql) {
        $assert(str_starts_with($sql,'CREATE TABLE '.OfficeMailFreshSchema::TABLES[$i].' ('),'Unexpected DDL');
        $assert(!str_contains($sql,'IF NOT EXISTS'),'Existing table must fail closed');
    }
    $assert(str_contains($parts[0],'owner_operator_id VARCHAR(128) NULL DEFAULT NULL'),'Owner ID mismatch');
    $assert(str_contains($parts[0],'gateway_ref VARCHAR(190) NULL DEFAULT NULL'),'Missing gateway reference');
    $assert(str_contains($parts[0],'active TINYINT(1) NOT NULL DEFAULT 0'),'Mailbox activation default is unsafe');
    $assert(str_contains($parts[3],'operator_id VARCHAR(128) NOT NULL'),'ACL operator ID mismatch');
    $assert(str_contains($parts[4],'reviewed_by_operator_id VARCHAR(128) NULL DEFAULT NULL'),'Review operator mismatch');
    $assert(str_contains($parts[5],'changed_by_operator_id VARCHAR(128) NULL DEFAULT NULL'),'Board operator mismatch');
    $assert(str_contains($parts[6],'operator_id VARCHAR(128) NOT NULL'),'Move operator mismatch');
    $assert(str_contains($parts[1],'UNIQUE KEY uq_office_mail_message_identity (mailbox_id, source_hash)'),'Missing message deduplication');
    $assert(str_contains($parts[1],'KEY ix_office_mail_message_recent (mailbox_id, received_at, id)'),'Missing recent-message index');
    $source=file_get_contents(__DIR__.'/../src/Mail/OfficeMailFreshSchema.php');
    $assert(is_string($source)&&str_contains($source,'CORE_INDEX_MISMATCH'),'Non-unique index verification missing');
    $assert(str_contains($parts[2],'REFERENCES office_mail_messages (id)'),'Missing attachment relation');
    $assert(strlen(OfficeMailFreshSchema::checksum())===64,'Invalid plan checksum');
    echo "OFFICE_MAIL_FRESH_SCHEMA_CONTRACT=PASS\n";
}
officeMailFreshSchemaContract();
