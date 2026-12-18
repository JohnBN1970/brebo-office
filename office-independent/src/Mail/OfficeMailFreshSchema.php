<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use PDO;
use RuntimeException;

/**
 * Fresh, inbound-only native mailbox schema plan. It is not a migration
 * runner and never executes DDL or grants access. The release installer
 * must independently authorize and verify the target and backup.
 *
 * The existing native baseline remains the source of the eight tables.
 * The plan brings the historical operator-ID and gateway-reference
 * definitions to their current contract before any table is created.
 */
final class OfficeMailFreshSchema
{
    private const BASELINE_BLOB = 'fdbeebd269a0048582bee5d56b967db666253fd5';
    public const TABLES = [
        'office_mail_mailboxes', 'office_mail_messages', 'office_mail_attachments',
        'office_mail_mailbox_access', 'office_mail_classification_proposals',
        'office_mail_board_routes', 'office_mail_board_moves', 'office_mail_sync_cursors',
    ];

    /** @return list<string> Fresh CREATE statements, in dependency order. */
    public static function statements(): array
    {
        $path = dirname(__DIR__, 2).'/database/office_native_mail.sql';
        $sql = file_get_contents($path);
        if (!is_string($sql) ||
            !hash_equals(self::BASELINE_BLOB, sha1('blob '.strlen($sql)."\0".$sql))) {
            throw new RuntimeException('MAIL_BASELINE_SOURCE_CHANGED');
        }
        // Only this exact, reviewed baseline is accepted; no caller SQL.
        $sql = preg_replace('/^--[^\r\n]*$/m', '', $sql);
        if (!is_string($sql)) throw new RuntimeException('MAIL_BASELINE_PARSE_FAILED');
        $parts = array_values(array_filter(array_map('trim', explode(';', $sql)), static fn(string $s):bool => $s !== ''));
        if (count($parts) !== count(self::TABLES)) throw new RuntimeException('MAIL_BASELINE_PARSE_FAILED');
        foreach ($parts as $i => &$part) {
            $prefix = 'CREATE TABLE IF NOT EXISTS '.self::TABLES[$i].' (';
            if (!str_starts_with($part, $prefix)) throw new RuntimeException('MAIL_BASELINE_TABLE_ORDER');
            // No IF NOT EXISTS: an unexpected pre-existing table must fail.
            $part = 'CREATE TABLE '.substr($part, strlen('CREATE TABLE IF NOT EXISTS '));
        }
        unset($part);
        $replace = static function(string $value, string $old, string $new): string {
            if (substr_count($value,$old)!==1) throw new RuntimeException('MAIL_BASELINE_COLUMN_DRIFT');
            return str_replace($old,$new,$value);
        };
        $parts[0] = $replace($parts[0], 'owner_operator_id BIGINT UNSIGNED DEFAULT NULL', 'owner_operator_id VARCHAR(128) NULL DEFAULT NULL');
        $parts[0] = $replace($parts[0], 'credential_ref VARCHAR(190) NOT NULL,', "credential_ref VARCHAR(190) NOT NULL,\n  gateway_ref VARCHAR(190) NULL DEFAULT NULL,");
        $parts[3] = $replace($parts[3], 'operator_id BIGINT UNSIGNED NOT NULL', 'operator_id VARCHAR(128) NOT NULL');
        $parts[4] = $replace($parts[4], 'reviewed_by_operator_id BIGINT UNSIGNED DEFAULT NULL', 'reviewed_by_operator_id VARCHAR(128) NULL DEFAULT NULL');
        $parts[5] = $replace($parts[5], 'changed_by_operator_id BIGINT UNSIGNED DEFAULT NULL', 'changed_by_operator_id VARCHAR(128) NULL DEFAULT NULL');
        $parts[6] = $replace($parts[6], 'operator_id BIGINT UNSIGNED NOT NULL', 'operator_id VARCHAR(128) NOT NULL');
        return $parts;
    }

    /** Read-only fresh-install guard; never treats a partial schema as fresh. */
    public static function preflight(PDO $db): string
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql' || $db->inTransaction()) {
            throw new RuntimeException('MAIL_SCHEMA_MYSQL_REQUIRED');
        }
        $q = $db->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $count = 0;
        foreach (self::TABLES as $table) {
            $q->execute([$table]);
            if ($q->fetchColumn()!==false) ++$count;
        }
        return $count===0 ? 'FRESH' : ($count===count(self::TABLES) ? 'EXISTING_REQUIRES_VERIFY' : 'PARTIAL_BLOCKED');
    }

    /** Stable content checksum for release review, independent of DB state. */
    public static function checksum(): string
    {
        return hash('sha256',implode(";\n",self::statements()).";\n");
    }
}
