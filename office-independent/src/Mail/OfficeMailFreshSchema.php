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

    /**
     * Read-only verification of the eight inbound core tables after installation.
     * This is not a production release/permission/transport check. Extra fields
     * used by optional modules are allowed; core shape drift is blocked.
     */
    public static function verifyExistingCore(PDO $db): string
    {
        if (self::preflight($db)!=='EXISTING_REQUIRES_VERIFY') return 'CORE_SCHEMA_NOT_COMPLETE';
        $names=implode(',',array_fill(0,count(self::TABLES),'?'));
        $read=static function(string $sql) use ($db):array {
            $q=$db->prepare($sql);
            $q->execute(self::TABLES);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        $tables=$read("SELECT TABLE_NAME AS table_name,TABLE_TYPE AS table_type,ENGINE AS engine
            FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($names)");
        if(count($tables)!==count(self::TABLES)) return 'CORE_SCHEMA_NOT_COMPLETE';
        foreach($tables as $table) {
            if($table['table_type']!=='BASE TABLE'||strtolower((string)$table['engine'])!=='innodb')
                return 'CORE_TABLE_TYPE_MISMATCH';
        }
        $columns=[];
        foreach($read("SELECT TABLE_NAME AS table_name,COLUMN_NAME AS column_name,DATA_TYPE AS data_type,
            COLUMN_TYPE AS column_type,IS_NULLABLE AS nullable,CHARACTER_MAXIMUM_LENGTH AS char_length,
            COLUMN_DEFAULT AS default_value,CHARACTER_SET_NAME AS charset,COLLATION_NAME AS collation,EXTRA AS extra
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($names)") as $row)
            $columns[$row['table_name']][$row['column_name']]=$row;
        $indexes=[];
        foreach($read("SELECT TABLE_NAME AS table_name,INDEX_NAME AS index_name,COLUMN_NAME AS column_name,
            NON_UNIQUE AS non_unique,SUB_PART AS sub_part
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($names)
            ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX") as $row) {
            $tableName=(string)$row['table_name'];
            $indexName=(string)$row['index_name'];
            $isUnique=(int)$row['non_unique']===0;
            if(!isset($indexes[$tableName][$indexName]))
                $indexes[$tableName][$indexName]=['unique'=>$isUnique,'columns'=>[]];
            elseif($indexes[$tableName][$indexName]['unique']!==$isUnique)
                return 'CORE_INDEX_MISMATCH';
            $column=(string)$row['column_name'];
            if($row['sub_part']!==null) $column.='('.(int)$row['sub_part'].')';
            $indexes[$tableName][$indexName]['columns'][]=$column;
        }
        $foreign=[];
        foreach($read("SELECT TABLE_NAME AS table_name,COLUMN_NAME AS column_name,
            REFERENCED_TABLE_NAME AS target_table,REFERENCED_COLUMN_NAME AS target_column,
            REFERENCED_TABLE_SCHEMA AS target_schema,DATABASE() AS source_schema
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
                AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN ($names)") as $row) {
            if($row['target_schema']===$row['source_schema'])
                $foreign[$row['table_name']][$row['column_name']][]=$row['target_table'].'.'.$row['target_column'];
        }
        $isMariaDb=stripos((string)$db->getAttribute(PDO::ATTR_SERVER_VERSION),'mariadb')!==false;
        foreach(self::statements() as $i=>$sql) {
            $table=self::TABLES[$i];
            // The input is the checksum-pinned canonical plan, not caller SQL.
            foreach(explode("\n",$sql) as $line) {
                if(preg_match('/^  ([a-z_][a-z0-9_]*) (BIGINT|VARCHAR|CHAR|TINYINT|DATETIME|MEDIUMTEXT|ENUM)(?=\(| |,|$)(.*)$/D',$line,$m)) {
                    $actual=$columns[$table][$m[1]]??null;
                    if(!is_array($actual)||$actual['data_type']!==strtolower($m[2])
                        ||$actual['nullable']!==(str_contains($m[3],'NOT NULL')?'NO':'YES'))
                        return 'CORE_COLUMN_MISMATCH';
                    if(str_contains($m[3],'AUTO_INCREMENT')!==in_array('auto_increment',preg_split('/\s+/',strtolower((string)$actual['extra'])),true))
                        return 'CORE_COLUMN_MISMATCH';
                    if(!self::matchesDefault($m[3],$actual['default_value'],$isMariaDb))
                        return $table==='office_mail_mailboxes' && $m[1]==='active'
                            ? 'CORE_ACTIVATION_DEFAULT_MISMATCH' : 'CORE_COLUMN_DEFAULT_MISMATCH';
                    $updatesTimestamp=preg_match('/(?:^|\s)on update current_timestamp(?:\(\))?(?=\s|$)/i',(string)$actual['extra'])===1;
                    if(str_contains($m[3],'ON UPDATE CURRENT_TIMESTAMP')!==$updatesTimestamp)
                        return 'CORE_COLUMN_DEFAULT_MISMATCH';
                    if(in_array($m[2],['VARCHAR','CHAR'],true)) {
                        if(!preg_match('/^\((\d+)\)/',$m[3],$length)
                            ||(int)$actual['char_length']!==(int)$length[1]) return 'CORE_COLUMN_MISMATCH';
                    }
                    if($m[2]==='BIGINT' && (str_contains($m[3],'UNSIGNED')!==str_contains($actual['column_type'],'unsigned')))
                        return 'CORE_COLUMN_MISMATCH';
                    if($m[2]==='ENUM' && (!preg_match('/^\(([^)]+)\)/',$m[3],$values)
                        ||$actual['column_type']!=='enum('.$values[1].')')) return 'CORE_COLUMN_MISMATCH';
                    if(in_array($m[2],['VARCHAR','CHAR','MEDIUMTEXT','ENUM'],true)) {
                        // Canonical table DDL inherits utf8mb4 except the explicit ASCII digest columns.
                        if(str_contains($m[3],'CHARACTER SET ascii')) {
                            if($actual['charset']!=='ascii'||$actual['collation']!=='ascii_bin')
                                return 'CORE_COLUMN_MISMATCH';
                        } elseif($actual['charset']!=='utf8mb4') {
                            return 'CORE_COLUMN_MISMATCH';
                        }
                    }
                }
                if(preg_match('/^  (?:(PRIMARY KEY)|(UNIQUE KEY|KEY) ([a-z0-9_]+)) \\((.+)\\),?$/D',$line,$m)) {
                    $expected=array_map(
                        static fn(string $column):string => preg_replace('/\\s+/','',trim($column)),
                        explode(',',$m[4])
                    );
                    $key=$m[1]!==''?'PRIMARY':$m[3];
                    $expectedUnique=$m[1]!==''||$m[2]==='UNIQUE KEY';
                    $actual=$indexes[$table][$key]??null;
                    $mismatch=$expectedUnique?'CORE_UNIQUE_KEY_MISMATCH':'CORE_INDEX_MISMATCH';
                    if(!is_array($actual)||$actual['unique']!==$expectedUnique
                        ||$actual['columns']!==$expected) return $mismatch;
                }
            }
            if(preg_match_all('/FOREIGN KEY \(([a-z0-9_]+)\)\s+REFERENCES ([a-z0-9_]+) \(([a-z0-9_]+)\)/',$sql,$matches,PREG_SET_ORDER)) {
                foreach($matches as $m) {
                    if(($foreign[$table][$m[1]]??null)!==[$m[2].'.'.$m[3]]) return 'CORE_FOREIGN_KEY_MISMATCH';
                }
            }
        }
        return 'CORE_SCHEMA_VERIFIED';
    }

    /** Match explicit defaults in the checksum-pinned canonical column definition.
     * MariaDB exposes quoted string literals and an unquoted NULL sentinel;
     * MySQL exposes string literals without SQL quoting and SQL NULL as null.
     * Never coerce null to an empty string or accept an arbitrary expression.
     */
    private static function matchesDefault(string $definition,mixed $actual,bool $isMariaDb): bool
    {
        if(!str_contains($definition,' DEFAULT ')) return true;
        if(!preg_match("/\\bDEFAULT (CURRENT_TIMESTAMP|NULL|[0-9]+|'[^']*')(?=,| ON UPDATE|$)/D",$definition,$match))
            return false;
        $expected=$match[1];
        if($expected==='NULL')
            return $actual===null || ($isMariaDb && $actual==='NULL');
        if($actual===null) return false;
        if($expected==='CURRENT_TIMESTAMP')
            return preg_match('/^current_timestamp(?:\\(\\))?$/iD',(string)$actual)===1;
        if(str_starts_with($expected,"'"))
            return (string)$actual===($isMariaDb?$expected:substr($expected,1,-1));
        return (string)$actual===$expected;
    }

    /** Stable content checksum for release review, independent of DB state. */
    public static function checksum(): string
    {
        return hash('sha256',implode(";\n",self::statements()).";\n");
    }
}
